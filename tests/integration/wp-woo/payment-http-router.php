<?php
/** Loopback-only router for the run-owned HTTP suite; executes real admin-post.php. */
$root = getenv( 'LCDA_QA_ROOT' );
$run_id = getenv( 'LCDA_TEST_ID' );
if ( ! $root || ! $run_id || ! hash_equals( $run_id, trim( (string) @file_get_contents( $root . '/owner.id' ) ) ) ) {
	http_response_code( 503 ); exit;
}
if ( '/health' === parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) ) {
	header( 'Content-Type: text/plain' ); echo 'ready'; exit;
}
if ( '/wp-admin/admin-post.php' !== parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ) ) {
	http_response_code( 404 ); exit;
}
$_SERVER['HTTPS'] = '1' === ( $_SERVER['HTTP_X_LCDA_QA_NO_HTTPS'] ?? '' ) ? 'off' : 'on';
// TLS terminates at the test router; requests are loopback only.
$gate_header = $_SERVER['HTTP_X_LCDA_QA_GATES'] ?? '';
$gate = '';
foreach ( array( 'both', 'checkout', 'payment' ) as $mode ) {
	if ( hash_equals( $run_id . ':' . $mode, $gate_header ) ) { $gate = $mode; break; }
}
if ( in_array( $gate, array( 'both', 'payment' ), true ) ) {
	define( 'LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED', true );
}
if ( ! defined( 'WP_ADMIN' ) ) { define( 'WP_ADMIN', true ); }
require $root . '/site/wordpress/wp-load.php';
add_filter( 'home_url', static function ( $url ) { return str_replace( 'http://qa.invalid', 'https://qa.invalid', $url ); }, PHP_INT_MAX );
if ( in_array( $gate, array( 'both', 'checkout' ), true ) ) {
	add_filter( 'casa_eventos/t3_checkout_enabled', '__return_true', PHP_INT_MAX );
	remove_filter( 'casa_eventos/ticket_sales_available', '__return_false', PHP_INT_MAX );
	add_filter( 'casa_eventos/ticket_sales_available', '__return_true', PHP_INT_MAX );
}
$fault = $_SERVER['HTTP_X_LCDA_QA_FAULT'] ?? '';
if ( 'purchase' === $fault ) {
	add_filter( 'woocommerce_order_get_total', static function () {
		throw new RuntimeException( 'synthetic purchase secret must stay private' );
	}, PHP_INT_MAX );
}
$post_log = $root . '/http-post-callbacks.log';
add_filter( 'pre_http_request', static function ( $result, $args, $url ) use ( $post_log, $fault ) {
	if ( 'https://developers.decidir.com/api/v2/payments' !== $url || 'POST' !== ( $args['method'] ?? null ) ) { return $result; }
	if ( false === file_put_contents( $post_log, "POST\n", FILE_APPEND | LOCK_EX ) ) {
		throw new RuntimeException( 'synthetic recorder failure' );
	}
	if ( 'dispatch' === $fault ) { throw new RuntimeException( 'synthetic dispatch secret must stay private' ); }
	return $result; // The existing MU guard at PHP_INT_MAX blocks the network.
}, 1, 3 );
$barrier = $_SERVER['HTTP_X_LCDA_QA_BARRIER'] ?? '';
if ( preg_match( '/^[a-z0-9-]{1,32}$/D', $barrier ) ) {
	$worker = getenv( 'LCDA_QA_HTTP_SERVER_ID' );
	file_put_contents( $root . '/http-' . $barrier . '-' . $worker . '.ready', 'ready', LOCK_EX );
	$deadline = microtime( true ) + 20;
	while ( ! is_file( $root . '/http-' . $barrier . '.go' ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
	if ( ! is_file( $root . '/http-' . $barrier . '.go' ) ) { http_response_code( 503 ); exit; }
}
require $root . '/site/wordpress/wp-admin/admin-post.php';
