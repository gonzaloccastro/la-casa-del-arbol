<?php
/** Run inside the existing tracked PHP Job Object; all descendants are contained. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$db = qa_mysql_connect(); $db->close();
$root = getenv( 'LCDA_QA_ROOT' );
if ( trim( (string) file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' ) || PHP_VERSION !== '8.2.29' ) { exit( 2 ); }
foreach ( array_keys( getenv() ) as $name ) {
	if ( str_contains( strtoupper( $name ), 'PAYWAY' ) ) { putenv( $name ); }
}
$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error );
if ( ! $socket ) { throw new RuntimeException( $error ); }
$address = stream_socket_get_name( $socket, false ); fclose( $socket );
$url = 'http://' . $address;
$config = $root . '/site/wordpress/wp-config.php';
file_put_contents( $config, str_replace( 'http://qa.invalid', $url, file_get_contents( $config ) ) );
require $root . '/site/wordpress/wp-load.php';
require __DIR__ . '/payment-fixture-shared.php';
update_option( 'woocommerce_coming_soon', 'no' );
qa_payment_check( 'la-casa-del-arbol' === get_stylesheet() && 'astra' === get_template() && '4.13.0' === wp_get_theme( 'astra' )->get( 'Version' ), 'real LCDA child and pinned Astra activated' );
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
$theme_pages = require __DIR__ . '/browser-theme.php';
$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Synthetic buyer QA', 'post_content' => '[lcda_ticket_checkout event_id="' . $fixture['event_id'] . '"]' ), true );
qa_payment_check( ! is_wp_error( $page ) && $page > 0, 'buyer shortcode page' );
$override = <<<'PHP'
<?php
// Prevent wp-admin from contacting Gravatar for synthetic accounts.
add_filter( 'pre_option_show_avatars', '__return_zero', PHP_INT_MAX );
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
$manifest = array( 'url' => $url, 'admin' => $url . '/wp-admin/', 'organizer' => $url . '/wp-admin/edit.php?post_type=casa_evento', 'buyer' => $url . '/?page_id=' . $page, 'event' => $url . '/?p=' . $fixture['event_id'], 'password' => $password, 'order_id' => $fixture['order_id'], 'reservation_id' => $fixture['reservation_id'], 'prepared_order_id' => $pending['order_id'] );
$manifest = array_merge( $manifest, $theme_pages, array( 'event' => get_permalink( $fixture['event_id'] ), 'event_id' => $fixture['event_id'], 'type_id' => $fixture['type_id'] ) );
$manifest['buyer'] = $manifest['event'];
$manifest['selector_shortcode'] = get_permalink( $page );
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
		$chrome_code = proc_close( $browser );
		if ( 0 !== $chrome_code || ! str_contains( file_get_contents( $root . '/browser-dom.html' ), 'user_login' ) ) {
			echo 'Chrome exit ' . $chrome_code . "\n" . file_get_contents( $root . '/chrome.log' );
		}
		qa_payment_check( 0 === $chrome_code && str_contains( file_get_contents( $root . '/browser-dom.html' ), 'user_login' ), 'Chrome rendered login DOM' );
		if ( '1' === getenv( 'LCDA_QA_BROWSER_CHECKOUT' ) ) {
			qa_browser_acceptance( $root, $env );
		}
	}
	// Stdout is drained by the parent; publish rendezvous information before waiting.
	file_put_contents( $root . '/browser.ready', $url );
	if ( '1' === getenv( 'LCDA_QA_BROWSER_SMOKE' ) ) { touch( $root . '/browser.stop' ); }
	$acceptance_error = null;
	while ( ! file_exists( $root . '/browser.stop' ) ) {
		if ( ! proc_get_status( $server )['running'] ) { throw new RuntimeException( 'Server exited.' ); }
		if ( file_exists( $root . '/browser.test' ) ) {
			unlink( $root . '/browser.test' );
			file_put_contents( $root . '/browser.test.result', 'RUNNING' );
			try { qa_browser_acceptance( $root, $env ); $acceptance_error = null; file_put_contents( $root . '/browser.test.result', 'PASS' ); }
			catch ( Throwable $error ) { $acceptance_error = $error; file_put_contents( $root . '/browser.test.result', 'FAIL ' . $error->getMessage() ); }
		}
		usleep( 200000 );
	}
	if ( $acceptance_error ) { throw $acceptance_error; }
} finally {
	proc_terminate( $server );
	$deadline = microtime( true ) + 10;
	while ( proc_get_status( $server )['running'] && microtime( true ) < $deadline ) { usleep( 100000 ); }
	if ( proc_get_status( $server )['running'] ) { throw new RuntimeException( 'Server termination uncertain.' ); }
	proc_close( $server );
}

/** Manual runs can request the same acceptance from a run-owned browser.test file. */
function qa_browser_acceptance( $root, $env ) {
	qa_payment_check( '1' === getenv( 'LCDA_QA_BROWSER_CHECKOUT' ), 'acceptance requires isolated checkout override' );
	$journey = proc_open( array( 'node', __DIR__ . '/browser-acceptance.cjs', $root ),
		array( 0 => array( 'file', 'NUL', 'r' ), 1 => array( 'file', $root . '/acceptance.log', 'w' ), 2 => array( 'file', $root . '/acceptance-error.log', 'w' ) ), $journey_pipes, $root, $env );
	qa_payment_check( is_resource( $journey ), 'browser acceptance started inside owned job' );
	$journey_code = proc_close( $journey );
	echo file_get_contents( $root . '/acceptance.log' ) . file_get_contents( $root . '/acceptance-error.log' );
	qa_payment_check( 0 === $journey_code, 'real browser buyer and operator journey' );
	$buyer = json_decode( file_get_contents( $root . '/buyer-result.json' ), true, 512, JSON_THROW_ON_ERROR );
	$row = \CasaEventos\Commerce\reservation_owner_row( (int) $buyer['event_id'], (int) $buyer['reservation_id'], $buyer['request_key'] );
	qa_payment_check( $row && ! is_wp_error( $row ) && hash_equals( $row->session_hash, \CasaEventos\Commerce\checkout_session_hash( $buyer['secret'] ) ), 'browser reservation owner persisted' );
	$order = wc_get_order( (int) $row->order_id );
	qa_payment_check( $order && 'pending' === $order->get_status() && ! $order->get_date_paid() && '115.00' === $order->get_total(), 'browser Woo order frozen at ARS 115.00 and unpaid' );
	$items = array_values( $order->get_items( 'line_item' ) ); $fees = array_values( $order->get_items( 'fee' ) );
	qa_payment_check( 1 === count( $items ) && 1 === $items[0]->get_quantity() && 10000 === \CasaEventos\Commerce\ars_minor( (string) $items[0]->get_total() )
		&& 1 === count( $fees ) && 1500 === \CasaEventos\Commerce\ars_minor( (string) $fees[0]->get_total() ), 'browser order authoritative ticket 100 and service fee 15' );
	qa_payment_check( ! preg_match( '/PHP (?:Warning|Fatal error|Parse error):/', file_get_contents( $root . '/browser.log' ) ), 'browser server log has no PHP warnings or fatals' );
}
