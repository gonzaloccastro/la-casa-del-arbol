<?php
/** Run inside the existing tracked PHP Job Object; all descendants are contained. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$db = qa_mysql_connect(); $db->close();
$root = getenv( 'LCDA_QA_ROOT' );
if ( trim( (string) file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' ) || PHP_VERSION !== '8.2.29' ) { exit( 2 ); }
foreach ( array_keys( getenv() ) as $name ) {
	if ( str_contains( strtoupper( $name ), 'PAYWAY' ) ) { putenv( $name ); }
}
require $root . '/site/wordpress/wp-load.php';
require __DIR__ . '/payment-fixture-shared.php';
qa_payment_check( wp_get_theme( 'twentytwentyfive' )->exists(), 'bundled QA theme exists' );
switch_theme( 'twentytwentyfive' );
update_option( 'woocommerce_coming_soon', 'no' );
qa_payment_check( 'twentytwentyfive' === get_stylesheet(), 'bundled QA theme activated' );
$fixture = qa_payment_fixture( false );
$pending = qa_payment_fixture( true ); // Prepared only: no dispatch or transport.
global $wpdb;
qa_payment_check( 1 === $wpdb->insert( \CasaEventos\Commerce\payment_recovery_table(), array(
	'attempt_id' => $pending['attempt']['id'], 'status' => 'manual_intervention', 'attempts' => 6,
	'due_at' => 0, 'lease_until' => 0, 'last_code' => 'synthetic_qa', 'updated_gmt' => gmdate( 'Y-m-d H:i:s' ),
) ), 'synthetic recovery display fixture (no provider evidence)' );
$password = bin2hex( random_bytes( 16 ) );
wp_set_password( $password, get_user_by( 'login', 'qa-admin' )->ID );
$organizer = wp_insert_user( array( 'user_login' => 'qa-programador', 'user_pass' => $password, 'role' => 'casa_programador' ) );
qa_payment_check( ! is_wp_error( $organizer ) && in_array( 'casa_programador', get_userdata( $organizer )->roles, true ), 'Programador role' );
$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error );
if ( ! $socket ) { throw new RuntimeException( $error ); }
$address = stream_socket_get_name( $socket, false ); fclose( $socket );
$url = 'http://' . $address;
$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Synthetic buyer QA', 'post_content' => '[lcda_ticket_checkout event_id="' . $fixture['event_id'] . '"]' ), true );
qa_payment_check( ! is_wp_error( $page ) && $page > 0, 'buyer shortcode page' );
$override = <<<'PHP'
<?php
if ( PHP_SAPI === 'cli-server' && defined( 'LCDA_QA_BROWSER_REQUEST' ) && LCDA_QA_BROWSER_REQUEST
    && '1' === getenv( 'LCDA_QA_BROWSER_CHECKOUT' ) ) {
    add_filter( 'casa_eventos/t3_checkout_enabled', '__return_true', PHP_INT_MAX );
    add_action( 'plugins_loaded', static function () {
        remove_filter( 'casa_eventos/ticket_sales_available', '__return_false', PHP_INT_MAX );
        add_filter( 'casa_eventos/ticket_sales_available', '__return_true', PHP_INT_MAX );
    }, PHP_INT_MAX );
}
PHP;
file_put_contents( $root . '/site/wordpress/wp-content/mu-plugins/qa-browser.php', $override );
$config = $root . '/site/wordpress/wp-config.php';
file_put_contents( $config, str_replace( 'http://qa.invalid', $url, file_get_contents( $config ) ) );
$manifest = array( 'url' => $url, 'admin' => $url . '/wp-admin/', 'organizer' => $url . '/wp-admin/edit.php?post_type=casa_evento', 'buyer' => $url . '/?page_id=' . $page, 'event' => $url . '/?p=' . $fixture['event_id'], 'password' => $password, 'order_id' => $fixture['order_id'], 'reservation_id' => $fixture['reservation_id'], 'prepared_order_id' => $pending['order_id'] );
file_put_contents( $root . '/browser.json', json_encode( $manifest, JSON_PRETTY_PRINT ) );
$command = array( PHP_BINARY, '-d', 'extension_dir=' . getenv( 'LCDA_TEST_EXTDIR' ) );
foreach ( array( 'mysqli', 'zip', 'curl', 'mbstring', 'openssl', 'gd', 'intl', 'fileinfo' ) as $extension ) { array_push( $command, '-d', 'extension=' . $extension ); }
array_push( $command, '-S', $address, '-t', $root . '/site/wordpress', __DIR__ . '/browser-router.php' );
$env = getenv(); unset( $env['PHP_CLI_SERVER_WORKERS'] );
$server = proc_open( $command, array( 0 => array( 'file', 'NUL', 'r' ), 1 => array( 'file', $root . '/browser.log', 'a' ), 2 => array( 'file', $root . '/browser.log', 'a' ) ), $pipes, $root, $env );
if ( ! is_resource( $server ) ) { throw new RuntimeException( 'Server failed.' ); }
try {
	$ready = false;
	for ( $i = 0; $i < 100; $i++ ) {
		if ( @file_get_contents( $url . '/__qa_health' ) === getenv( 'LCDA_TEST_ID' ) ) { $ready = true; break; }
		if ( ! proc_get_status( $server )['running'] ) { break; }
		usleep( 100000 );
	}
	qa_payment_check( $ready, 'owned HTTP bootstrap and closed payment gate' );
	qa_payment_check( str_contains( (string) file_get_contents( $url . '/wp-login.php' ), 'user_login' ), 'browser login HTTP page' );
	qa_payment_check( str_contains( (string) file_get_contents( $url . '/wp-admin/' ), 'user_login' ), 'admin directory redirects to login' );
	$probe = curl_init( $url . '/__qa_health' );
	curl_setopt_array( $probe, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array( 'Host: example.invalid' ), CURLOPT_TIMEOUT => 10 ) );
	curl_exec( $probe );
	qa_payment_check( 403 === curl_getinfo( $probe, CURLINFO_RESPONSE_CODE ), 'foreign Host rejected' ); curl_close( $probe );
	$buyer_html = (string) file_get_contents( $manifest['buyer'] );
	qa_payment_check( str_contains( $buyer_html, 'lcda_ticket_start' ) === ( '1' === getenv( 'LCDA_QA_BROWSER_CHECKOUT' ) ), 'buyer checkout override matches request gate' );
	if ( '1' === getenv( 'LCDA_QA_BROWSER_SMOKE' ) ) {
		$chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
		qa_payment_check( is_file( $chrome ), 'Chrome available for smoke' );
		$browser = proc_open( array( $chrome, '--headless', '--disable-gpu', '--no-first-run', '--disable-background-networking', '--user-data-dir=' . $root . '/chrome-profile', '--dump-dom', $url . '/wp-login.php' ),
			array( 0 => array( 'file', 'NUL', 'r' ), 1 => array( 'file', $root . '/browser-dom.html', 'w' ), 2 => array( 'file', $root . '/chrome.log', 'w' ) ), $browser_pipes, $root, $env );
		qa_payment_check( is_resource( $browser ), 'Chrome started in disposable profile' );
		qa_payment_check( 0 === proc_close( $browser ) && str_contains( file_get_contents( $root . '/browser-dom.html' ), 'user_login' ), 'Chrome rendered login DOM' );
	}
	// Stdout is drained by the parent; publish rendezvous information before waiting.
	file_put_contents( $root . '/browser.ready', $url );
	if ( '1' === getenv( 'LCDA_QA_BROWSER_SMOKE' ) ) { touch( $root . '/browser.stop' ); }
	while ( ! file_exists( $root . '/browser.stop' ) ) {
		if ( ! proc_get_status( $server )['running'] ) { throw new RuntimeException( 'Server exited.' ); }
		usleep( 200000 );
	}
} finally {
	proc_terminate( $server );
	$deadline = microtime( true ) + 10;
	while ( proc_get_status( $server )['running'] && microtime( true ) < $deadline ) { usleep( 100000 ); }
	if ( proc_get_status( $server )['running'] ) { throw new RuntimeException( 'Server termination uncertain.' ); }
	proc_close( $server );
}
