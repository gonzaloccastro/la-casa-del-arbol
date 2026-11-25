<?php
/** B2.3A: offline POST fixtures only; no network or financial side effects. */
use CasaEventos\Commerce;

function t4_create_reply( $code, $body ) {
	return array( 'response' => array( 'code' => $code ), 'body' => is_string( $body ) ? $body : wp_json_encode( $body ) );
}
/** Each transport fixture represents a separate, already won durable claim. */
function t4_create_with_fixture_claim( $create, $attempt, $method ) {
	$secret = bin2hex( random_bytes( 32 ) );
	$GLOBALS['wpdb']->attempts[0]->dispatch_auth_hash = hash( 'sha256', $secret );
	return $create->create( $attempt, $method, $secret );
}

t_group( 'T4-B2.3A/Payway sandbox creation' );
$row = $GLOBALS['wpdb']->attempts[0];
$row->status = 'unknown';
$row->active_slot = 1;
$attempt = Commerce\payment_attempt_result( $row, false );
$method = array( 'token' => '12345678-1234-1234-1234-123456789abc', 'payment_method_id' => 1, 'bin' => '450799' );
$payment = array( 'id' => 971344, 'site_transaction_id' => $attempt['merchant_reference'],
	'site_id' => '00020220', 'amount' => $attempt['amount_minor'], 'currency' => 'ars',
	'payment_type' => 'single', 'sub_payments' => array(), 'status' => 'approved',
	'status_details' => array( 'error' => null ) );
$requests = array();
$replies = array();
$http = static function ( $url, $args ) use ( &$requests, &$replies ) {
	$requests[] = array( $url, $args );
	return array_shift( $replies );
};
$key = str_repeat( 'x', 32 );
$create = new Commerce\Payway_Sandbox_Create( 'merchant-1', '00020220', $key, $http );
$replies = array( t4_create_reply( 201, $payment ) );
$before_reservation = $GLOBALS['wpdb']->rows[0]->status;
$before_order = $GLOBALS['t10_order']->get_status();
$before_tickets = count( $GLOBALS['wpdb']->tickets ?? array() );
$result = t4_create_with_fixture_claim( $create, $attempt, $method );
t_eq( 'acknowledged', $result['classification'] ?? null, 'approved POST is only an acknowledgement' );
t_eq( '971344', $result['transaction_id'] ?? null, 'acknowledgement has provider ID only' );
t_eq( 1, count( $requests ), 'one POST per invocation' );
t_eq( 'https://developers.decidir.com/api/v2/payments', $requests[0][0], 'fixed sandbox destination' );
t_eq( 'POST', $requests[0][1]['method'], 'exact HTTP method' );
t_eq( $key, $requests[0][1]['headers']['apikey'], 'private key is sent only as API header' );
t_eq( 0, $requests[0][1]['redirection'], 'redirects disabled' );
t_eq( true, $requests[0][1]['sslverify'], 'TLS verification enabled' );
$body = json_decode( $requests[0][1]['body'], true );
t_eq( array( 'site_transaction_id', 'token', 'payment_method_id', 'bin', 'amount', 'currency', 'installments', 'payment_type', 'sub_payments' ), array_keys( $body ), 'minimal documented payment fields only' );
t_eq( $attempt['merchant_reference'], $body['site_transaction_id'], 'frozen reference used' );
t_eq( $attempt['amount_minor'], $body['amount'], 'frozen minor-unit amount used' );
t_eq( 'ARS', $body['currency'], 'frozen ARS used' );
t_eq( 1, $body['installments'], 'single installment only' );
t_eq( array(), $body['sub_payments'], 'no distributed payments' );
t_eq( false, isset( $body['card_data'] ), 'no cardholder payload' );
t_eq( $before_reservation, $GLOBALS['wpdb']->rows[0]->status, 'POST never releases or sells stock' );
t_eq( $before_order, $GLOBALS['t10_order']->get_status(), 'POST never completes Woo order' );
t_eq( $before_tickets, count( $GLOBALS['wpdb']->tickets ?? array() ), 'POST never issues tickets' );

$requests = array();
foreach ( array( array( null, '00020220', $key ), array( 'merchant-1', null, $key ),
	array( 'merchant-1', '00020220', '' ) ) as $config ) {
	$rejected = false;
	try { new Commerce\Payway_Sandbox_Create( $config[0], $config[1], $config[2], $http ); }
	catch ( InvalidArgumentException $exception ) { $rejected = true; }
	t_ok( $rejected, 'incomplete configuration rejected' );
}
foreach ( array( 'status' => 'prepared', 'amount_minor' => 1, 'merchant_reference' => 'other',
	'currency' => 'USD', 'order_id' => 999, 'replayed' => true ) as $field => $wrong ) {
	$invalid = $attempt;
	$invalid[ $field ] = $wrong;
	t_eq( null, t4_create_with_fixture_claim( $create, $invalid, $method ), 'invalid or unclaimed attempt rejected: ' . $field );
}
$row->status = 'prepared';
t_eq( null, t4_create_with_fixture_claim( $create, $attempt, $method ), 'durable ledger must show claimed state' );
$row->status = 'unknown';
foreach ( array( 'token' => 'invalid-token', 'payment_method_id' => '1', 'bin' => '45079' ) as $field => $wrong ) {
	$invalid = $method;
	$invalid[ $field ] = $wrong;
	t_eq( null, t4_create_with_fixture_claim( $create, $attempt, $invalid ), 'invalid payment method rejected: ' . $field );
}
t_eq( 0, count( $requests ), 'all validation failures avoid POST' );

$requests = array();
$rejected_payment = $payment;
$rejected_payment['status'] = 'rejected';
$rejected_payment['status_details']['error'] = array( 'type' => 'declined' );
$replies = array( t4_create_reply( 201, $rejected_payment ) );
t_eq( 'reported_rejection', t4_create_with_fixture_claim( $create, $attempt, $method )['classification'] ?? null, 'provider rejection is a report, not settlement' );
t_eq( $before_reservation, $GLOBALS['wpdb']->rows[0]->status, 'reported rejection does not release stock' );

foreach ( array( 'site_transaction_id' => 'other', 'site_id' => '99999999',
	'amount' => $payment['amount'] + 1, 'currency' => 'usd' ) as $field => $wrong ) {
	$bad = $payment;
	$bad[ $field ] = $wrong;
	$replies = array( t4_create_reply( 201, $bad ) );
	t_eq( null, t4_create_with_fixture_claim( $create, $attempt, $method ), 'response mismatch unresolved: ' . $field );
	t_eq( 'identity_mismatch', $create->last_error_code(), 'identity mismatch classified' );
}
foreach ( array( t4_create_reply( 429, array( 'secret' => $method['token'] ) ),
	t4_create_reply( 500, array( 'secret' => $method['token'] ) ),
	t4_create_reply( 201, '' ), t4_create_reply( 201, '{broken' ),
	t4_create_reply( 201, array( 'unexpected' => true ) ) ) as $reply ) {
	$replies = array( $reply );
	$before = count( $requests );
	t_eq( null, t4_create_with_fixture_claim( $create, $attempt, $method ), 'HTTP or invalid body stays unresolved' );
	t_eq( $before + 1, count( $requests ), 'failure never retries POST' );
}
$replies = array( new WP_Error( 'http_request_failed', 'timeout ' . $method['token'] ) );
$before = count( $requests );
t_eq( null, t4_create_with_fixture_claim( $create, $attempt, $method ), 'timeout stays unresolved' );
t_eq( $before + 1, count( $requests ), 'timeout never retries POST' );
t_eq( 'timeout', $create->last_error_code(), 'timeout classified without message' );
$replies = array( new WP_Error( 'http_request_failed', 'connection ' . $method['token'] ) );
$before = count( $requests );
t_eq( null, t4_create_with_fixture_claim( $create, $attempt, $method ), 'connection failure stays unresolved' );
t_eq( $before + 1, count( $requests ), 'connection failure never retries POST' );
t_eq( 'connection', $create->last_error_code(), 'connection classified without message' );
$replies = array( t4_create_reply( 201, array_merge( $payment, array( 'status' => 'pending' ) ) ) );
t_eq( null, t4_create_with_fixture_claim( $create, $attempt, $method ), 'unknown provider status stays unresolved' );
t_eq( 'unresolved_status', $create->last_error_code(), 'unknown status classified' );
t_ok( ! str_contains( wp_json_encode( array( $result, $create->last_error_code() ) ), $method['token'] ), 'diagnostics exclude token' );
t_ok( ! str_contains( wp_json_encode( array( $result, $create->last_error_code() ) ), $key ), 'diagnostics exclude private key' );
t_eq( $before_order, $GLOBALS['t10_order']->get_status(), 'failures do not complete order' );
t_eq( $before_tickets, count( $GLOBALS['wpdb']->tickets ?? array() ), 'failures do not issue tickets' );
