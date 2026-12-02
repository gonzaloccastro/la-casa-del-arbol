<?php
/** Real admin-post HTTP and cross-process payment race in a disposable WP/Woo site. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$root = getenv( 'LCDA_QA_ROOT' );
$run_id = getenv( 'LCDA_TEST_ID' );
if ( ! $root || ! $run_id || ! hash_equals( $run_id, trim( (string) @file_get_contents( $root . '/owner.id' ) ) ) ) { exit( 2 ); }
require $root . '/site/wordpress/wp-load.php';
require __DIR__ . '/payment-fixture-shared.php';

function http_check( $condition, $label ) {
	if ( ! $condition ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function http_port() {
	$socket = stream_socket_server( 'tcp://127.0.0.1:0', $error, $message );
	if ( ! $socket ) { throw new RuntimeException( 'no loopback port' ); }
	$address = stream_socket_get_name( $socket, false ); fclose( $socket );
	return (int) substr( $address, strrpos( $address, ':' ) + 1 );
}
function http_start_server( $id ) {
	$root = getenv( 'LCDA_QA_ROOT' );
	$php = getenv( 'LCDA_TEST_PHP' ); $ext = getenv( 'LCDA_TEST_EXTDIR' );
	$port = http_port();
	$command = array( $php, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'extension_dir=' . $ext, '-d', 'extension=mysqli', '-d', 'extension=zip',
		'-d', 'extension=curl', '-d', 'extension=mbstring', '-d', 'extension=openssl', '-d', 'extension=gd',
		'-d', 'extension=intl', '-d', 'extension=fileinfo', '-S', '127.0.0.1:' . $port,
		'-t', $root . '/site/wordpress', __DIR__ . '/payment-http-router.php' );
	$env = getenv();
	$env['LCDA_QA_HTTP_SERVER_ID'] = (string) $id;
	$env['LCDA_PAYWAY_SANDBOX_MERCHANT_ID'] = 'merchant-1';
	$env['LCDA_PAYWAY_SANDBOX_SITE_ID'] = '00020220';
	$env['LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY'] = str_repeat( 'x', 32 );
	unset( $env['PHP_CLI_SERVER_WORKERS'] );
	$log = $root . '/http-server-' . $id . '.log';
	$process = proc_open( $command, array( 0 => array( 'file', 'NUL', 'r' ),
		1 => array( 'file', $log, 'a' ), 2 => array( 'file', $log, 'a' ) ), $pipes, $root, $env );
	if ( ! is_resource( $process ) ) { throw new RuntimeException( 'loopback server start failed' ); }
	$server = array( 'process' => $process, 'port' => $port, 'log' => $log );
	$deadline = microtime( true ) + 10;
	do {
		$health = @file_get_contents( 'http://127.0.0.1:' . $port . '/health' );
		if ( 'ready' === $health ) { return $server; }
		if ( ! proc_get_status( $process )['running'] ) { break; }
		usleep( 50000 );
	} while ( microtime( true ) < $deadline );
	proc_terminate( $process ); proc_close( $process );
	throw new RuntimeException( 'loopback server not ready' );
}
function http_stop_server( $server ) {
	$process = $server['process'];
	if ( proc_get_status( $process )['running'] ) { proc_terminate( $process ); }
	$deadline = microtime( true ) + 10;
	while ( proc_get_status( $process )['running'] && microtime( true ) < $deadline ) { usleep( 50000 ); }
	$stopped = ! proc_get_status( $process )['running'];
	proc_close( $process );
	if ( ! $stopped ) { throw new RuntimeException( 'loopback server exit uncertain' ); }
}
function http_request_body( $fixture, $changes = array() ) {
	$fields = array( 'action' => 'lcda_ticket_pay', 'event_id' => $fixture['event_id'],
		'reservation_id' => $fixture['reservation_id'], 'request_key' => $fixture['request_key'],
		'checkout_nonce' => \CasaEventos\Commerce\checkout_csrf( 'pay:' . $fixture['reservation_id'],
			$fixture['event_id'], $fixture['request_key'], $fixture['secret'] ),
		'attempt_key' => wp_generate_uuid4(), 'token' => '12345678-1234-1234-1234-123456789abc',
		'payment_method_id' => '1', 'bin' => '450799' );
	return http_build_query( array_replace( $fields, $changes ), '', '&', PHP_QUERY_RFC3986 );
}
function http_handle( $server, $fixture, $body, $options = array() ) {
	$headers = array( 'Host: qa.invalid', 'Content-Type: ' . ( $options['type'] ?? 'application/x-www-form-urlencoded' ) );
	if ( ! array_key_exists( 'origin', $options ) || null !== $options['origin'] ) {
		$headers[] = 'Origin: ' . ( $options['origin'] ?? 'https://qa.invalid' );
	}
	if ( ! array_key_exists( 'cookie', $options ) || null !== $options['cookie'] ) {
		$headers[] = 'Cookie: lcda_ticket_session=' . ( $options['cookie'] ?? $fixture['secret'] );
	}
	$gate = $options['gate'] ?? 'both';
	if ( $gate ) { $headers[] = 'X-LCDA-QA-Gates: ' . getenv( 'LCDA_TEST_ID' ) . ':' . $gate; }
	if ( isset( $options['fault'] ) ) { $headers[] = 'X-LCDA-QA-Fault: ' . $options['fault']; }
	if ( isset( $options['barrier'] ) ) { $headers[] = 'X-LCDA-QA-Barrier: ' . $options['barrier']; }
	if ( ! empty( $options['no_https'] ) ) { $headers[] = 'X-LCDA-QA-No-Https: 1'; }
	$handle = curl_init( 'http://127.0.0.1:' . $server['port'] . '/wp-admin/admin-post.php?action=lcda_ticket_pay' );
	curl_setopt_array( $handle, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
		CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
		CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 25,
		CURLOPT_PROXY => '' ) );
	return $handle;
}
function http_result( $handle, $response = null ) {
	if ( null === $response ) { $response = curl_multi_getcontent( $handle ); }
	if ( false === $response || curl_errno( $handle ) ) { throw new RuntimeException( 'loopback HTTP failed: ' . curl_error( $handle ) ); }
	$size = curl_getinfo( $handle, CURLINFO_HEADER_SIZE );
	return array( 'code' => curl_getinfo( $handle, CURLINFO_HTTP_CODE ),
		'headers' => substr( $response, 0, $size ), 'body' => substr( $response, $size ) );
}
function http_send( $server, $fixture, $body, $options = array() ) {
	$handle = http_handle( $server, $fixture, $body, $options );
	$response = curl_exec( $handle );
	if ( false === $response ) { throw new RuntimeException( 'loopback HTTP failed: ' . curl_error( $handle ) ); }
	$result = http_result( $handle, $response ); curl_close( $handle ); return $result;
}
/** Exercise the real guest admin-post handler and inspect its standalone HTML. */
function http_checkout_page( $server, $fixture, $options = array() ) {
	$fields = array( 'action' => 'lcda_ticket_submit', 'event_id' => $fixture['event_id'],
		'reservation_id' => $fixture['reservation_id'], 'request_key' => $fixture['request_key'],
		'checkout_nonce' => \CasaEventos\Commerce\checkout_csrf( 'submit:' . $fixture['reservation_id'],
			$fixture['event_id'], $fixture['request_key'], $fixture['secret'] ),
		'first_name' => 'QA', 'last_name' => 'Buyer', 'email' => 'buyer@example.invalid',
		'phone' => '+54 11 5555 0101', 'newsletter' => '0' );
	$fields = array_replace( $fields, $options['fields'] ?? array() );
	$cookie = $options['cookie'] ?? $fixture['secret'];
	$headers = array( 'Host: qa.invalid', 'Content-Type: application/x-www-form-urlencoded',
		'Cookie: lcda_ticket_session=' . $cookie,
		'X-LCDA-QA-Gates: ' . getenv( 'LCDA_TEST_ID' ) . ':checkout' );
	$handle = curl_init( 'http://127.0.0.1:' . $server['port'] . '/wp-admin/admin-post.php?action=lcda_ticket_submit' );
	curl_setopt_array( $handle, array( CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 ),
		CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
		CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 25,
		CURLOPT_PROXY => '' ) );
	$response = curl_exec( $handle );
	if ( false === $response ) { throw new RuntimeException( 'checkout page HTTP failed: ' . curl_error( $handle ) ); }
	$result = http_result( $handle, $response ); curl_close( $handle ); return $result;
}
function http_expect( $response, $code, $status, $label ) {
	$data = json_decode( $response['body'], true );
	$public = $response['headers'] . $response['body'];
	$correct = $code === $response['code'] && array( 'status' => $status ) === $data
		&& stripos( $response['headers'], 'Content-Type: application/json' ) !== false
		&& stripos( $response['headers'], 'no-store' ) !== false
		&& stripos( $response['headers'], 'Location:' ) === false
		&& ! str_contains( $public, '12345678-1234' )
		&& ! str_contains( $public, 'LCDA-' )
		&& ! str_contains( $public, str_repeat( 'x', 32 ) )
		&& ! str_contains( $public, 'synthetic ' );
	if ( ! $correct ) {
		throw new RuntimeException( $label . ': HTTP ' . $response['code'] . ', status '
			. ( is_array( $data ) ? ( $data['status'] ?? 'missing' ) : 'non-JSON' )
			. ', json-header=' . (int) ( stripos( $response['headers'], 'Content-Type: application/json' ) !== false )
			. ', no-store=' . (int) ( stripos( $response['headers'], 'no-store' ) !== false ) );
	}
	http_check( true, $label );
}
function http_post_count() {
	$file = getenv( 'LCDA_QA_ROOT' ) . '/http-post-callbacks.log';
	return is_file( $file ) ? count( file( $file, FILE_IGNORE_NEW_LINES ) ) : 0;
}

$servers = array(); $failed = false;
try {
	$storage = getenv( 'LCDA_QA_ORDER_STORAGE' );
	http_check( in_array( $storage, array( 'Legacy', 'Hpos' ), true ), 'explicit Woo order mode' );
	$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	http_check( $hpos === ( 'Hpos' === $storage ), 'requested Woo order mode active' );
	$fixture = qa_payment_fixture( false );
	if ( '1' === getenv( 'LCDA_QA_PAYMENT_HTTP_FAIL' ) ) { throw new RuntimeException( 'controlled HTTP suite failure' ); }
	for ( $i = 0; $i < 4; $i++ ) { $servers[] = http_start_server( $i ); }
	$server = $servers[0]; $body = http_request_body( $fixture );
	$page = http_checkout_page( $server, $fixture );
	http_check( 200 === $page['code'] && str_contains( $page['body'], '<h1>Pedido pendiente</h1>' )
		&& str_contains( $page['body'], 'ARS 200.00' ) && str_contains( $page['body'], 'ARS 30.00' )
		&& str_contains( $page['body'], 'ARS 230.00' ) && str_contains( $page['body'], (string) $fixture['order_id'] ),
		'real guest pending page shows frozen Woo total and order reference' );
	http_check( ! preg_match( '/<script\b|data-decidir|name="(?:card_number|security_code|token)"|decidir\.js|lcda_ticket_pay/i', $page['body'] )
		&& ! str_contains( $page['body'], $fixture['secret'] )
		&& 0 === http_post_count(), 'pending page exposes no card capture, token, secret or payment POST' );
	// Buyer-status navigation requires its owner-bound request key, never the cookie secret.
	$document = new DOMDocument();
	@$document->loadHTML( $page['body'] );
	$forms = $document->getElementsByTagName( 'form' );
	$fields = array();
	foreach ( $document->getElementsByTagName( 'input' ) as $input ) {
		http_check( 'hidden' === $input->getAttribute( 'type' ), 'pending navigation has only hidden identity inputs' );
		$fields[ $input->getAttribute( 'name' ) ] = $input->getAttribute( 'value' );
	}
	http_check( 1 === $forms->length && 'post' === strtolower( $forms->item( 0 )->getAttribute( 'method' ) )
		&& set_url_scheme( admin_url( 'admin-post.php' ), 'https' ) === $forms->item( 0 )->getAttribute( 'action' )
		&& 1 === $document->getElementsByTagName( 'button' )->length
		&& $fields === array( 'action' => \CasaEventos\Commerce\BUYER_STATUS_ACTION, 'event_id' => (string) $fixture['event_id'],
			'reservation_id' => (string) $fixture['reservation_id'], 'request_key' => $fixture['request_key'] ),
		'pending page has exactly the buyer-status form, no payment controls' );
	$foreign_page = http_checkout_page( $server, $fixture, array( 'cookie' => str_repeat( 'b', 64 ) ) );
	http_check( 403 === $foreign_page['code'] && ! str_contains( $foreign_page['body'], 'ARS 230.00' ),
		'foreign guest cookie cannot see order summary' );
	$bad_nonce_page = http_checkout_page( $server, $fixture,
		array( 'fields' => array( 'checkout_nonce' => str_repeat( '0', 64 ) ) ) );
	http_check( 403 === $bad_nonce_page['code'] && ! str_contains( $bad_nonce_page['body'], 'ARS 230.00' ),
		'bad checkout CSRF cannot see order summary' );
	http_check( 1 === count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) )
		&& 0 === http_post_count(), 'checkout replay created no second order or payment POST' );
	http_expect( http_send( $server, $fixture, $body, array( 'gate' => '' ) ), 404, 'closed', 'both gates closed by default' );
	http_expect( http_send( $server, $fixture, $body, array( 'gate' => 'checkout' ) ), 404, 'closed', 'payment gate independently closed' );
	http_expect( http_send( $server, $fixture, $body, array( 'gate' => 'payment' ) ), 404, 'closed', 'checkout gate independently closed' );
	http_expect( http_send( $server, $fixture, $body, array( 'no_https' => true ) ), 403, 'invalid', 'HTTPS required' );
	http_expect( http_send( $server, $fixture, $body, array( 'origin' => null ) ), 403, 'invalid', 'missing Origin rejected' );
	http_expect( http_send( $server, $fixture, $body, array( 'origin' => 'https://other.invalid' ) ), 403, 'invalid', 'foreign Origin rejected' );
	http_expect( http_send( $server, $fixture, $body, array( 'cookie' => null ) ), 403, 'invalid', 'missing guest cookie rejected' );
	http_expect( http_send( $server, $fixture, $body, array( 'cookie' => str_repeat( 'b', 64 ) ) ), 403, 'invalid', 'foreign guest cookie rejected' );
	http_expect( http_send( $server, $fixture, http_request_body( $fixture, array( 'checkout_nonce' => str_repeat( '0', 64 ) ) ) ), 403, 'invalid', 'invalid CSRF rejected' );
	http_expect( http_send( $server, $fixture, http_request_body( $fixture, array( 'reservation_id' => $fixture['reservation_id'] + 1 ) ) ), 403, 'invalid', 'foreign reservation rejected' );
	$order = wc_get_order( $fixture['order_id'] );
	$order->update_meta_data( '_lcda_ticket_reservation_id', $fixture['reservation_id'] + 1 ); $order->save();
	http_expect( http_send( $server, $fixture, $body ), 403, 'invalid', 'foreign Woo order metadata rejected' );
	$order->update_meta_data( '_lcda_ticket_reservation_id', $fixture['reservation_id'] ); $order->save();
	$order->set_total( '231.00' ); $order->save();
	http_expect( http_send( $server, $fixture, $body ), 403, 'invalid', 'tampered Woo total rejected' );
	$altered_page = http_checkout_page( $server, $fixture );
	http_check( 400 === $altered_page['code'] && ! str_contains( $altered_page['body'], '<h1>Pedido pendiente</h1>' )
		&& ! str_contains( $altered_page['body'], 'ARS 230.00' ), 'tampered Woo total cannot render pending page' );
	$order->set_total( '230.00' ); $order->save();
	http_expect( http_send( $server, $fixture, $body . '&extra=' . str_repeat( 'x', 2048 ) ), 400, 'invalid', 'oversized body rejected' );
	foreach ( array( $body . '&token=12345678-1234-1234-1234-123456789abc',
		$body . '&%74oken=12345678-1234-1234-1234-123456789abc',
		str_replace( 'token=', 'token%5B%5D=', $body ), $body . '&amount=1' ) as $bad ) {
		http_expect( http_send( $server, $fixture, $bad ), 400, 'invalid', 'duplicate, array or extra field rejected' );
	}
	foreach ( array( array( 'token' => 'wrong' ), array( 'bin' => '12345' ),
		array( 'payment_method_id' => '0' ), array( 'attempt_key' => 'wrong' ) ) as $bad ) {
		http_expect( http_send( $server, $fixture, http_request_body( $fixture, $bad ) ), 400, 'invalid', 'malformed payment field rejected' );
	}
	http_expect( http_send( $server, $fixture, $body, array( 'type' => 'application/json' ) ), 400, 'invalid', 'unsupported media type rejected' );
	http_expect( http_send( $server, $fixture, $body, array( 'type' => 'application/x-www-form-urlencoded; charset=ISO-8859-1' ) ), 400, 'invalid', 'unsupported charset rejected' );
	foreach ( array( 'application/x-www-form-urlencoded', 'application/x-www-form-urlencoded; charset=UTF-8' ) as $type ) {
		http_expect( http_send( $server, $fixture, http_request_body( $fixture, array( 'checkout_nonce' => str_repeat( '0', 64 ) ) ),
			array( 'type' => $type ) ), 403, 'invalid', 'supported Content-Type reaches CSRF validation' );
	}
	http_expect( http_send( $server, $fixture, $body, array( 'fault' => 'purchase' ) ), 202, 'uncertain', 'purchase exception returns safe uncertainty' );
	http_check( 0 === http_post_count(), 'all rejected and predispatch exception requests made no POST' );
	http_expect( http_send( $server, $fixture, $body, array( 'fault' => 'dispatch' ) ), 202, 'uncertain', 'dispatch exception returns safe uncertainty' );
	http_check( 1 === http_post_count(), 'dispatch exception caused only one local POST callback' );
	http_expect( http_send( $server, $fixture, http_request_body( $fixture ) ), 202, 'pending', 'uncertain dispatch blocks new attempt' );
	http_check( 1 === http_post_count(), 'uncertain dispatch was not retransmitted' );
	$fixture = qa_payment_fixture( false );
	$barrier = 'distinct-keys'; $multi = curl_multi_init(); $handles = array();
	for ( $i = 0; $i < 4; $i++ ) {
		$handles[] = http_handle( $servers[ $i ], $fixture, http_request_body( $fixture ), array( 'barrier' => $barrier ) );
		curl_multi_add_handle( $multi, $handles[ $i ] );
	}
	$running = 0; curl_multi_exec( $multi, $running );
	$deadline = microtime( true ) + 20;
	while ( microtime( true ) < $deadline ) {
		$ready = 0;
		for ( $i = 0; $i < 4; $i++ ) { if ( is_file( $root . '/http-' . $barrier . '-' . $i . '.ready' ) ) { $ready++; } }
		if ( 4 === $ready ) { break; }
		curl_multi_exec( $multi, $running ); usleep( 10000 );
	}
	http_check( 4 === $ready, 'four independent WordPress HTTP workers reached barrier' );
	file_put_contents( $root . '/http-' . $barrier . '.go', 'go', LOCK_EX );
	$deadline = microtime( true ) + 30;
	do { curl_multi_exec( $multi, $running ); if ( $running ) { curl_multi_select( $multi, 0.2 ); } }
	while ( $running && microtime( true ) < $deadline );
	http_check( 0 === $running, 'concurrent HTTP requests completed' );
	foreach ( $handles as $handle ) {
		$response = http_result( $handle );
		$status = json_decode( $response['body'], true )['status'] ?? null;
		http_check( in_array( $status, array( 'pending', 'uncertain' ), true ), 'competing endpoint status is bounded' );
		http_expect( $response, 202, $status, 'competing endpoint returns safe pending or uncertain response' );
		curl_multi_remove_handle( $multi, $handle ); curl_close( $handle );
	}
	curl_multi_close( $multi );
	http_check( 2 === http_post_count(), 'distinct attempt keys caused exactly one additional local POST callback' );
	http_expect( http_send( $server, $fixture, http_request_body( $fixture ) ), 202, 'pending', 'later attempt remains blocked' );
	http_check( 2 === http_post_count(), 'later attempt made no second POST' );
	global $wpdb;
	$row = \CasaEventos\Commerce\reservation_by_id( $fixture['event_id'], $fixture['reservation_id'] );
	$order = wc_get_order( $fixture['order_id'] );
	$type = wc_get_product( $fixture['type_id'] );
	$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\payment_attempts_table()
		. ' WHERE reservation_id = %d', $fixture['reservation_id'] ) );
	$tickets = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\tickets_table()
		. ' WHERE order_id = %d', $fixture['order_id'] ) );
	$held = \CasaEventos\Commerce\reservation_held( array( $row ), time() + 3600 );
	http_check( 1 === $count && 'payment_pending' === $row->status && ! is_wp_error( $held )
		&& 2 === $held['global'] && $fixture['stock_before'] === (int) $type->get_stock_quantity( 'edit' ),
		'one durable attempt retains reservation capacity and stock' );
	http_check( 'pending' === $order->get_status() && ! $order->get_date_paid() && 0 === $tickets,
		'HTTP POST leaves Woo unpaid and issues no tickets' );
	echo "Real payment HTTP handler suite passed ($storage).\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL payment HTTP suite: ' . $error->getMessage() . "\n" );
	$failed = true;
} finally {
	foreach ( array_reverse( $servers ) as $server ) {
		try { http_stop_server( $server ); }
		catch ( Throwable $error ) { fwrite( STDERR, 'FAIL HTTP cleanup: ' . $error->getMessage() . "\n" ); $failed = true; }
	}
}
exit( $failed ? 1 : 0 );
