<?php
/** Offline, disposable door export QA with real Woo CRUD and ticket ledgers. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
require getenv( 'LCDA_QA_ROOT' ) . '/site/wordpress/wp-load.php';
require __DIR__ . '/payment-fixture-shared.php';

use CasaEventos\Commerce as C;
use CasaEventos\Core as E;

class Qa_Door_Gateway implements C\Trusted_Payment_Gateway {
	public $status = 'approved';
	public function identity() { return array( 'merchant_id' => 'qa-merchant', 'site_id' => 'qa-site' ); }
	public function query_verified( array $attempt ) {
		return array( 'verified' => true, 'merchant_id' => 'qa-merchant', 'site_id' => 'qa-site',
			'attempt_key' => $attempt['attempt_key'], 'merchant_reference' => $attempt['merchant_reference'],
			'event_id' => $attempt['event_id'], 'reservation_id' => $attempt['reservation_id'],
			'order_id' => $attempt['order_id'], 'amount_minor' => $attempt['amount_minor'],
			'currency' => 'ARS', 'status' => $this->status, 'transaction_id' => 'qa-door-payment' );
	}
	public function initiate( array $attempt, array $method ) { throw new RuntimeException( 'No payment transport.' ); }
	public function query( array $attempt ) { throw new RuntimeException( 'Use synthetic evidence.' ); }
	public function refund( array $request ) { throw new RuntimeException( 'No refund transport.' ); }
}
function qa_door_row( $fixture ) {
	$rows = C\export_order_rows( wc_get_order( $fixture['order_id'] ), $fixture['event_id'] );
	qa_payment_check( 1 === count( $rows ), 'one ticket line in scoped export' );
	return $rows[0];
}
function qa_door_settle( $fixture, $status = 'approved', $claimed = false ) {
	if ( ! $claimed ) { qa_payment_result( C\claim_payment_attempt_dispatch( $fixture['event_id'], $fixture['reservation_id'], $fixture['attempt_key'] ), 'attempt claimed' ); }
	$gateway = new Qa_Door_Gateway(); $gateway->status = $status;
	return qa_payment_result( C\reconcile_payment_attempt( $fixture['event_id'], $fixture['attempt_key'], $gateway ), 'synthetic payment reconciled' );
}
function qa_door_xml( $event_id ) {
	$path = tempnam( get_temp_dir(), 'door-qa-' );
	try {
		qa_payment_check( true === C\export_write_file( $event_id, $path ), 'XLSX created' );
		$zip = new ZipArchive();
		qa_payment_check( true === $zip->open( $path ), 'XLSX ZIP opens' );
		$xml = $zip->getFromName( 'xl/worksheets/sheet1.xml' ); $zip->close();
		$doc = new DOMDocument();
		qa_payment_check( is_string( $xml ) && $doc->loadXML( $xml ), 'worksheet XML valid' );
		return $xml;
	} finally { @unlink( $path ); }
}
try {
	$storage = getenv( 'LCDA_QA_ORDER_STORAGE' );
	qa_payment_check( in_array( $storage, array( 'Legacy', 'Hpos' ), true )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() === ( 'Hpos' === $storage ), 'storage mode asserted' );
	$f = qa_payment_fixture();
	$admin = get_current_user_id();
	qa_payment_check( C\export_authorized( $f['event_id'] ), 'administrator export allowed' );
	$row = qa_door_row( $f );
	qa_payment_check( 'NO' === $row[11] && 0 === $row[8] && '' === $row[9], 'pending order cannot admit' );
	$order = wc_get_order( $f['order_id'] );
	$order->set_status( 'processing' ); $order->set_date_paid( time() ); $order->save();
	$row = qa_door_row( $f );
	qa_payment_check( 'NO' === $row[11] && 0 === $row[8], 'Woo paid flag without verified ledger cannot admit' );
	$order->set_status( 'pending' ); $order->set_date_paid( null ); $order->save();
	qa_door_settle( $f );
	$row = qa_door_row( $f );
	qa_payment_check( 'SÍ' === $row[11] && 2 === $row[7] && 2 === $row[8]
		&& 2 === count( explode( ', ', $row[9] ) ), 'two verified units with distinct identities admit' );
	$first = qa_door_xml( $f['event_id'] );
	$second = qa_door_xml( $f['event_id'] );
	qa_payment_check( $first === $second && substr_count( $first, '<row ' ) === 2, 'repeat XLSX is stable and has one order line' );
	qa_payment_check( ! str_contains( $first, 'Precio unitario' ) && ! str_contains( $first, 'Total pedido' ), 'door sheet excludes amounts' );
	$ids = $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT id FROM ' . C\tickets_table() . ' WHERE order_id = %d ORDER BY id', $f['order_id'] ) );
	$key = wp_generate_uuid4();
	qa_payment_result( C\request_ticket_refund( $f['order_id'], array( (int) $ids[0] ), $key ), 'partial refund requested' );
	qa_payment_check( 2 === qa_door_row( $f )[8], 'unverified refund does not change ticket validity' );
	add_filter( 'casa_eventos/verify_refund_evidence', static function ( $pre, $evidence, $context ) {
		return 'door-qa' === ( $evidence['fixture'] ?? '' )
			? array_merge( $context, array( 'verified' => true, 'reference' => 'door-qa-refund-1' ) ) : null;
	}, 10, 3 );
	qa_payment_result( C\confirm_ticket_refund( $f['order_id'], $key, array( 'fixture' => 'door-qa' ) ), 'partial refund verified locally' );
	$row = qa_door_row( $f );
	qa_payment_check( 'SÍ' === $row[11] && 1 === $row[8] && ! str_contains( $row[9], $GLOBALS['wpdb']->get_var(
		$GLOBALS['wpdb']->prepare( 'SELECT ticket_code FROM ' . C\tickets_table() . ' WHERE id = %d', $ids[0] ) ) ), 'only remaining unit admits' );
	$GLOBALS['wpdb']->update( C\tickets_table(), array( 'status' => 'issued' ), array( 'id' => (int) $ids[0] ) );
	qa_payment_check( 0 === qa_door_row( $f )[8], 'refund ticket identity mismatch closes admission' );
	$GLOBALS['wpdb']->update( C\tickets_table(), array( 'status' => 'revoked' ), array( 'id' => (int) $ids[0] ) );
	qa_payment_result( E\save_event( $f['event_id'], array( 'status' => 'cancelled' ), null ), 'event cancelled' ); C\release( $f['event_id'] );
	qa_payment_check( 'NO' === qa_door_row( $f )[11] && 0 === qa_door_row( $f )[8], 'cancelled event has no admission' );
	$late = qa_payment_fixture();
	qa_payment_result( C\claim_payment_attempt_dispatch( $late['event_id'], $late['reservation_id'], $late['attempt_key'] ), 'late attempt claimed before cancellation' );
	qa_payment_result( E\save_event( $late['event_id'], array( 'status' => 'cancelled' ), null ), 'late event cancelled' ); C\release( $late['event_id'] );
	qa_door_settle( $late, 'approved', true );
	qa_payment_check( 'NO' === qa_door_row( $late )[11] && 0 === qa_door_row( $late )[8], 'late verified approval cannot admit' );
	$rejected = qa_payment_fixture(); qa_door_settle( $rejected, 'declined' );
	qa_payment_check( 'NO' === qa_door_row( $rejected )[11], 'rejected payment cannot admit' );
	wp_set_current_user( 0 );
	$path = tempnam( get_temp_dir(), 'door-denied-' );
	qa_payment_check( is_wp_error( C\export_write_file( $f['event_id'], $path ) ) && 0 === filesize( $path ), 'anonymous file export denied' );
	@unlink( $path );
	$reader = wp_create_user( 'qa-door-reader', wp_generate_password( 24 ), 'door-reader@example.invalid' );
	wp_set_current_user( $reader );
	qa_payment_check( ! C\export_authorized( $f['event_id'] ), 'unprivileged user denied' );
	wp_set_current_user( $admin );
	echo "Door export $storage suite passed.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL ' . $error->getMessage() . "\n" );
	exit( 1 );
}
