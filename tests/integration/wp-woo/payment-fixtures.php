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
	echo "Observed ARS 200.00 base + ARS 30.00 fee = ARS 230.00; amount_minor 23000; reference $reference\n";
	echo "WordPress/WooCommerce real payment fixture suite passed.\n";
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL payment fixture: ' . $error->getMessage() . "\n" ); exit( 1 ); }
