<?php
/** Only the exact loopback origin can reach the disposable installation. */
$root = getenv( 'LCDA_QA_ROOT' );
$manifest = json_decode( file_get_contents( $root . '/browser.json' ), true );
if ( '127.0.0.1' !== ( $_SERVER['REMOTE_ADDR'] ?? '' ) || 'http://' . ( $_SERVER['HTTP_HOST'] ?? '' ) !== $manifest['url'] ) { http_response_code( 403 ); exit; }
define( 'LCDA_PAYWAY_BROWSER_PAYMENT_ENABLED', false );
define( 'LCDA_QA_BROWSER_REQUEST', true );
$path = rawurldecode( parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
if ( '/__qa_health' === $path ) {
	require $root . '/site/wordpress/wp-load.php';
	if ( \CasaEventos\Commerce\payment_endpoint_enabled() ) { http_response_code( 503 ); exit; }
	if ( \CasaEventos\Commerce\checkout_enabled() !== ( '1' === getenv( 'LCDA_QA_BROWSER_CHECKOUT' ) ) ) { http_response_code( 503 ); exit; }
	echo getenv( 'LCDA_TEST_ID' ); exit;
}
if ( str_contains( $path, '..' ) || str_contains( $path, '\\' ) || str_contains( $path, "\0" ) ) { http_response_code( 400 ); exit; }
$file = realpath( $root . '/site/wordpress' . $path );
$site = realpath( $root . '/site/wordpress' );
if ( $file && ( $file === $site || str_starts_with( $file, $site . DIRECTORY_SEPARATOR ) )
	&& ( is_file( $file ) || is_file( $file . '/index.php' ) ) ) {
	return false;
}
require $site . '/index.php';
