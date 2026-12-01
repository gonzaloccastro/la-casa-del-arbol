<?php
/** Run-owned, offline WordPress/WooCommerce refund-operations integration. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
require getenv( 'LCDA_QA_ROOT' ) . '/site/wordpress/wp-load.php';
require __DIR__ . '/payment-fixture-shared.php';
require_once WP_PLUGIN_DIR . '/casa-eventos/inc/admin/payment-operations.php';
require_once WP_PLUGIN_DIR . '/casa-eventos/inc/admin/refund-operations.php';

use CasaEventos\Admin as A;
use CasaEventos\Commerce as C;
use CasaEventos\Core as E;

class Qa_Refund_Payment_Gateway implements C\Trusted_Payment_Gateway {
	public function identity() { return array( 'merchant_id' => 'qa-merchant', 'site_id' => 'qa-site' ); }
	public function query_verified( array $attempt ) {
		return array( 'verified' => true, 'merchant_id' => 'qa-merchant', 'site_id' => 'qa-site',
			'attempt_key' => $attempt['attempt_key'], 'merchant_reference' => $attempt['merchant_reference'],
			'event_id' => $attempt['event_id'], 'reservation_id' => $attempt['reservation_id'],
			'order_id' => $attempt['order_id'], 'amount_minor' => $attempt['amount_minor'],
			'currency' => 'ARS', 'status' => 'approved', 'transaction_id' => 'qa-refund-payment' );
	}
	public function initiate( array $attempt, array $method ) { throw new RuntimeException( 'Payment dispatch prohibited.' ); }
	public function query( array $attempt ) { throw new RuntimeException( 'Use synthetic verified evidence.' ); }
	public function refund( array $request ) { throw new RuntimeException( 'Refund dispatch prohibited.' ); }
}
function qa_refund_evidence( $pre, $evidence, $context ) {
	if ( ! is_array( $evidence ) || 'QA-ONLY' !== ( $evidence['fixture'] ?? '' ) ) { return null; }
	return array_merge( $context, array( 'verified' => true, 'reference' => $evidence['reference'] ) );
}
function qa_refund_occupancy( $event_id ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,status,expires_at,quantities FROM ' . C\reservation_table() . ' WHERE event_id = %d', $event_id ) );
	$refunds = C\confirmed_refund_quantities( $event_id );
	qa_payment_check( ! is_wp_error( $refunds ), 'refund projection available' );
	return C\reservation_held( $rows, time(), $refunds )['global'];
}
function qa_refund_concurrent_prepare( $order_id ) {
	$prefix = getenv( 'LCDA_QA_ROOT' ) . '/refund-ops-race';
	$flags = array( '-d', 'extension_dir=' . getenv( 'LCDA_TEST_EXTDIR' ), '-d', 'extension=mysqli', '-d', 'extension=zip',
		'-d', 'extension=curl', '-d', 'extension=mbstring', '-d', 'extension=openssl', '-d', 'extension=gd',
		'-d', 'extension=intl', '-d', 'extension=fileinfo' );
	$workers = array();
	foreach ( array( 'a', 'b' ) as $label ) {
		$command = array_merge( array( getenv( 'LCDA_TEST_PHP' ) ), $flags,
			array( __DIR__ . '/refund-operations-worker.php', (string) $order_id, $label, $prefix ) );
		$process = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes, getenv( 'LCDA_QA_ROOT' ), getenv() );
		qa_payment_check( is_resource( $process ), 'concurrent administrator worker started' );
		fclose( $pipes[0] ); $workers[] = array( $process, $pipes );
	}
	$until = microtime( true ) + 20;
	while ( ( ! is_file( $prefix . '.a.ready' ) || ! is_file( $prefix . '.b.ready' ) ) && microtime( true ) < $until ) { usleep( 10000 ); }
	qa_payment_check( is_file( $prefix . '.a.ready' ) && is_file( $prefix . '.b.ready' ), 'both administrators reached race barrier' );
	file_put_contents( $prefix . '.go', 'go', LOCK_EX );
	$results = array();
	foreach ( $workers as $worker ) {
		list( $process, $pipes ) = $worker;
		$out = stream_get_contents( $pipes[1] ); $err = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); fclose( $pipes[2] );
		$exit = proc_close( $process );
		$results[] = json_decode( trim( $out ), true );
		qa_payment_check( 0 === $exit && '' === trim( $err ) && is_array( end( $results ) ), 'concurrent administrator completed' );
	}
	return $results;
}
try {
	$storage = getenv( 'LCDA_QA_ORDER_STORAGE' );
	qa_payment_check( in_array( $storage, array( 'Legacy', 'Hpos' ), true )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() === ( 'Hpos' === $storage ),
		$storage . ' order datastore active' );
	qa_payment_check( A\refund_ops_install() && C\install_refunds(), 'operational and T6 schemas installed' );
	$f = qa_payment_fixture();
	$order_id = $f['order_id']; $event_id = $f['event_id'];
	$admin = wp_get_current_user();
	$nonce = wp_create_nonce( 'lcda_refund_ops_' . $order_id );
	$raw = array( 'order_id' => (string) $order_id, '_wpnonce' => $nonce, 'operation' => 'prepare' );
	qa_payment_error( A\refund_ops_action( $raw, 'GET' ), 'casa_tickets_refund_ops_method', 'GET mutation rejected' );
	$invalid = $raw; unset( $invalid['_wpnonce'] );
	qa_payment_error( A\refund_ops_action( $invalid, 'POST' ), 'casa_tickets_refund_ops_nonce', 'missing nonce rejected' );
	$invalid['_wpnonce'] = 'invalid';
	qa_payment_error( A\refund_ops_action( $invalid, 'POST' ), 'casa_tickets_refund_ops_nonce', 'invalid nonce rejected' );
	qa_payment_error( A\refund_ops_action( $raw, 'POST' ), 'casa_tickets_refund_order', 'unpaid order rejected' );
	$unauthorized = wp_create_user( 'qa-refund-reader', wp_generate_password( 24 ), 'qa-refund-reader@example.invalid' );
	qa_payment_check( ! is_wp_error( $unauthorized ), 'unprivileged user created' );
	wp_set_current_user( $unauthorized );
	qa_payment_error( A\refund_ops_action( $raw, 'POST' ), 'casa_tickets_refund_forbidden', 'unprivileged user cannot prepare refund' );
	wp_set_current_user( $admin->ID );
	qa_payment_result( C\claim_payment_attempt_dispatch( $event_id, $f['reservation_id'], $f['attempt_key'] ), 'synthetic payment dispatched locally' );
	qa_payment_result( C\reconcile_payment_attempt( $event_id, $f['attempt_key'], new Qa_Refund_Payment_Gateway() ), 'synthetic payment verified' );
	qa_payment_check( 2 === qa_refund_occupancy( $event_id ), 'paid capacity held' );
	qa_payment_error( A\refund_ops_prepare( $order_id ), 'casa_tickets_refund_ops_event', 'paid non-cancelled event rejected' );
	qa_payment_result( E\save_event( $event_id, array( 'status' => 'cancelled' ), null ), 'event cancelled through service' );
	C\release( $event_id );
	qa_payment_check( 2 === qa_refund_occupancy( $event_id ), 'cancellation did not release paid capacity' );
	$other = qa_payment_fixture( false );
	qa_payment_error( A\refund_ops_prepare( $other['order_id'] ), 'casa_tickets_refund_order', 'unpaid unrelated order rejected' );
	$original = wc_get_order( $order_id );
	$original->update_meta_data( '_lcda_ticket_reservation_id', $other['reservation_id'] ); $original->save();
	qa_payment_check( is_wp_error( A\refund_ops_prepare( $order_id ) ), 'invalid order/reservation relation rejected' );
	$original->update_meta_data( '_lcda_ticket_reservation_id', $f['reservation_id'] ); $original->save();
	$raced = qa_refund_concurrent_prepare( $order_id );
	qa_payment_check( 1 === (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM ' . A\refund_ops_table() . ' WHERE order_id = %d', $order_id ) )
		&& 1 === (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM ' . C\refunds_table() . ' WHERE order_id = %d', $order_id ) ),
		'concurrent administrators created one case and one T6 request' );
	qa_payment_check( 1 <= count( array_filter( $raced, static fn( $r ) => 'requested' === ( $r['status'] ?? '' ) ) ), 'at least one administrator prepared request' );
	$prepared = qa_payment_result( A\refund_ops_action( $raw, 'POST' ), 'full refund case prepared or replayed' );
	qa_payment_check( 'requested' === $prepared['status'] && '230.00' === $prepared['amount'], 'full amount includes service fee' );
	$case = A\refund_ops_case( $order_id );
	qa_payment_check( $case && (int) $case->reservation_id === $f['reservation_id'], 'durable case relation' );
	$repeat = qa_payment_result( A\refund_ops_action( $raw, 'POST' ), 'duplicate preparation replayed' );
	qa_payment_check( $repeat['replayed'] && $repeat['id'] === $prepared['id'], 'one T6 request and case' );
	qa_payment_check( 2 === qa_refund_occupancy( $event_id ) && 0 === count( wc_get_order( $order_id )->get_refunds() ), 'request did not complete or release capacity' );
	$record = array( 'order_id' => (string) $order_id, '_wpnonce' => $nonce, 'operation' => 'record',
		'state' => 'external_requested', 'reference' => 'CASE-QA-1001' );
	qa_payment_result( A\refund_ops_action( $record, 'POST' ), 'external request fingerprint recorded' );
	qa_payment_check( 'Solicitado externamente' === A\refund_ops_state( $order_id, $case ), 'requested state visible' );
	qa_payment_check( A\refund_ops_action( $record, 'POST' )['replayed'], 'duplicate record is idempotent' );
	$record['state'] = 'pending';
	qa_payment_result( A\refund_ops_action( $record, 'POST' ), 'pending state recorded' );
	qa_payment_check( 'Pendiente de verificación' === A\refund_ops_state( $order_id, $case ), 'pending state visible' );
	ob_start(); A\refund_ops_render_list(); $list_html = ob_get_clean();
	qa_payment_check( str_contains( $list_html, '#' . $order_id ) && str_contains( $list_html, 'Pendiente de verificación' )
		&& str_contains( $list_html, '230.00 ARS' ), 'admin list shows linked paid pending case' );
	ob_start(); A\refund_ops_render_detail( $order_id ); $detail_html = ob_get_clean();
	qa_payment_check( str_contains( $detail_html, 'Reserva' ) && str_contains( $detail_html, 'Intentos' )
		&& str_contains( $detail_html, 'Entradas' ) && ! str_contains( $detail_html, 'CASE-QA-1001' ),
		'admin detail shows relationships without raw external reference' );
	$history = $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . A\refund_ops_history_table() . ' WHERE operation_id = %d', $case->id ) );
	qa_payment_check( 2 === count( $history ) && ! str_contains( wp_json_encode( $history ), 'CASE-QA-1001' ), 'append-only history contains no raw reference' );
	qa_payment_result( E\save_event( $event_id, array( 'status' => 'active' ), null ), 'pending case event reactivated' );
	C\release( $event_id );
	ob_start(); A\refund_ops_render_list(); $pending_reactivated_html = ob_get_clean();
	qa_payment_check( str_contains( $pending_reactivated_html, '#' . $order_id )
		&& str_contains( $pending_reactivated_html, 'Pendiente de verificación' ), 'pending case remains visible after reactivation' );
	qa_payment_check( A\refund_ops_action( $record, 'POST' )['replayed'], 'reactivated case accepts idempotent follow-up' );
	qa_payment_result( E\save_event( $event_id, array( 'status' => 'cancelled' ), null ), 'pending case event cancelled again' );
	C\release( $event_id );
	qa_payment_error( C\confirm_ticket_refund( $order_id, $case->request_key, array( 'reference' => 'CASE-QA-1001' ) ),
		'casa_tickets_refund_evidence', 'manual reference cannot complete refund' );
	qa_payment_check( 2 === qa_refund_occupancy( $event_id ), 'unverified evidence did not release capacity' );
	$record['state'] = 'failed';
	qa_payment_result( A\refund_ops_action( $record, 'POST' ), 'failed state recorded' );
	qa_payment_check( str_contains( A\refund_ops_state( $order_id, $case ), 'Falló' ), 'failed follow-up visible' );
	$record['state'] = 'pending';
	qa_payment_error( A\refund_ops_action( $record, 'POST' ), 'casa_tickets_refund_ops_conflict', 'conflicting state rejected' );
	qa_payment_result( C\mark_refund_outcome_unknown( $order_id, $case->request_key ), 'T6 uncertain outcome recorded' );
	qa_payment_check( str_contains( A\refund_ops_state( $order_id, $case ), 'Incierto' )
		&& 2 === qa_refund_occupancy( $event_id ), 'uncertain case visible without capacity release' );
	add_filter( 'casa_eventos/verify_refund_evidence', 'qa_refund_evidence', 10, 3 );
	$confirmed = qa_payment_result( C\confirm_ticket_refund( $order_id, $case->request_key,
		array( 'fixture' => 'QA-ONLY', 'reference' => 'QA-FINANCIAL-VERIFIED-1001' ) ), 'T6 synthetic provider evidence verified' );
	qa_payment_check( 'confirmed' === $confirmed['status'] && 0 === qa_refund_occupancy( $event_id ), 'verified full refund releases capacity' );
	qa_payment_check( 'refunded' === C\reservation_by_id( $event_id, $f['reservation_id'] )->status
		&& 0 === (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM ' . C\tickets_table()
			. " WHERE order_id = %d AND status IN ('issued','cancelled')", $order_id ) ), 'reservation and tickets updated only by T6' );
	qa_payment_check( 'Reembolso verificado y registrado' === A\refund_ops_state( $order_id, $case ), 'verified completion visible' );
	ob_start(); A\refund_ops_render_detail( $order_id ); $complete_html = ob_get_clean();
	qa_payment_check( str_contains( $complete_html, 'Reembolso verificado y registrado' )
		&& str_contains( $complete_html, 'Historial operativo' ) && ! str_contains( $complete_html, 'Guardar seguimiento' ),
		'completed detail retains audit and disables operational changes' );
	qa_payment_check( is_wp_error( A\refund_ops_action( $record, 'POST' ) ), 'post-completion follow-up rejected' );
	qa_payment_check( 1 === count( wc_get_order( $order_id )->get_refunds() ), 'one Woo refund only' );
	qa_payment_result( E\save_event( $event_id, array( 'status' => 'active' ), null ), 'event reactivated after refund' );
	C\release( $event_id );
	ob_start(); A\refund_ops_render_list(); $reactivated_html = ob_get_clean();
	qa_payment_check( str_contains( $reactivated_html, '#' . $order_id )
		&& str_contains( $reactivated_html, 'Reembolso verificado y registrado' ),
		'prepared case remains visible after event reactivation' );
	$again = qa_payment_result( C\confirm_ticket_refund( $order_id, $case->request_key,
		array( 'fixture' => 'QA-ONLY', 'reference' => 'QA-FINANCIAL-VERIFIED-1001' ) ), 'verified T6 replay' );
	qa_payment_check( $again['replayed'] && 1 === count( wc_get_order( $order_id )->get_refunds() ), 'completion is idempotent' );
	remove_filter( 'casa_eventos/verify_refund_evidence', 'qa_refund_evidence', 10 );
	echo "PASS refund operations integration ($storage)\n";
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL refund operations: ' . $error->getMessage() . "\n" ); exit( 1 ); }
