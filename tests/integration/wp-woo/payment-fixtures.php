<?php
/** One real, offline purchase and payment-attempt lifecycle in the run-owned WordPress database. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$site = getenv( 'LCDA_QA_ROOT' ) . '/site/wordpress';
require $site . '/wp-load.php';

require __DIR__ . '/payment-fixture-shared.php';

try {
    extract( qa_payment_fixture(), EXTR_OVERWRITE );
    global $wpdb;
	// Presentation reads the owned reservation, not posted amounts or current settings.
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	$_POST['total'] = '0.01';
	update_option( \CasaEventos\Commerce\SERVICE_CHARGE_OPTION, '99.00' );
	ob_start();
	\CasaEventos\Commerce\checkout_guest_form( $event_id, array( 'id' => $reservation_id, 'expires_at' => 0 ), $request_key, $secret );
	$html = ob_get_clean();
	update_option( \CasaEventos\Commerce\SERVICE_CHARGE_OPTION, '15.00' );
	unset( $_POST['total'] );
	foreach ( array( 'Disposable payment QA event', 'General', 'Cantidad: 2', 'ARS 200.00', 'ARS 30.00', 'ARS 230.00', '15.00%', 'QA, sin pago',
		wp_date( 'd/m/Y \a \l\a\s H:i', (int) $row->expires_at, new DateTimeZone( $event->timezone() ) ) ) as $text ) {
		qa_payment_check( false !== strpos( $html, $text ), 'buyer summary includes frozen ' . $text );
	}
	foreach ( array( $secret, $row->session_hash, 'buyer@example.invalid', '_lcda_ticket_artist_allocation', 'ARS 0.01', '99.00%', 'Continuar al pago' ) as $private ) {
		qa_payment_check( false === strpos( $html, $private ), 'buyer summary excludes private data and untrusted amounts' );
	}
	qa_payment_check( strpos( $html, 'Resumen de tu reserva' ) < strpos( $html, '<form' ), 'summary precedes buyer form' );
	$replay = qa_payment_result( \CasaEventos\Commerce\prepare_payment_attempt(
		$event_id, $reservation_id, $request_key, $secret, $attempt_key ), 'same-key attempt replayed' );
	qa_payment_check( $replay['replayed'] && $replay['id'] === $attempt['id']
		&& $replay['merchant_reference'] === $reference && $replay['amount_minor'] === $attempt['amount_minor'],
		'same-key replay preserves financial identity' );
	qa_payment_error( \CasaEventos\Commerce\prepare_payment_attempt(
		$event_id, $reservation_id, $request_key, $secret, wp_generate_uuid4() ),
		'casa_tickets_payment_pending', 'different-key attempt blocked' );

	$claim = qa_payment_result( \CasaEventos\Commerce\claim_payment_attempt_dispatch(
		$event_id, $reservation_id, $attempt_key ), 'real durable dispatch claimed' );
	$dispatch_secret = $claim['dispatch_secret'];
	$stored = \CasaEventos\Commerce\payment_attempt_row( $attempt_key );
	qa_payment_check( 'unknown' === $claim['status'] && 'unknown' === $stored->status
		&& $claim['id'] === $attempt['id'] && $claim['merchant_reference'] === $reference
		&& $claim['amount_minor'] === $pricing['total']
		&& preg_match( '/^[a-f0-9]{64}$/D', $dispatch_secret )
		&& hash_equals( $stored->dispatch_auth_hash, hash( 'sha256', $dispatch_secret ) ),
		'claim persisted unknown state and hashed single-use authorization' );
	qa_payment_error( \CasaEventos\Commerce\claim_payment_attempt_dispatch(
		$event_id, $reservation_id, $attempt_key ), 'casa_tickets_payment_pending', 'subsequent dispatch claim blocked' );
	$consumable = $claim; unset( $consumable['dispatch_secret'] );
	qa_payment_check( false === \CasaEventos\Commerce\consume_payment_dispatch( $consumable, str_repeat( '0', 64 ) ),
		'wrong authorization cannot consume' );
	qa_payment_check( true === \CasaEventos\Commerce\consume_payment_dispatch( $consumable, $dispatch_secret ),
		'valid authorization consumed once' );
	qa_payment_check( false === \CasaEventos\Commerce\consume_payment_dispatch( $consumable, $dispatch_secret ),
		'authorization replay rejected' );
	$stored = \CasaEventos\Commerce\payment_attempt_row( $attempt_key );
	qa_payment_check( 'unknown' === $stored->status && '' === $stored->dispatch_auth_hash
		&& $reference === $stored->merchant_reference && $pricing['total'] === (int) $stored->amount_minor,
		'consumed attempt retains unknown state and immutable financial identity' );
	qa_payment_check( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\payment_attempts_table()
		. ' WHERE reservation_id = %d', $reservation_id ) ), 'no second attempt created' );

	$order = wc_get_order( $order_id );
	$type = wc_get_product( $type_id );
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	$tickets = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\tickets_table()
		. ' WHERE order_id = %d', $order_id ) );
	qa_payment_check( 'pending' === $order->get_status() && ! $order->get_date_paid()
		&& 'payment_pending' === $row->status && $stock_before === (int) $type->get_stock_quantity( 'edit' )
		&& 0 === $tickets, 'no settlement, stock reduction or ticket issuance' );
	$held = \CasaEventos\Commerce\reservation_held( array( $row ), time() + 3600 );
	qa_payment_check( ! is_wp_error( $held ) && 2 === $held['global'] && 2 === $held['types'][ $type_id ],
		'unresolved attempt retains two units after checkout expiry' );
	qa_payment_check( ! \CasaEventos\Commerce\checkout_enabled() && ! $event->tickets_on_sale()
		&& ! $order->needs_payment(), 'public checkout and order payment remain closed' );
	qa_payment_check( (int) get_option( \CasaEventos\Commerce\PAYMENT_RECOVERY_OPTION, 0 ) === \CasaEventos\Commerce\PAYMENT_RECOVERY_SCHEMA,
		'recovery schema installed in disposable site' );
	$lookup = new class implements \CasaEventos\Commerce\Payway_Query_Transport {
		public $response;
		public $calls = 0;
		public function lookup( $reference ) { ++$this->calls; return $this->response; }
	};
	$gateway = new \CasaEventos\Commerce\Payway_Gateway( array( 'merchant_id' => 'merchant-1', 'site_id' => '00020220' ), $lookup );
	$payment = array( 'id' => 971344, 'site_transaction_id' => $reference,
		'site_id' => '00020220', 'amount' => $pricing['total'], 'currency' => 'ARS',
		'payment_type' => 'single', 'sub_payments' => array(), 'status' => 'pending',
		'status_details' => array( 'error' => null ) );
	$lookup->response = array( 'authenticated' => true, 'http_status' => 200,
		'merchant_id' => 'merchant-1', 'payment' => $payment );
	$recovery_now = time() + 61;
	$recovery_status = \CasaEventos\Commerce\run_payment_recovery( $gateway, $recovery_now );
	qa_payment_check( 'pending' === $recovery_status, 'real recovery schedules unknown provider result' );
	$job = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . \CasaEventos\Commerce\payment_recovery_table() . ' WHERE attempt_id = %d', $attempt['id'] ) );
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	qa_payment_check( $job && 'pending' === $job->status && 1 === (int) $job->attempts
		&& 'payment_pending' === $row->status && 'pending' === wc_get_order( $order_id )->get_status(),
		'unknown lookup persists retry and retains order and reservation' );
	qa_payment_check( 'idle' === \CasaEventos\Commerce\run_payment_recovery( $gateway, $recovery_now ) && 1 === $lookup->calls,
		'concurrent wake cannot requery before due time' );
	$lookup->response['payment']['status'] = 'rejected';
	qa_payment_check( 'settled' === \CasaEventos\Commerce\run_payment_recovery( $gateway, (int) $job->due_at ),
		'verified provider rejection settles through existing reconciler' );
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	$stored = \CasaEventos\Commerce\payment_attempt_row( $attempt_key );
	qa_payment_check( 'declined' === $stored->status && null === $stored->active_slot
		&& 'checkout_active' === $row->status && 'pending' === wc_get_order( $order_id )->get_status(),
		'rejected result releases pending hold without marking Woo paid' );
	qa_payment_check( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\tickets_table()
		. ' WHERE order_id = %d', $order_id ) ), 'rejected result issues no tickets' );

	// A separate persisted purchase proves approval and idempotent ticket issuance.
	extract( qa_payment_fixture(), EXTR_OVERWRITE );
	$claim = qa_payment_result( \CasaEventos\Commerce\claim_payment_attempt_dispatch( $event_id, $reservation_id, $attempt_key ),
		'second attempt claimed without sending payment' );
	$reference = $claim['merchant_reference'];
	$lookup->response['payment'] = array( 'id' => 971345, 'site_transaction_id' => $reference,
		'site_id' => '00020220', 'amount' => $pricing['total'], 'currency' => 'ARS',
		'payment_type' => 'single', 'sub_payments' => array(), 'status' => 'approved',
		'status_details' => array( 'error' => null ) );
	qa_payment_check( 'settled' === \CasaEventos\Commerce\run_payment_recovery( $gateway, time() + 61 ),
		'verified provider approval settles through existing reconciler' );
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	$order = wc_get_order( $order_id );
	$stored = \CasaEventos\Commerce\payment_attempt_row( $attempt_key );
	$tickets = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\tickets_table()
		. ' WHERE order_id = %d', $order_id ) );
	qa_payment_check( 'approved' === $stored->status && 'paid' === $row->status && $order->get_date_paid()
		&& in_array( $order->get_status(), array( 'processing', 'completed' ), true ) && 2 === $tickets,
		'approved result completes Woo and issues exactly two tickets' );
	qa_payment_check( 'idle' === \CasaEventos\Commerce\run_payment_recovery( $gateway, time() + 3600 )
		&& 2 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\tickets_table()
		. ' WHERE order_id = %d', $order_id ) ), 'repeated recovery does not duplicate tickets' );
	$wpdb->query( $wpdb->prepare( "UPDATE " . \CasaEventos\Commerce\payment_recovery_table()
		. " SET status = 'running', lease_until = %d WHERE attempt_id = %d", time() - 1, $attempt['id'] ) );
	qa_payment_check( 'repaired' === \CasaEventos\Commerce\run_payment_recovery( $gateway, time() ),
		'crash after settlement repairs stale operational lease' );
	$job = $wpdb->get_row( $wpdb->prepare( 'SELECT status,last_code FROM ' . \CasaEventos\Commerce\payment_recovery_table()
		. ' WHERE attempt_id = %d', $attempt['id'] ) );
	qa_payment_check( 'settled' === $job->status && 'approved' === $job->last_code
		&& 2 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\tickets_table()
		. ' WHERE order_id = %d', $order_id ) ), 'crash repair preserves issued tickets' );

	// Exhausted automatic lookup does not prevent a later verified manual reconciliation.
	extract( qa_payment_fixture(), EXTR_OVERWRITE );
	qa_payment_result( \CasaEventos\Commerce\claim_payment_attempt_dispatch( $event_id, $reservation_id, $attempt_key ),
		'late-result attempt claimed without sending payment' );
	$lookup->response['payment'] = array( 'id' => 971346, 'site_transaction_id' => $reference,
		'site_id' => '00020220', 'amount' => $pricing['total'], 'currency' => 'ARS',
		'payment_type' => 'single', 'sub_payments' => array(), 'status' => 'approved',
		'status_details' => array( 'error' => null ) );
	$wpdb->query( $wpdb->prepare( "INSERT INTO " . \CasaEventos\Commerce\payment_recovery_table()
		. " (attempt_id,status,attempts,due_at,lease_until,last_code,updated_gmt) VALUES (%d,'manual_intervention',6,0,0,'exhausted',%s)",
		$attempt['id'], gmdate( 'Y-m-d H:i:s' ) ) );
	qa_payment_check( 'idle' === \CasaEventos\Commerce\run_payment_recovery( $gateway, time() + 61 ),
		'exhausted attempt is not queried automatically' );
	$late = qa_payment_result( \CasaEventos\Commerce\reconcile_payment_attempt( $event_id, $attempt_key, $gateway ),
		'late verified result remains manually reconcilable' );
	qa_payment_check( 'approved' === $late['status'] && 'paid' === \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id )->status
		&& wc_get_order( $order_id )->get_date_paid(), 'manual verified approval settles held purchase' );
	qa_payment_check( 'repaired' === \CasaEventos\Commerce\run_payment_recovery( $gateway, time() + 62 ),
		'late verified settlement repairs manual operational status' );
	$job = $wpdb->get_row( $wpdb->prepare( 'SELECT status,last_code FROM ' . \CasaEventos\Commerce\payment_recovery_table()
		. ' WHERE attempt_id = %d', $attempt['id'] ) );
	qa_payment_check( 'settled' === $job->status && 'approved' === $job->last_code,
		'late result no longer appears as unresolved manual intervention' );
	echo "Observed ARS 200.00 base + ARS 30.00 fee = ARS 230.00; amount_minor 23000; reference $reference\n";
	echo "WordPress/WooCommerce real payment fixture suite passed.\n";
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL payment fixture: ' . $error->getMessage() . "\n" ); exit( 1 ); }
