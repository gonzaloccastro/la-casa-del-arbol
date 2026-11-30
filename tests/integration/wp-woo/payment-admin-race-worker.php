<?php
/** Independent, run-owned WordPress process paused inside the manual provider GET. */
if ( PHP_SAPI !== 'cli' || count( $argv ) !== 3 ) { exit( 2 ); }
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$root = getenv( 'LCDA_QA_ROOT' );
$prefix = $argv[2];
if ( ! $root || trim( (string) @file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' )
	|| dirname( $prefix ) !== $root || ! ctype_digit( $argv[1] ) ) { exit( 3 ); }
define( 'WP_ADMIN', true );
require $root . '/site/wordpress/wp-load.php';
wp_set_current_user( get_user_by( 'login', 'qa-admin' )->ID );
putenv( 'LCDA_PAYWAY_SANDBOX_MERCHANT_ID=merchant_qa' );
putenv( 'LCDA_PAYWAY_SANDBOX_SITE_ID=00020220' );
putenv( 'LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY=synthetic_test_key_1234567890' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $prefix ) {
	if ( ! str_starts_with( $url, 'https://developers.decidir.com/api/v2/payments' ) ) { return $pre; }
	if ( 'GET' !== ( $args['method'] ?? 'GET' ) ) { throw new RuntimeException( 'unexpected payment POST' ); }
	if ( ! is_file( $prefix . '.entered' ) ) {
		file_put_contents( $prefix . '.entered', 'GET', LOCK_EX );
		$until = microtime( true ) + 15;
		while ( ! is_file( $prefix . '.release' ) && microtime( true ) < $until ) { usleep( 10000 ); }
		if ( ! is_file( $prefix . '.release' ) ) { throw new RuntimeException( 'release barrier timeout' ); }
	}
	return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array(),
		'body' => wp_json_encode( array( 'results' => array(), 'limit' => 50, 'offset' => 0, 'has_more' => false ) ), 'cookies' => array() );
}, PHP_INT_MAX, 3 );
$id = (int) $argv[1];
$result = \CasaEventos\Admin\payment_operations_manual_action( array( 'attempt_id' => (string) $id,
	'_wpnonce' => wp_create_nonce( 'lcda_verify_payment_' . $id ) ), 'POST' );
file_put_contents( $prefix . '.result', $result, LOCK_EX );
