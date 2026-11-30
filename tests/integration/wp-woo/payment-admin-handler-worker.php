<?php
/** Invoke the registered admin-post handler in a disposable WordPress request process. */
if ( PHP_SAPI !== 'cli' || count( $argv ) !== 4 || ! in_array( $argv[1], array( 'valid', 'csrf' ), true ) ) { exit( 2 ); }
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$root = getenv( 'LCDA_QA_ROOT' );
$prefix = $argv[3];
if ( ! $root || trim( (string) @file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' )
	|| dirname( $prefix ) !== $root || ! ctype_digit( $argv[2] ) ) { exit( 3 ); }
define( 'WP_ADMIN', true );
require $root . '/site/wordpress/wp-load.php';
wp_set_current_user( get_user_by( 'login', 'qa-admin' )->ID );
putenv( 'LCDA_PAYWAY_SANDBOX_MERCHANT_ID=merchant_qa' );
putenv( 'LCDA_PAYWAY_SANDBOX_SITE_ID=00020220' );
putenv( 'LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY=synthetic_test_key_1234567890' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $prefix ) {
	if ( ! str_starts_with( $url, 'https://developers.decidir.com/api/v2/payments' ) ) { return $pre; }
	if ( 'GET' !== ( $args['method'] ?? 'GET' ) ) { exit( 4 ); }
	file_put_contents( $prefix . '.get', "GET\n", FILE_APPEND | LOCK_EX );
	return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array(),
		'body' => wp_json_encode( array( 'results' => array(), 'limit' => 50, 'offset' => 0, 'has_more' => false ) ), 'cookies' => array() );
}, PHP_INT_MAX, 3 );
add_filter( 'wp_redirect', static function ( $location ) use ( $prefix ) {
	file_put_contents( $prefix . '.redirect', $location, LOCK_EX );
	return $location;
} );
$id = (int) $argv[2];
$_POST = array( 'action' => 'lcda_verify_payment', 'attempt_id' => (string) $id,
	'_wpnonce' => 'valid' === $argv[1] ? wp_create_nonce( 'lcda_verify_payment_' . $id ) : 'invalid' );
$_SERVER['REQUEST_METHOD'] = 'POST';
do_action( 'admin_post_lcda_verify_payment' );
exit( 5 ); // The production handler must redirect and exit.
