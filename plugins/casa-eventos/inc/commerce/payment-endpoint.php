<?php
/** B2.3B-2A: default-disabled, token-only browser payment entry. No card form. */
namespace CasaEventos\Commerce;
if ( ! defined( 'ABSPATH' ) ) { exit; }

const PAYMENT_ENDPOINT_ACTION = 'lcda_ticket_pay';
const PAYMENT_ENDPOINT_MAX_BODY = 2048;

/** A test filter alone cannot open a public payment route. */
function payment_endpoint_enabled() {
	return defined( 'LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED' )
		&& true === LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED && checkout_enabled();
}

/** Exactly nine scalar fields. PHP's $_POST cannot detect duplicate keys. */
function payment_endpoint_parse( $body ) {
	$fields = array( 'action', 'event_id', 'reservation_id', 'request_key', 'checkout_nonce',
		'attempt_key', 'token', 'payment_method_id', 'bin' );
	if ( ! is_string( $body ) || '' === $body || strlen( $body ) > PAYMENT_ENDPOINT_MAX_BODY ) { return null; }
	$parsed = array();
	foreach ( explode( '&', $body ) as $pair ) {
		if ( 1 !== substr_count( $pair, '=' ) ) { return null; }
		list( $raw_key, $raw_value ) = explode( '=', $pair, 2 );
		$key = urldecode( $raw_key );
		if ( ! in_array( $key, $fields, true ) || array_key_exists( $key, $parsed )
			|| preg_match( '/%(?![a-fA-F0-9]{2})/', $raw_key . $raw_value ) ) { return null; }
		$parsed[ $key ] = urldecode( $raw_value );
	}
	if ( count( $parsed ) !== count( $fields ) || PAYMENT_ENDPOINT_ACTION !== $parsed['action'] ) { return null; }
	foreach ( array( 'event_id', 'reservation_id', 'payment_method_id' ) as $field ) {
		if ( ! preg_match( '/^[1-9][0-9]{0,9}$/D', $parsed[ $field ] ) ) { return null; }
		$parsed[ $field ] = (int) $parsed[ $field ];
	}
	if ( ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $parsed['request_key'] )
		|| ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $parsed['attempt_key'] )
		|| ! preg_match( '/^[a-f0-9]{64}$/D', $parsed['checkout_nonce'] )
		|| ! preg_match( '/^[a-fA-F0-9]{8}-(?:[a-fA-F0-9]{4}-){3}[a-fA-F0-9]{12}$/D', $parsed['token'] )
		|| ! preg_match( '/^[0-9]{6}$/D', $parsed['bin'] ) ) { return null; }
	return $parsed;
}

function payment_endpoint_same_origin( $origin, $site_url, $https ) {
	if ( ! $https || ! is_string( $origin ) || ! is_string( $site_url ) ) { return false; }
	$received = parse_url( $origin );
	$expected = parse_url( $site_url );
	if ( ! is_array( $received ) || ! is_array( $expected )
		|| 'https' !== ( $received['scheme'] ?? null ) || 'https' !== ( $expected['scheme'] ?? null )
		|| ! isset( $received['host'], $expected['host'] )
		|| isset( $received['user'] ) || isset( $received['pass'] ) || isset( $received['path'] )
		|| isset( $received['query'] ) || isset( $received['fragment'] ) ) { return false; }
	return strtolower( $received['host'] ) === strtolower( $expected['host'] )
		&& ( $received['port'] ?? 443 ) === ( $expected['port'] ?? 443 );
}

function payment_endpoint_csrf_valid( array $request, $secret ) {
	return (bool) checkout_session_hash( $secret )
		&& hash_equals( checkout_csrf( 'pay:' . $request['reservation_id'],
			$request['event_id'], $request['request_key'], $secret ), $request['checkout_nonce'] );
}

/** Only the two documented UTF-8 form encodings are accepted. */
function payment_endpoint_content_type( $value ) {
	return is_string( $value ) && 1 === preg_match(
		'/^application\/x-www-form-urlencoded(?:[ \t]*;[ \t]*charset[ \t]*=[ \t]*utf-8)?[ \t]*$/iD', $value );
}

/** The order and amount are derived from persisted reservation/Woo data only. */
function payment_endpoint_purchase( array $request, $secret ) {
	if ( ! checkout_session_hash( $secret ) ) { return 'invalid'; }
	$row = reservation_owner_row( $request['event_id'], $request['reservation_id'], $request['request_key'] );
	if ( is_wp_error( $row ) || ! $row || ! hash_equals( (string) $row->session_hash, checkout_session_hash( $secret ) ) ) { return 'invalid'; }
	if ( ! $row->order_id ) { return 'closed'; }
	$order = wc_get_order( (int) $row->order_id );
	if ( ! $order || (int) $order->get_id() !== (int) $row->order_id
		|| ! checkout_order_matches( $order, $row, (string) $order->get_meta( '_lcda_ticket_buyer_hash' ) )
		|| 'ARS' !== $order->get_currency() || 2 !== (int) wc_get_price_decimals()
		|| null === ars_minor( (string) $order->get_total() )
		|| ars_minor( (string) $order->get_total() ) <= 0
		|| ars_minor( (string) $order->get_total() ) !== ars_minor( (string) $order->get_meta( '_lcda_ticket_buyer_total' ) ) ) {
		return 'invalid';
	}
	if ( 'payment_pending' === $row->status ) { return 'pending'; }
	if ( 'checkout_active' !== $row->status ) { return 'closed'; }
	$allowed = reservation_payment_send_check( $row, time() );
	return is_wp_error( $allowed ) ? 'closed' : true;
}

/** Injectable transport is for offline tests; this function never stores token data. */
function payment_endpoint_process( array $request, $secret, Payway_Sandbox_Create $transport ) {
	$owner = payment_endpoint_purchase( $request, $secret );
	if ( true !== $owner ) { return $owner; }
	$result = dispatch_payway_payment( array( 'event_id' => $request['event_id'],
		'reservation_id' => $request['reservation_id'], 'request_key' => $request['request_key'],
		'session_secret' => $secret, 'attempt_key' => $request['attempt_key'] ),
		array( 'token' => $request['token'], 'payment_method_id' => $request['payment_method_id'], 'bin' => $request['bin'] ), $transport );
	if ( is_wp_error( $result ) ) {
		$code = $result->get_error_code();
		if ( in_array( $code, array( 'casa_tickets_payment_pending', 'casa_tickets_payment_conflict' ), true ) ) { return 'pending'; }
		if ( in_array( $code, array( 'casa_tickets_expired', 'casa_tickets_closed' ), true ) ) { return 'closed'; }
		return 'uncertain';
	}
	return 'uncertain'; // A POST acknowledgement is never financial evidence.
}

function payment_endpoint_post() {
	try { payment_endpoint_post_checked(); }
	catch ( \Throwable $exception ) {
		// A failure at any point may follow a durable dispatch claim. Never invite a retry.
		payment_endpoint_reply( 'uncertain', 202 );
	}
}

function payment_endpoint_post_checked() {
	if ( ! payment_endpoint_enabled() ) { payment_endpoint_reply( 'closed', 404 ); }
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { payment_endpoint_reply( 'invalid', 405 ); }
	nocache_headers();
	if ( ! payment_endpoint_same_origin( $_SERVER['HTTP_ORIGIN'] ?? null, home_url( '/' ), is_ssl() ) ) {
		payment_endpoint_reply( 'invalid', 403 );
	}
	if ( ! payment_endpoint_content_type( $_SERVER['CONTENT_TYPE'] ?? null )
		|| ! isset( $_SERVER['CONTENT_LENGTH'] ) || ! ctype_digit( (string) $_SERVER['CONTENT_LENGTH'] )
		|| (int) $_SERVER['CONTENT_LENGTH'] > PAYMENT_ENDPOINT_MAX_BODY ) { payment_endpoint_reply( 'invalid', 400 ); }
	$body = file_get_contents( 'php://input', false, null, 0, PAYMENT_ENDPOINT_MAX_BODY + 1 );
	if ( ! is_string( $body ) || strlen( $body ) !== (int) $_SERVER['CONTENT_LENGTH'] ) { payment_endpoint_reply( 'invalid', 400 ); }
	$request = payment_endpoint_parse( $body );
	if ( null === $request ) { payment_endpoint_reply( 'invalid', 400 ); }
	$secret = checkout_cookie_secret();
	if ( ! payment_endpoint_csrf_valid( $request, $secret ) ) {
		payment_endpoint_reply( 'invalid', 403 );
	}
	if ( ! checkout_sales_enabled( $request['event_id'] ) ) { payment_endpoint_reply( 'closed', 404 ); }
	try {
		$transport = Payway_Sandbox_Create::from_environment(
			getenv( 'LCDA_PAYWAY_SANDBOX_MERCHANT_ID' ), getenv( 'LCDA_PAYWAY_SANDBOX_SITE_ID' ) );
	} catch ( \Throwable $exception ) { payment_endpoint_reply( 'closed', 503 ); }
	$status = payment_endpoint_process( $request, $secret, $transport );
	payment_endpoint_reply( $status, 'invalid' === $status ? 403 : ( 'closed' === $status ? 409 : 202 ) );
}

function payment_endpoint_reply( $status, $code ) {
	status_header( $code );
	header( 'Content-Type: application/json; charset=utf-8' );
	header( 'Cache-Control: no-store, private' );
	echo wp_json_encode( array( 'status' => $status ) );
	exit;
}

add_action( 'admin_post_nopriv_' . PAYMENT_ENDPOINT_ACTION, __NAMESPACE__ . '\\payment_endpoint_post' );
add_action( 'admin_post_' . PAYMENT_ENDPOINT_ACTION, __NAMESPACE__ . '\\payment_endpoint_post' );
