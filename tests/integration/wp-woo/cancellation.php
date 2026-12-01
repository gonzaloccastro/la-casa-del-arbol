<?php
/** Offline cancellation against real WordPress, Woo CRUD, reservation and payment ledgers. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
require getenv( 'LCDA_QA_ROOT' ) . '/site/wordpress/wp-load.php';
require __DIR__ . '/payment-fixture-shared.php';

use CasaEventos\Core as E;
use CasaEventos\Commerce as C;

class Qa_Cancel_Gateway implements C\Trusted_Payment_Gateway {
	public $status = 'unknown';
	public $queries = 0;
	public function identity() { return array( 'merchant_id' => 'qa-merchant', 'site_id' => 'qa-site' ); }
	public function query_verified( array $attempt ) {
		++$this->queries;
		return array( 'verified' => true, 'merchant_id' => 'qa-merchant', 'site_id' => 'qa-site',
			'attempt_key' => $attempt['attempt_key'], 'merchant_reference' => $attempt['merchant_reference'],
			'event_id' => $attempt['event_id'], 'reservation_id' => $attempt['reservation_id'],
			'order_id' => $attempt['order_id'], 'amount_minor' => $attempt['amount_minor'],
			'currency' => 'ARS', 'status' => $this->status, 'transaction_id' => 'qa-approved-1' );
	}
	public function initiate( array $attempt, array $payment_method ) { throw new RuntimeException( 'No payment POST permitted.' ); }
	public function query( array $attempt ) { throw new RuntimeException( 'Use verified local evidence.' ); }
	public function refund( array $request ) { throw new RuntimeException( 'No refund dispatch permitted.' ); }
}

function qa_cancel_event( $event_id ) {
	qa_payment_result( E\save_event( $event_id, array( 'status' => 'cancelled' ), null ), 'production Event service cancelled event' );
	C\release( $event_id );
	qa_payment_check( E\Event::get( $event_id )->is_cancelled(), 'cancelled state persisted' );
}
function qa_cancel_statuses( $order_id ) {
	global $wpdb;
	return $wpdb->get_col( $wpdb->prepare( 'SELECT status FROM ' . C\tickets_table() . ' WHERE order_id = %d ORDER BY id', $order_id ) );
}

try {
	$storage = getenv( 'LCDA_QA_ORDER_STORAGE' );
	qa_payment_check( in_array( $storage, array( 'Legacy', 'Hpos' ), true )
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() === ( 'Hpos' === $storage ),
		$storage . ' real Woo order datastore asserted' );
	qa_payment_check( ! C\checkout_enabled() && ! C\payment_endpoint_enabled(), 'public checkout and payment gates closed' );
	$GLOBALS['qa_cancel_mail'] = array();
	add_filter( 'pre_wp_mail', static function ( $pre, $args ) {
		$GLOBALS['qa_cancel_mail'][] = $args;
		return $pre;
	}, 10, 2 );
	add_filter( 'pre_wp_mail', static function ( $pre, $args ) {
		$subject = (string) ( $args['subject'] ?? '' );
		return str_starts_with( $subject, 'Evento cancelado:' ) || str_starts_with( $subject, 'Pago rechazado:' )
			|| str_starts_with( $subject, 'Problema con la entrega de entradas:' ) ? true : $pre;
	}, 20, 2 );
	add_filter( 'pre_wp_mail', static function ( $pre, $args ) {
		return str_starts_with( (string) ( $args['subject'] ?? '' ), 'Confirmacion de compra:' ) ? false : $pre;
	}, PHP_INT_MAX, 2 );
	$buyer_mail = static function () {
		return array_values( array_filter( $GLOBALS['qa_cancel_mail'], static function ( $mail ) {
			return in_array( 'buyer@example.invalid', (array) ( $mail['to'] ?? array() ), true );
		} ) );
	};

	// Cancellation before another checkout also retires an existing active hold.
	$f = qa_payment_fixture( false );
	qa_cancel_event( $f['event_id'] );
	qa_payment_check( 'cancelled' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status,
		'active checkout hold cancelled without deleting order' );
	qa_payment_error( C\start_guest_checkout( $f['event_id'], array( $f['type_id'] => 1 ), wp_generate_uuid4(), bin2hex( random_bytes( 32 ) ) ),
		'casa_tickets_closed', 'new reservation denied after cancellation' );
	qa_payment_error( C\submit_guest_checkout( $f['event_id'], $f['reservation_id'], $f['request_key'], $f['secret'],
		array( 'first_name' => 'QA', 'last_name' => 'Buyer', 'email' => 'buyer@example.invalid', 'phone' => '+54 11 5555 0101', 'newsletter' => '0' ) ),
		'casa_tickets_closed', 'existing order cannot replay checkout after cancellation' );
	qa_payment_check( 'pending' === wc_get_order( $f['order_id'] )->get_status(), 'unpaid Woo order evidence preserved' );
	qa_cancel_event( $f['event_id'] );
	qa_payment_check( 'cancelled' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status,
		'repeated cancellation is idempotent' );

	$f = qa_payment_fixture();
	qa_payment_result( C\claim_payment_attempt_dispatch( $f['event_id'], $f['reservation_id'], $f['attempt_key'] ), 'rejected-payment dispatch claimed' );
	$gateway = new Qa_Cancel_Gateway(); $gateway->status = 'declined';
	qa_payment_result( C\reconcile_payment_attempt( $f['event_id'], $f['attempt_key'], $gateway ), 'rejected payment reconciled' );
	$buyer_status = C\buyer_purchase_status( $f['event_id'], $f['reservation_id'], $f['request_key'], $f['secret'] );
	qa_payment_check( is_array( $buyer_status ) && 'rejected' === $buyer_status['state'], 'guest sees verified rejection' );
	qa_payment_check( true === C\send_buyer_incident_notice( $f['order_id'], 'payment_rejected' ), 'rejection notice sent' );
	qa_payment_check( 1 === count( $buyer_mail() ) && str_contains( (string) $buyer_mail()[0]['message'], 'Contactanos antes de realizar otro intento' ),
		'rejection notice gives safe next action' );
	qa_payment_error( C\reconcile_payment_attempt( $f['event_id'], $f['attempt_key'], $gateway ),
		'casa_tickets_payment_uncertain', 'closed rejected attempt cannot be reconciled as a new payment' );
	qa_payment_check( false === C\send_buyer_incident_notice( $f['order_id'], 'payment_rejected' ) && 1 === count( $buyer_mail() ),
		'rejected reconciliation cannot duplicate notice' );
	$GLOBALS['qa_cancel_mail'] = array();

	$f = qa_payment_fixture();
	qa_payment_result( C\claim_payment_attempt_dispatch( $f['event_id'], $f['reservation_id'], $f['attempt_key'] ), 'delivery-fixture dispatch claimed' );
	$gateway = new Qa_Cancel_Gateway(); $gateway->status = 'approved';
	qa_payment_result( C\reconcile_payment_attempt( $f['event_id'], $f['attempt_key'], $gateway ), 'delivery-fixture payment verified' );
	for ( $attempt_number = 1; $attempt_number <= 3; ++$attempt_number ) {
		$wpdb->query( $wpdb->prepare( "UPDATE " . C\ticket_mail_table() . " SET next_attempt = 0 WHERE order_id = %d AND status IN ('pending','retry')", $f['order_id'] ) );
		qa_payment_error( C\send_ticket_confirmation_email( $f['order_id'] ), 'casa_tickets_ticket_mail_failed',
			'delivery failure attempt ' . $attempt_number );
	}
	qa_payment_check( 'blocked' === C\buyer_delivery_state( $f['order_id'] ), 'three delivery failures require buyer action' );
	$GLOBALS['qa_cancel_mail'] = array();
	qa_payment_check( true === C\send_buyer_incident_notice( $f['order_id'], 'delivery_failed' ), 'delivery incident notice sent' );
	qa_payment_check( 1 === count( $buyer_mail() ) && str_contains( (string) $buyer_mail()[0]['message'], 'No realices otro pago' ),
		'delivery notice does not invite a second payment' );
	qa_payment_check( false === C\send_buyer_incident_notice( $f['order_id'], 'delivery_failed' ) && 1 === count( $buyer_mail() ),
		'delivery incident notice is idempotent' );
	$GLOBALS['qa_cancel_mail'] = array();

	$f = qa_payment_fixture();
	qa_cancel_event( $f['event_id'] );
	qa_payment_check( 'manual_resolution' === C\payment_attempt_row( $f['attempt_key'] )->status
		&& 'payment_pending' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status,
		'prepared unsent attempt stays visible with financial hold' );
	qa_payment_error( C\claim_payment_attempt_dispatch( $f['event_id'], $f['reservation_id'], $f['attempt_key'] ),
		'casa_tickets_payment_pending', 'prepared attempt cannot dispatch after cancellation' );

	$f = qa_payment_fixture();
	qa_payment_result( C\claim_payment_attempt_dispatch( $f['event_id'], $f['reservation_id'], $f['attempt_key'] ), 'unknown dispatch claimed without POST' );
	$gateway = new Qa_Cancel_Gateway();
	qa_payment_check( true === C\acquire( $f['event_id'] ), 'reconciliation holds event lock for concurrency test' );
	$flags = array( '-d', 'extension_dir=' . getenv( 'LCDA_TEST_EXTDIR' ), '-d', 'extension=mysqli', '-d', 'extension=zip',
		'-d', 'extension=curl', '-d', 'extension=mbstring', '-d', 'extension=openssl', '-d', 'extension=gd', '-d', 'extension=intl', '-d', 'extension=fileinfo' );
	$command = array_merge( array( getenv( 'LCDA_TEST_PHP' ) ), $flags,
		array( __DIR__ . '/cancellation-race-worker.php', (string) $f['event_id'] ) );
	$worker = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$pipes, getenv( 'LCDA_QA_ROOT' ), getenv() );
	qa_payment_check( is_resource( $worker ), 'independent cancellation worker started' );
	fclose( $pipes[0] );
	qa_payment_error( C\reconcile_payment_attempt( $f['event_id'], $f['attempt_key'], $gateway ),
		'casa_tickets_payment_uncertain', 'concurrent reconciliation keeps unknown hold' );
	$worker_out = stream_get_contents( $pipes[1] ); $worker_error = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] ); fclose( $pipes[2] );
	$worker_exit = proc_close( $worker );
	qa_payment_check( 0 === $worker_exit && '' === trim( $worker_out ) && '' === trim( $worker_error )
		&& ! E\Event::get( $f['event_id'] )->is_cancelled(), 'concurrent cancellation fails closed under reconciliation lock' );
	C\release( $f['event_id'] );
	qa_cancel_event( $f['event_id'] );
	qa_payment_error( C\reconcile_payment_attempt( $f['event_id'], $f['attempt_key'], $gateway ),
		'casa_tickets_payment_uncertain', 'unknown evidence retains financial uncertainty' );
	qa_payment_check( 'payment_pending' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status
		&& ! wc_get_order( $f['order_id'] )->get_date_paid(), 'uncertain payment does not invent approval' );
	$gateway->status = 'approved';
	$GLOBALS['qa_cancel_mail'] = array();
	$approved = qa_payment_result( C\reconcile_payment_attempt( $f['event_id'], $f['attempt_key'], $gateway ),
		'late verified approval reconciled' );
	qa_payment_check( 'approved' === $approved['status'] && false === $approved['admission']
		&& 'paid' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status
		&& wc_get_order( $f['order_id'] )->get_date_paid()
		&& 'qa-approved-1' === wc_get_order( $f['order_id'] )->get_transaction_id(),
		'late approval remains financially recorded without admission' );
	qa_payment_check( array( 'cancelled', 'cancelled' ) === qa_cancel_statuses( $f['order_id'] ),
		'late paid units persist as invalidated ticket records' );
	$visible = C\ticket_records_for_order( $f['order_id'] );
	qa_payment_check( is_array( $visible ) && 2 === count( $visible )
		&& ! array_filter( $visible, static fn( $ticket ) => 'cancelled_event' !== $ticket['status'] || '' !== $ticket['ticket_code'] ),
		'buyer-visible ticket records have no usable code or admission status' );
	qa_payment_error( C\ticket_confirmation_data( $f['order_id'] ), 'casa_tickets_ticket_cancelled',
		'admission confirmation cannot be rendered' );
	qa_payment_error( C\reminder_data( $f['order_id'] ), 'casa_tickets_reminder_event',
		'reminder cannot be rendered' );
	qa_payment_check( ! apply_filters( 'woocommerce_email_enabled_customer_processing_order', true, wc_get_order( $f['order_id'] ) ),
		'native Woo buyer confirmation suppressed' );
	$replay = qa_payment_result( C\reconcile_payment_attempt( $f['event_id'], $f['attempt_key'], $gateway ), 'repeated reconciliation' );
	qa_payment_check( $replay['replayed'] && false === $replay['admission']
		&& array( 'cancelled', 'cancelled' ) === qa_cancel_statuses( $f['order_id'] ),
		'repeated approval preserves one payment and two invalid units' );
	qa_payment_check( ! $buyer_mail(), 'no buyer admission email sent for cancelled event' );
	qa_payment_check( true === C\send_cancellation_notice( $f['order_id'] ), 'late approved purchase receives cancellation notice' );
	qa_payment_check( 1 === count( $buyer_mail() ) && false === C\send_cancellation_notice( $f['order_id'] ),
		'late approval cancellation notice is not duplicated' );
	$GLOBALS['qa_cancel_mail'] = array();

	// A normally paid order has queued mail and issued units before cancellation.
	$f = qa_payment_fixture();
	qa_payment_result( C\claim_payment_attempt_dispatch( $f['event_id'], $f['reservation_id'], $f['attempt_key'] ), 'pre-cancellation approval claimed' );
	$gateway = new Qa_Cancel_Gateway(); $gateway->status = 'approved';
	qa_payment_result( C\reconcile_payment_attempt( $f['event_id'], $f['attempt_key'], $gateway ), 'pre-cancellation approval settled' );
	qa_payment_check( array( 'issued', 'issued' ) === qa_cancel_statuses( $f['order_id'] ), 'paid units initially issued' );
	$buyer_status = C\buyer_purchase_status( $f['event_id'], $f['reservation_id'], $f['request_key'], $f['secret'] );
	qa_payment_check( is_array( $buyer_status ) && 'paid' === $buyer_status['state'], 'verified payment visible to original guest' );
	qa_payment_error( C\buyer_purchase_status( $f['event_id'], $f['reservation_id'], $f['request_key'], bin2hex( random_bytes( 32 ) ) ),
		'casa_tickets_status_forbidden', 'foreign guest session denied' );
	qa_payment_error( C\buyer_purchase_status( $f['event_id'], $f['reservation_id'], wp_generate_uuid4(), $f['secret'] ),
		'casa_tickets_status_forbidden', 'invalid reservation key denied' );
	qa_payment_error( C\buyer_purchase_status( $f['event_id'], $f['reservation_id'], $f['request_key'], $f['secret'],
		time() + C\BUYER_STATUS_LIFETIME + 1 ), 'casa_tickets_status_forbidden', 'guest status access expires' );
	qa_cancel_event( $f['event_id'] );
	$buyer_status = C\buyer_purchase_status( $f['event_id'], $f['reservation_id'], $f['request_key'], $f['secret'] );
	qa_payment_check( is_array( $buyer_status ) && 'cancelled' === $buyer_status['state'], 'cancelled purchase has no approved admission state' );
	$GLOBALS['qa_cancel_mail'] = array();
	qa_payment_check( array( 'cancelled', 'cancelled' ) === qa_cancel_statuses( $f['order_id'] ),
		'cancellation durably invalidates existing admission' );
	qa_payment_error( C\ticket_confirmation_data( $f['order_id'] ), 'casa_tickets_ticket_cancelled',
		'queued confirmation is blocked after cancellation' );
	qa_payment_check( is_wp_error( C\send_ticket_confirmation_email( $f['order_id'] ) ) && ! $buyer_mail(),
		'confirmation worker sends no misleading mail' );
	qa_payment_check( false === C\send_ticket_reminder( $f['order_id'] ) && ! $buyer_mail(),
		'reminder worker sends no misleading mail' );
	qa_payment_check( true === C\send_cancellation_notice( $f['order_id'] ), 'cancellation notice sent once from queued order' );
	$cancel_mail = $buyer_mail();
	qa_payment_check( 1 === count( $cancel_mail ) && str_contains( (string) $cancel_mail[0]['message'], 'no realiza un reembolso automático' )
		&& ! str_contains( (string) $cancel_mail[0]['message'], 'presentarlos al ingresar' ),
		'cancellation notice has no admission or false refund instruction' );
	qa_payment_check( false === C\send_cancellation_notice( $f['order_id'] ) && 1 === count( $buyer_mail() ),
		'replayed cancellation cannot duplicate mail' );
	$GLOBALS['qa_cancel_mail'] = array();
	qa_payment_result( E\save_event( $f['event_id'], array( 'status' => 'active' ), null ), 'administrator reactivated event' );
	C\release( $f['event_id'] );
	qa_payment_check( array( 'cancelled', 'cancelled' ) === qa_cancel_statuses( $f['order_id'] ),
		'reactivation never reinstates invalidated units' );
	qa_payment_error( C\ticket_confirmation_data( $f['order_id'] ), 'casa_tickets_ticket_missing',
		'reactivated event still cannot issue old admission confirmation' );
	$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . C\tickets_table() . ' WHERE order_id = %d', $f['order_id'] ) );
	$request_key = wp_generate_uuid4();
	$refund = qa_payment_result( C\request_ticket_refund( $f['order_id'], array_map( 'intval', $ids ), $request_key ),
		'full refund requested for cancelled purchase' );
	qa_payment_check( 'requested' === $refund['status'] && ! wc_get_order( $f['order_id'] )->get_refunds(),
		'full refund request preserves history without claiming external completion' );
	$buyer_status = C\buyer_purchase_status( $f['event_id'], $f['reservation_id'], $f['request_key'], $f['secret'] );
	qa_payment_check( is_array( $buyer_status ) && 'refund_pending' === $buyer_status['refund_state'],
		'guest sees refund request as pending' );
	qa_payment_error( C\confirm_ticket_refund( $f['order_id'], $request_key, array( 'reference' => 'unverified' ) ),
		'casa_tickets_refund_evidence', 'unverified refund cannot complete' );
	qa_payment_check( array( 'cancelled', 'cancelled' ) === qa_cancel_statuses( $f['order_id'] )
		&& 'paid' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status
		&& ! wc_get_order( $f['order_id'] )->get_refunds(), 'refund uncertainty leaves financial and admission evidence intact' );
	add_filter( 'casa_eventos/verify_refund_evidence', static function ( $pre, $evidence, $context ) {
		return 'qa-verified-refund' === ( $evidence['fixture'] ?? '' )
			? array_merge( $context, array( 'verified' => true, 'reference' => 'qa-refund-1' ) ) : null;
	}, 10, 3 );
	$confirmed = qa_payment_result( C\confirm_ticket_refund( $f['order_id'], $request_key,
		array( 'fixture' => 'qa-verified-refund' ) ), 'synthetic verified full refund reconciled locally' );
	qa_payment_check( 'confirmed' === $confirmed['status'] && array( 'revoked', 'revoked' ) === qa_cancel_statuses( $f['order_id'] )
		&& 'refunded' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status
		&& 1 === count( wc_get_order( $f['order_id'] )->get_refunds() ),
		'only verified external evidence permits local Woo refund and capacity release' );
	$buyer_status = C\buyer_purchase_status( $f['event_id'], $f['reservation_id'], $f['request_key'], $f['secret'] );
	qa_payment_check( is_array( $buyer_status ) && 'refunded' === $buyer_status['refund_state'],
		'guest sees evidence-backed full refund' );
	qa_cancel_event( $f['event_id'] );
	$visible = C\ticket_records_for_order( $f['order_id'] );
	qa_payment_check( is_array( $visible ) && 2 === count( $visible )
		&& ! array_filter( $visible, static fn( $ticket ) => 'revoked' !== $ticket['status'] || '' !== $ticket['ticket_code'] ),
		'cancelled-event display preserves verified refund status without exposing admission code' );
	$export = C\export_order_rows( wc_get_order( $f['order_id'] ), $f['event_id'] );
	qa_payment_check( 1 === count( $export ) && 'NO' === $export[0][11] && 0 === $export[0][8]
		&& '' === $export[0][9] && str_contains( $export[0][12], 'pedido reembolsado' ),
		'door export preserves verified refund status and no admission identifier' );
	qa_payment_check( ! C\payment_endpoint_enabled() && ! C\checkout_enabled(), 'public payment gates remain closed' );
	echo "Cancellation real $storage suite passed.\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL ' . $error->getMessage() . "\n" );
	exit( 1 );
}
