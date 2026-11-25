<?php
/** B2.3B-1 backend-only dispatch. No public action or payment settlement. */
namespace CasaEventos\Commerce;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** The caller supplies purchase credentials and ephemeral Payway token data only. */
function dispatch_payway_payment( array $purchase, array $payment_method, Payway_Sandbox_Create $transport ) {
	$purchase_keys = array( 'event_id', 'reservation_id', 'request_key', 'session_secret', 'attempt_key' );
	$method_keys = array( 'token', 'payment_method_id', 'bin' );
	$provided_purchase = array_keys( $purchase );
	$provided_method = array_keys( $payment_method );
	sort( $purchase_keys ); sort( $provided_purchase );
	sort( $method_keys ); sort( $provided_method );
	if ( $purchase_keys !== $provided_purchase || $method_keys !== $provided_method
		|| ! is_int( $purchase['event_id'] ) || $purchase['event_id'] <= 0
		|| ! is_int( $purchase['reservation_id'] ) || $purchase['reservation_id'] <= 0
		|| ! is_string( $purchase['request_key'] ) || ! is_string( $purchase['attempt_key'] )
		|| ! checkout_session_hash( $purchase['session_secret'] )
		|| ! is_string( $payment_method['token'] )
		|| ! preg_match( '/^[a-fA-F0-9]{8}-(?:[a-fA-F0-9]{4}-){3}[a-fA-F0-9]{12}$/D', $payment_method['token'] )
		|| ! is_int( $payment_method['payment_method_id'] ) || $payment_method['payment_method_id'] <= 0
		|| ! is_string( $payment_method['bin'] ) || ! preg_match( '/^[0-9]{6}$/D', $payment_method['bin'] ) ) {
		return error( 'payment_request', 'Los datos del intento no son validos.' );
	}
	$attempt = prepare_payment_attempt( $purchase['event_id'], $purchase['reservation_id'],
		$purchase['request_key'], $purchase['session_secret'], $purchase['attempt_key'] );
	if ( is_wp_error( $attempt ) ) { return $attempt; }
	if ( 'prepared' !== $attempt['status'] ) {
		return error( 'payment_pending', 'El intento requiere conciliacion antes de otro envio.' );
	}
	$claimed = claim_payment_attempt_dispatch( $purchase['event_id'], $purchase['reservation_id'], $purchase['attempt_key'] );
	if ( is_wp_error( $claimed ) ) { return $claimed; }
	$secret = $claimed['dispatch_secret'];
	unset( $claimed['dispatch_secret'] );
	// claim_payment_attempt_dispatch released the event lock before returning.
	try { $ack = $transport->create( $claimed, $payment_method, $secret ); }
	catch ( \Throwable $exception ) { $ack = null; }
	$marked = mark_payment_attempt_reconciliation_required( $purchase['event_id'], $purchase['attempt_key'] );
	if ( is_wp_error( $marked ) ) { return error( 'payment_uncertain', 'El intento requiere conciliacion.' ); }
	return array( 'attempt_id' => $claimed['id'], 'status' => 'reconciliation_required',
		'classification' => is_array( $ack ) && in_array( $ack['classification'] ?? null, array( 'acknowledged', 'reported_rejection' ), true )
			? $ack['classification'] : 'uncertain' );
}
