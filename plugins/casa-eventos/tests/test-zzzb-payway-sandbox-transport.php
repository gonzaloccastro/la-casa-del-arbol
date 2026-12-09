<?php
/** Offline tests: every HTTP response is injected; no Payway connection. */
use CasaEventos\Commerce;

function wp_remote_retrieve_response_code( $response ) { return $response['response']['code'] ?? null; }
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? null; }
function t4_payway_reply( $code, $body ) {
	return array( 'response' => array( 'code' => $code ), 'body' => is_string( $body ) ? $body : json_encode( $body ) );
}
function t4_payway_list( $items, $offset = 0, $more = false ) {
	return array( 'results' => $items, 'limit' => 50, 'offset' => $offset, 'has_more' => $more );
}

t_group( 'T4-B2.2C/Payway sandbox transport' );
$reference = 'LCDA-' . str_repeat( 'A', 32 );
$payment = array( 'id' => 971344, 'site_transaction_id' => $reference, 'site_id' => '00020220',
	'amount' => 2000, 'currency' => 'ars', 'status' => 'approved', 'status_details' => array( 'error' => null ),
	'payment_type' => 'single', 'sub_payments' => array() );
$requests = array();
$replies = array();
$http = static function ( $url, $args ) use ( &$requests, &$replies ) {
	$requests[] = array( $url, $args );
	return array_shift( $replies );
};
$transport = new Commerce\Payway_Sandbox_Transport( 'merchant-1', '00020220', str_repeat( 'x', 32 ), $http );
$replies = array( t4_payway_reply( 200, array( 'name' => 'Payway', 'version' => '2', 'build_time' => 'sandbox' ) ) );
t_eq( true, $transport->healthcheck(), 'healthcheck succeeds' );
t_eq( 'https://developers.decidir.com/api/v2/healthcheck', $requests[0][0], 'sandbox host and path are fixed' );
t_eq( 0, $requests[0][1]['redirection'], 'redirects are disabled' );
t_eq( true, $requests[0][1]['sslverify'], 'TLS verification is required' );
t_ok( $requests[0][1]['timeout'] > 0 && $requests[0][1]['timeout'] <= 10, 'network timeout is finite' );
t_eq( str_repeat( 'x', 32 ), $requests[0][1]['headers']['apikey'], 'private key uses documented header' );
$replies = array( t4_payway_reply( 200, array() ) );
t_ok( ! $transport->healthcheck(), 'empty healthcheck response is unresolved' );
t_eq( 'invalid_response', $transport->last_error_code(), 'empty healthcheck is classified' );

$requests = array();
$healthcheck_only = new Commerce\Payway_Sandbox_Transport( null, null, str_repeat( 'x', 32 ), $http );
$replies = array( t4_payway_reply( 200, array( 'name' => 'Payway', 'version' => '2', 'build_time' => 'sandbox' ) ) );
t_eq( true, $healthcheck_only->healthcheck(), 'private key alone permits healthcheck' );
t_eq( 1, count( $requests ), 'key-only healthcheck makes one request' );
t_eq( 'https://developers.decidir.com/api/v2/healthcheck', $requests[0][0], 'key-only request uses fixed sandbox route' );
t_eq( str_repeat( 'x', 32 ), $requests[0][1]['headers']['apikey'], 'key-only request authenticates with private key' );
$requests = array();
t_eq( null, $healthcheck_only->lookup( $reference ), 'key-only instance refuses reconciliation' );
t_eq( 'invalid_configuration', $healthcheck_only->last_error_code(), 'missing payment identity is classified' );
t_eq( null, $healthcheck_only->lookup_by_transaction_id( 971344, array() ), 'key-only instance refuses direct payment lookup' );
t_eq( 'invalid_configuration', $healthcheck_only->last_error_code(), 'direct lookup requires payment identity' );
t_eq( 0, count( $requests ), 'missing payment identity sends no payment requests' );
foreach ( array( array( 'merchant-1', null ), array( null, '00020220' ) ) as $partial_identity ) {
	$rejected = false;
	try { new Commerce\Payway_Sandbox_Transport( $partial_identity[0], $partial_identity[1], str_repeat( 'x', 32 ), $http ); }
	catch ( InvalidArgumentException $exception ) { $rejected = true; }
	t_ok( $rejected, 'partial payment identity is rejected' );
}

$attempt = array( 'event_id' => 1, 'reservation_id' => 2, 'order_id' => 3,
	'attempt_key' => '11111111-1111-1111-1111-111111111111', 'merchant_reference' => $reference,
	'amount_minor' => 2000, 'currency' => 'ARS' );
$gateway = new Commerce\Payway_Gateway( array( 'merchant_id' => 'merchant-1', 'site_id' => '00020220' ), $transport );
$replies = array( t4_payway_reply( 200, $payment ) );
t_eq( 971344, $transport->lookup_by_transaction_id( '971344', $attempt )['id'] ?? null, 'direct lookup by Payway ID succeeds' );
t_eq( null, $transport->lookup_by_transaction_id( '../971344', $attempt ), 'unsafe transaction ID is refused' );
t_eq( 'invalid_id', $transport->last_error_code(), 'invalid transaction ID is classified' );
$wrong_attempt = $attempt;
$wrong_attempt['amount_minor'] = 2001;
$replies = array( t4_payway_reply( 200, $payment ) );
t_eq( null, $transport->lookup_by_transaction_id( 971344, $wrong_attempt ), 'direct lookup rejects a frozen amount mismatch' );
t_eq( 'identity_mismatch', $transport->last_error_code(), 'amount mismatch is classified' );
$requests = array();
$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment ) ) ), t4_payway_reply( 200, $payment ) );
t_eq( 'approved', $gateway->query_verified( $attempt )['status'] ?? null, 'single matching detail reaches adapter' );
t_eq( 2, count( $requests ), 'list is followed by detail lookup' );
t_ok( str_contains( $requests[0][0], 'siteOperationId=' . $reference ) && str_contains( $requests[0][0], 'merchantId=00020220' ), 'lookup binds reference and site' );
t_eq( 'https://developers.decidir.com/api/v2/payments/971344', $requests[1][0], 'detail uses the Payway ID' );

$replies = array( t4_payway_reply( 200, t4_payway_list( array() ) ) );
t_eq( null, $gateway->query_verified( $attempt ), 'empty result is unresolved' );
t_eq( 'not_found', $transport->last_error_code(), 'empty result is classified' );
$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment, array_merge( $payment, array( 'id' => 971345 ) ) ) ) ) );
t_eq( null, $gateway->query_verified( $attempt ), 'two matching transactions are unresolved' );
t_eq( 'ambiguous', $transport->last_error_code(), 'ambiguity is classified' );
$requests = array();
$replies = array( t4_payway_reply( 200, t4_payway_list( array(), 0, true ) ) );
t_eq( null, $gateway->query_verified( $attempt ), 'empty intermediate page is invalid' );
t_eq( 'invalid_pagination', $transport->last_error_code(), 'bad pagination is classified' );
$requests = array();
$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment ), 0, true ) ),
	t4_payway_reply( 200, t4_payway_list( array(), 50, false ) ), t4_payway_reply( 200, $payment ) );
t_eq( 'approved', $gateway->query_verified( $attempt )['status'] ?? null, 'all pages are checked before detail' );
t_ok( str_contains( $requests[1][0], 'offset=50' ), 'second page is requested' );
$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment ), 0, true ) ),
	t4_payway_reply( 200, t4_payway_list( array( $payment ), 50, false ) ) );
t_eq( null, $gateway->query_verified( $attempt ), 'duplicate across pages is unresolved' );
t_eq( 'ambiguous', $transport->last_error_code(), 'duplicate is classified' );

foreach ( array( 401 => 'unauthorized', 403 => 'forbidden', 404 => 'http_404', 429 => 'rate_limited',
	500 => 'server_error', 302 => 'redirect' ) as $code => $classification ) {
	$replies = array( t4_payway_reply( $code, array( 'message' => 'ignored' ) ) );
	t_eq( null, $gateway->query_verified( $attempt ), 'HTTP ' . $code . ' stays unresolved' );
	t_eq( $classification, $transport->last_error_code(), 'HTTP ' . $code . ' is classified' );
}
$replies = array( new WP_Error( 'http_request_failed', 'timeout' ) );
t_eq( null, $gateway->query_verified( $attempt ), 'connection timeout stays unresolved' );
t_eq( 'timeout', $transport->last_error_code(), 'timeout is classified without logging text' );
$replies = array( new WP_Error( 'http_request_failed', 'connection failed' ) );
t_eq( null, $gateway->query_verified( $attempt ), 'connection failure stays unresolved' );
t_eq( 'connection', $transport->last_error_code(), 'connection failure is classified' );
$replies = array( t4_payway_reply( 200, '{broken' ) );
t_eq( null, $gateway->query_verified( $attempt ), 'invalid JSON stays unresolved' );
t_eq( 'invalid_json', $transport->last_error_code(), 'invalid JSON is classified' );

$wrong = $payment;
$wrong['site_id'] = '99999999';
$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment ) ) ), t4_payway_reply( 200, $wrong ) );
t_eq( null, $gateway->query_verified( $attempt ), 'wrong site stays unresolved' );
t_eq( 'identity_mismatch', $transport->last_error_code(), 'wrong site is classified' );
$wrong = $payment;
$wrong['site_transaction_id'] = 'LCDA-' . str_repeat( 'B', 32 );
$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment ) ) ), t4_payway_reply( 200, $wrong ) );
t_eq( null, $gateway->query_verified( $attempt ), 'wrong reference stays unresolved' );
foreach ( array( 'amount' => 2001, 'currency' => 'usd' ) as $field => $value ) {
	$wrong = $payment;
	$wrong[ $field ] = $value;
	$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment ) ) ), t4_payway_reply( 200, $wrong ) );
	t_eq( null, $gateway->query_verified( $attempt ), $field . ' mismatch stays unresolved' );
}
foreach ( array( 'approved' => 'approved', 'rejected' => 'declined', 'pending' => 'unknown' ) as $status => $expected ) {
	$variant = $payment;
	$variant['status'] = $status;
	$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment ) ) ), t4_payway_reply( 200, $variant ) );
	t_eq( $expected, $gateway->query_verified( $attempt )['status'] ?? null, $status . ' maps through adapter' );
}

// Synthetic provider replies only: neither documented sandbox is contacted.
$portal_host = 'developers-ventasonline.payway.com.ar';
$portal_transport = new Commerce\Payway_Sandbox_Transport( 'merchant-1', '00020220', str_repeat( 'x', 32 ), $http, $portal_host );
$portal_gateway = new Commerce\Payway_Gateway( array( 'merchant_id' => 'merchant-1', 'site_id' => '00020220' ), $portal_transport );
$requests = array();
$replies = array( t4_payway_reply( 200, t4_payway_list( array( $payment ) ) ), t4_payway_reply( 200, $payment ) );
t_eq( 'approved', $portal_gateway->query_verified( $attempt )['status'] ?? null, 'portal host supports list/detail adapter integration' );
t_eq( 2, count( $requests ), 'portal lookup performs only list and detail' );
foreach ( $requests as $request ) {
	t_eq( $portal_host, parse_url( $request[0], PHP_URL_HOST ), 'all lookup requests stay on the selected host' );
	t_eq( 0, $request[1]['redirection'], 'portal host cannot redirect credentials' );
}
$requests = array();
$replies = array( t4_payway_reply( 302, array() ) );
t_eq( null, $portal_gateway->query_verified( $attempt ), 'redirect is not retried on legacy host' );
t_eq( 1, count( $requests ), 'no host fallback after redirect' );
t_eq( 'redirect', $portal_gateway->last_lookup_error_code(), 'redirect remains a fixed diagnostic' );
foreach ( array( '', 'ventasonline.payway.com.ar', 'https://' . $portal_host, $portal_host . ':443',
	$portal_host . '/api/v2/', $portal_host . '.example.invalid', 'user@' . $portal_host, "\n" . $portal_host, array() ) as $bad_host ) {
	foreach ( array( Commerce\Payway_Sandbox_Transport::class, Commerce\Payway_Sandbox_Create::class ) as $class ) {
		$rejected = false;
		try { new $class( 'merchant-1', '00020220', str_repeat( 'x', 32 ), $http, $bad_host ); }
		catch ( InvalidArgumentException $exception ) { $rejected = true; }
		t_ok( $rejected, 'both adapters reject production, arbitrary or malformed hosts before HTTP' );
	}
}
t_eq( 1, count( $requests ), 'invalid host configuration never invokes HTTP' );
