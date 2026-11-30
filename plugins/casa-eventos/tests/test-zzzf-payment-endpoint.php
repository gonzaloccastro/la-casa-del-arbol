<?php
/** B2.3B-2A offline endpoint contract; synthetic tokens and injected HTTP only. */
use CasaEventos\Commerce;

t_group( 'T4-B2.3B-2A/payment endpoint' );
t_eq( false, Commerce\checkout_enabled(), 'public checkout is disabled by default' );
t_eq( false, Commerce\payment_endpoint_enabled(), 'payment action is disabled without explicit constant' );
t_ok( isset( $GLOBALS['t_hooks']['admin_post_nopriv_lcda_ticket_pay'] ), 'guest POST action registered' );
t_ok( isset( $GLOBALS['t_hooks']['admin_post_lcda_ticket_pay'] ), 'logged-in POST action registered' );

$reservation = $GLOBALS['wpdb']->rows[0];
$order = $GLOBALS['t10_order'];
$reservation->status = 'checkout_active';
$reservation->attempt_hash = '';
$reservation->expires_at = time() + 900;
$order->status = 'pending'; $order->paid = false; $order->transaction_id = '';
$GLOBALS['wpdb']->attempts = array();
$token = '12345678-1234-1234-1234-123456789abc';
$request = array( 'action' => Commerce\PAYMENT_ENDPOINT_ACTION, 'event_id' => (string) $reservation->event_id,
	'reservation_id' => (string) $reservation->id, 'request_key' => $request_key,
	'checkout_nonce' => Commerce\checkout_csrf( 'pay:' . $reservation->id, $reservation->event_id, $request_key, $secret ),
	'attempt_key' => wp_generate_uuid4(), 'token' => $token, 'payment_method_id' => '1', 'bin' => '450799' );
$body = http_build_query( $request, '', '&', PHP_QUERY_RFC3986 );
$parsed = Commerce\payment_endpoint_parse( $body );
t_eq( array( 'action', 'event_id', 'reservation_id', 'request_key', 'checkout_nonce', 'attempt_key', 'token', 'payment_method_id', 'bin' ), array_keys( $parsed ), 'exact field contract' );
t_eq( (int) $reservation->id, $parsed['reservation_id'], 'numeric IDs become integers' );
foreach ( array( 'application/x-www-form-urlencoded', 'application/x-www-form-urlencoded; charset=UTF-8',
	'APPLICATION/X-WWW-FORM-URLENCODED; CHARSET=utf-8' ) as $content_type ) {
	t_eq( true, Commerce\payment_endpoint_content_type( $content_type ), 'supported form Content-Type accepted' );
}
foreach ( array( 'application/json', 'application/x-www-form-urlencoded; charset=ISO-8859-1',
	'application/x-www-form-urlencoded; boundary=x', 'application/x-www-form-urlencoded; charset=UTF8' ) as $content_type ) {
	t_eq( false, Commerce\payment_endpoint_content_type( $content_type ), 'unsupported form Content-Type rejected' );
}
foreach ( array( $body . '&token=' . $token, $body . '&amount=1', $body . '&order_id=501',
	$body . '&pan=4111111111111111', $body . '&cvv=123', str_replace( 'token=', 'token%5B%5D=', $body ),
	str_replace( 'event_id=' . $reservation->event_id, 'event_id=0', $body ),
	str_replace( 'payment_method_id=1', 'payment_method_id=1%00', $body ),
	str_repeat( 'x', Commerce\PAYMENT_ENDPOINT_MAX_BODY + 1 ) ) as $invalid_body ) {
	t_eq( null, Commerce\payment_endpoint_parse( $invalid_body ), 'reject malformed, duplicate or extra request data' );
}
t_eq( false, Commerce\payment_endpoint_same_origin( null, 'https://casa.example/', true ), 'missing Origin denied' );
t_eq( false, Commerce\payment_endpoint_same_origin( 'https://evil.example', 'https://casa.example/', true ), 'foreign Origin denied' );
t_eq( false, Commerce\payment_endpoint_same_origin( 'http://casa.example', 'https://casa.example/', true ), 'HTTP Origin denied' );
t_eq( false, Commerce\payment_endpoint_same_origin( 'https://casa.example', 'https://casa.example/', false ), 'non-TLS request denied' );
t_eq( true, Commerce\payment_endpoint_same_origin( 'https://casa.example', 'https://casa.example/', true ), 'same HTTPS origin accepted' );
t_eq( true, Commerce\payment_endpoint_csrf_valid( $parsed, $secret ), 'owner-bound CSRF accepted' );
$bad_csrf = $parsed; $bad_csrf['checkout_nonce'] = str_repeat( '0', 64 );
t_eq( false, Commerce\payment_endpoint_csrf_valid( $bad_csrf, $secret ), 'invalid CSRF denied' );
t_eq( false, Commerce\payment_endpoint_csrf_valid( $parsed, str_repeat( 'b', 64 ) ), 'foreign-session CSRF denied' );
t_eq( 'invalid', Commerce\payment_endpoint_purchase( $parsed, '' ), 'missing session denied' );
t_eq( 'invalid', Commerce\payment_endpoint_purchase( $parsed, str_repeat( 'b', 64 ) ), 'foreign session denied' );
$foreign = $parsed; $foreign['reservation_id']++;
t_eq( 'invalid', Commerce\payment_endpoint_purchase( $foreign, $secret ), 'foreign reservation denied' );
$previous_order = $reservation->order_id;
$reservation->order_id = 999;
t_eq( 'invalid', Commerce\payment_endpoint_purchase( $parsed, $secret ), 'foreign Woo order denied' );
$reservation->order_id = $previous_order;
$base_order = ( new ReflectionProperty( $order, 'base' ) )->getValue( $order );
$base_order->total = '231.00';
t_eq( 'invalid', Commerce\payment_endpoint_purchase( $parsed, $secret ), 'tampered Woo total denied' );
$base_order->total = '230.00';
$reservation->expires_at = time() - 1;
t_eq( 'closed', Commerce\payment_endpoint_purchase( $parsed, $secret ), 'expired reservation denied' );
$reservation->expires_at = time() + 900;
t_eq( true, Commerce\payment_endpoint_purchase( $parsed, $secret ), 'valid owned pending order accepted' );
$summary = Commerce\checkout_pending_order_summary( $parsed['event_id'], $parsed['reservation_id'], $request_key, $secret, $order->get_id() );
t_eq( 23000, $summary['total'], 'pending page displays server-owned total' );
t_ok( is_wp_error( Commerce\checkout_pending_order_summary( $parsed['event_id'], $parsed['reservation_id'], $request_key,
	str_repeat( 'b', 64 ), $order->get_id() ) ), 'foreign guest session cannot read pending summary' );
$base_order->total = '231.00';
t_ok( is_wp_error( Commerce\checkout_pending_order_summary( $parsed['event_id'], $parsed['reservation_id'], $request_key,
	$secret, $order->get_id() ) ), 'tampered Woo total cannot be rendered' );
$base_order->total = '230.00';
$reservation->status = 'failed';
t_eq( 'closed', Commerce\payment_endpoint_purchase( $parsed, $secret ), 'terminal reservation cannot report payment pending' );
$reservation->status = 'checkout_active';

$sent = array();
$http = static function ( $url, $args ) use ( &$sent ) {
	$sent[] = array( $url, $args );
	$attempt = $GLOBALS['wpdb']->attempts[0];
	return t4_create_reply( 201, array( 'id' => 971344, 'site_transaction_id' => $attempt->merchant_reference,
		'site_id' => '00020220', 'amount' => (int) $attempt->amount_minor, 'currency' => 'ARS',
		'payment_type' => 'single', 'sub_payments' => array(), 'status' => 'approved',
		'status_details' => array( 'error' => null ) ) );
};
$transport = new Commerce\Payway_Sandbox_Create( 'merchant-1', '00020220', str_repeat( 'x', 32 ), $http );
$tickets_before = count( $GLOBALS['wpdb']->tickets ?? array() );
t_eq( 'uncertain', Commerce\payment_endpoint_process( $parsed, $secret, $transport ), 'POST acknowledgement is public uncertainty only' );
t_eq( 1, count( $sent ), 'one provider dispatch' );
t_eq( 23000, json_decode( $sent[0][1]['body'], true )['amount'], 'amount recomputed from frozen order' );
t_eq( 'ARS', json_decode( $sent[0][1]['body'], true )['currency'], 'currency recomputed on server' );
t_eq( 'pending', Commerce\payment_endpoint_process( $parsed, $secret, $transport ), 'duplicate submit reports pending' );
t_eq( 1, count( $sent ), 'duplicate submit causes no second dispatch' );
t_eq( 'pending', $order->get_status(), 'POST does not settle Woo order' );
t_eq( $tickets_before, count( $GLOBALS['wpdb']->tickets ?? array() ), 'POST does not issue tickets' );
t_ok( ! str_contains( wp_json_encode( Commerce\payment_endpoint_process( $parsed, $secret, $transport ) ), $token ), 'public status excludes token' );
