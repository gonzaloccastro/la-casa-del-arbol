<?php
/** Real wp-admin payment operations in an execution-owned, offline WordPress site. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
define( 'WP_ADMIN', true );
require getenv( 'LCDA_QA_ROOT' ) . '/site/wordpress/wp-load.php';
require __DIR__ . '/payment-fixture-shared.php';

use CasaEventos\Admin as Admin;
use CasaEventos\Commerce as C;

function admin_qa_job( $id ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . C\payment_recovery_table() . ' WHERE attempt_id = %d', $id ) );
}
function admin_qa_tickets( $order_id ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . C\tickets_table() . ' WHERE order_id = %d', $order_id ) );
}
function admin_qa_ready( $fixture ) {
	$claim = qa_payment_result( C\claim_payment_attempt_dispatch( $fixture['event_id'], $fixture['reservation_id'], $fixture['attempt_key'] ), 'persisted dispatch claimed' );
	qa_payment_check( 'unknown' === $claim['status'], 'attempt uncertain before manual lookup' );
	qa_payment_result( C\mark_payment_attempt_reconciliation_required( $fixture['event_id'], $fixture['attempt_key'] ), 'attempt awaits reconciliation' );
}
function admin_qa_action( $id ) {
	return Admin\payment_operations_manual_action( array( 'attempt_id' => (string) $id,
		'_wpnonce' => wp_create_nonce( 'lcda_verify_payment_' . $id ) ), 'POST' );
}
function admin_qa_handler_request( $mode, $id, $flags ) {
	$root = getenv( 'LCDA_QA_ROOT' );
	$prefix = $root . '/payment-admin-handler-' . $mode;
	$command = array_merge( array( getenv( 'LCDA_TEST_PHP' ) ), $flags,
		array( __DIR__ . '/payment-admin-handler-worker.php', $mode, (string) $id, $prefix ) );
	$process = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $root, getenv() );
	qa_payment_check( is_resource( $process ), 'registered admin-post request process started' );
	fclose( $pipes[0] );
	$until = microtime( true ) + 20;
	do { $status = proc_get_status( $process ); if ( ! $status['running'] ) { break; } usleep( 10000 ); }
	while ( microtime( true ) < $until );
	if ( $status['running'] ) { proc_terminate( $process ); throw new RuntimeException( 'admin-post request timed out' ); }
	$stdout = stream_get_contents( $pipes[1] ); $stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] ); fclose( $pipes[2] ); proc_close( $process );
	qa_payment_check( 0 === $status['exitcode'] && '' === trim( $stdout ) && '' === trim( $stderr ) && is_file( $prefix . '.redirect' ),
		'production handler redirected without output' );
	return array( file_get_contents( $prefix . '.redirect' ), is_file( $prefix . '.get' ) ? file_get_contents( $prefix . '.get' ) : '' );
}

try {
	$storage = getenv( 'LCDA_QA_ORDER_STORAGE' );
	qa_payment_check( in_array( $storage, array( 'Legacy', 'Hpos' ), true )
		&& C\available() && defined( 'WC_VERSION' ) && '11.2.0' === WC_VERSION
		&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() === ( 'Hpos' === $storage ),
		$storage . ' real Woo order datastore asserted' );
	qa_payment_check( is_admin() && function_exists( 'CasaEventos\\Admin\\payment_operations_render' )
		&& has_action( 'admin_menu', 'CasaEventos\\Admin\\payment_operations_menu' )
		&& has_action( 'admin_post_lcda_verify_payment', 'CasaEventos\\Admin\\payment_operations_handle_post' ),
		'production admin screen and handler registered' );
	$admin = get_user_by( 'login', 'qa-admin' );
	wp_set_current_user( $admin->ID );
	qa_payment_check( current_user_can( 'manage_options' ), 'administrator has operations capability' );
	global $submenu, $wpdb;
	do_action( 'admin_menu' );
	$menu = $submenu['edit.php?post_type=casa_evento'] ?? array();
	qa_payment_check( (bool) array_filter( $menu, static function ( $item ) {
		return 'casa-eventos-payments' === ( $item[2] ?? '' ) && 'manage_options' === ( $item[1] ?? '' );
	} ), 'WordPress registered administrator-only submenu' );
	$staff_id = wp_insert_user( array( 'user_login' => 'qa-payment-staff', 'user_pass' => bin2hex( random_bytes( 16 ) ),
		'user_email' => 'payment-staff@example.invalid', 'role' => 'subscriber' ) );
	qa_payment_check( ! is_wp_error( $staff_id ), 'unauthorized user created in disposable site' );
	wp_set_current_user( $staff_id );
	qa_payment_check( 'forbidden' === admin_qa_action( 1 ), 'unauthorized manual action denied' );
	$deny_handler = static function () { return static function ( $message ) { throw new RuntimeException( (string) $message ); }; };
	add_filter( 'wp_die_handler', $deny_handler );
	ob_start();
	try { Admin\payment_operations_render(); } catch ( RuntimeException $exception ) { /* Expected 403 boundary. */ }
	$unauthorized_output = ob_get_clean();
	remove_filter( 'wp_die_handler', $deny_handler );
	qa_payment_check( ! str_contains( $unauthorized_output, 'Operaciones de pago</h1>' ), 'unauthorized screen is not rendered' );
	wp_set_current_user( $admin->ID );
	qa_payment_check( 'nonce' === Admin\payment_operations_manual_action( array( 'attempt_id' => '1', '_wpnonce' => 'invalid' ), 'POST' )
		&& 'method' === Admin\payment_operations_manual_action( array(), 'GET' ), 'CSRF and method gates reject before lookup' );

	// All outbound HTTP remains blocked by the MU plugin. This later filter only returns synthetic GET results.
	putenv( 'LCDA_PAYWAY_SANDBOX_MERCHANT_ID=merchant_qa' );
	putenv( 'LCDA_PAYWAY_SANDBOX_SITE_ID=00020220' );
	putenv( 'LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY=synthetic_test_key_1234567890' );
	$GLOBALS['admin_qa_http'] = array( 'mode' => 'unknown', 'calls' => array(), 'id' => 900001, 'amount' => 23000 );
	add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
		if ( ! str_starts_with( $url, 'https://developers.decidir.com/api/v2/payments' ) ) { return $pre; }
		$state =& $GLOBALS['admin_qa_http'];
		$state['calls'][] = array( $url, $args['method'] ?? 'GET' );
		if ( 'timeout' === $state['mode'] ) { return new WP_Error( 'http_request_failed', 'Operation timed out' ); }
		if ( 'missing' === $state['mode'] ) { $payload = array( 'results' => array(), 'limit' => 50, 'offset' => 0, 'has_more' => false ); }
		elseif ( str_contains( $url, 'payments?' ) ) {
			parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
			$state['reference'] = $query['siteOperationId'] ?? '';
			$payload = array( 'results' => array( array( 'id' => $state['id'], 'site_transaction_id' => $state['reference'] ) ),
				'limit' => 50, 'offset' => 0, 'has_more' => false );
		} else {
			$payload = array( 'id' => $state['id'], 'site_transaction_id' => $state['reference'],
				'site_id' => '00020220', 'amount' => $state['amount'], 'currency' => 'ARS',
				'payment_type' => 'single', 'sub_payments' => array(),
				'status' => array( 'approved' => 'approved', 'rejected' => 'rejected', 'unknown' => 'pending' )[ $state['mode'] ] ?? 'pending',
				'status_details' => array( 'error' => null ) );
		}
		return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array(), 'body' => wp_json_encode( $payload ), 'cookies' => array() );
	}, PHP_INT_MAX, 3 );

	$f = qa_payment_fixture(); admin_qa_ready( $f );
	$id = (int) $f['attempt']['id'];
	$detail = Admin\payment_operations_detail( $id );
	qa_payment_check( $detail && (int) $detail->order_id === $f['order_id'] && (int) $detail->reservation_id === $f['reservation_id']
		&& $detail->merchant_reference === $f['reference'] && '230,00 ARS' === Admin\payment_operations_amount( $detail ),
		'admin detail reads persisted attempt, amount and relationships' );
	list( $reservation, $ticket_count, $order ) = Admin\payment_operations_relation( $detail );
	qa_payment_check( $reservation && (int) $reservation->order_id === $order->get_id() && 0 === $ticket_count
		&& 'payment_pending' === $reservation->status && 'Cupo retenido por pago pendiente' === Admin\payment_operations_capacity( $reservation, true )
		&& 'pending' === $order->get_status(), 'detail uses real reservation, ticket ledger and Woo CRUD' );
	qa_payment_check( 'nonce' === Admin\payment_operations_manual_action( array( 'attempt_id' => (string) $id, '_wpnonce' => 'bad' ), 'POST' )
		&& ! $GLOBALS['admin_qa_http']['calls'], 'CSRF failure makes no provider request' );
	qa_payment_check( 'pending' === admin_qa_action( $id ), 'unknown provider result stays pending' );
	$job = admin_qa_job( $id );
	qa_payment_check( $job && 'pending' === $job->status && $job->due_at > time() && 0 === admin_qa_tickets( $f['order_id'] )
		&& 'payment_pending' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status
		&& 'pending' === wc_get_order( $f['order_id'] )->get_status(), 'unknown retains capacity and unpaid order' );
	qa_payment_check( 'busy' === admin_qa_action( $id ), 'repeated manual verification respects next retry' );
	qa_payment_check( 'idle' === C\run_payment_recovery( null, time() ) && 2 === count( $GLOBALS['admin_qa_http']['calls'] ),
		'automatic recovery cannot overlap future manual retry' );
	$wpdb->update( C\payment_recovery_table(), array( 'status' => 'running', 'due_at' => 0, 'lease_until' => time() + 300 ), array( 'attempt_id' => $id ) );
	qa_payment_check( 'busy' === admin_qa_action( $id ), 'active worker lease blocks manual action' );
	$wpdb->update( C\payment_recovery_table(), array( 'status' => 'pending', 'due_at' => 0, 'lease_until' => 0 ), array( 'attempt_id' => $id ) );
	$GLOBALS['admin_qa_http']['mode'] = 'timeout';
	qa_payment_check( 'pending' === admin_qa_action( $id ) && 'provider_timeout' === admin_qa_job( $id )->last_code,
		'transport timeout is redacted and retryable' );
	qa_payment_check( 'payment_pending' === C\reservation_by_id( $f['event_id'], $f['reservation_id'] )->status,
		'timeout retains capacity' );
	$wpdb->update( C\payment_recovery_table(), array( 'due_at' => 0 ), array( 'attempt_id' => $id ) );
	$GLOBALS['admin_qa_http']['mode'] = 'missing';
	qa_payment_check( 'pending' === admin_qa_action( $id ) && 'provider_not_found' === admin_qa_job( $id )->last_code,
		'lookup failure remains retryable without release' );
	$detail = Admin\payment_operations_detail( $id );
	qa_payment_check( 'pending' === $detail->recovery_status && $detail->due_at > time() && Admin\payment_operations_eligible( $detail, time() ) === false,
		'detail exposes retry schedule and blocks early action' );
	ob_start(); Admin\payment_operations_render_detail( $id ); $html = ob_get_clean();
	qa_payment_check( str_contains( $html, 'Próximo reintento (UTC)') && str_contains( $html, 'Cupo retenido')
		&& str_contains( $html, $f['reference'] ) && ! str_contains( $html, 'synthetic_test_key' ),
		'production detail renders operational state without credential' );

	// A separate PHP/WordPress/MySQL connection pauses after claiming the manual lease.
	$race = qa_payment_fixture(); admin_qa_ready( $race );
	$race_id = (int) $race['attempt']['id'];
	$wpdb->update( C\payment_attempts_table(), array( 'updated_gmt' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ), array( 'id' => $race_id ) );
	$prefix = getenv( 'LCDA_QA_ROOT' ) . '/payment-admin-race';
	$flags = array( '-d', 'extension_dir=' . getenv( 'LCDA_TEST_EXTDIR' ), '-d', 'extension=mysqli', '-d', 'extension=zip',
		'-d', 'extension=curl', '-d', 'extension=mbstring', '-d', 'extension=openssl', '-d', 'extension=gd', '-d', 'extension=intl', '-d', 'extension=fileinfo' );
	$command = array_merge( array( getenv( 'LCDA_TEST_PHP' ) ), $flags,
		array( __DIR__ . '/payment-admin-race-worker.php', (string) $race_id, $prefix ) );
	$process = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes,
		getenv( 'LCDA_QA_ROOT' ), getenv() );
	qa_payment_check( is_resource( $process ), 'independent manual worker started in owned PHP job' );
	fclose( $pipes[0] );
	try {
		$until = microtime( true ) + 20;
		while ( ! is_file( $prefix . '.entered' ) && microtime( true ) < $until ) { usleep( 10000 ); }
		qa_payment_check( is_file( $prefix . '.entered' ) && 'GET' === file_get_contents( $prefix . '.entered' ), 'manual worker paused inside provider GET' );
		$claimed = (object) array( 'id' => $race_id );
		qa_payment_check( false === C\payment_recovery_claim( $claimed, time() ), 'independent connection cannot claim active manual lease' );
		$lookup = new class implements C\Payway_Query_Transport {
			public $calls = 0;
			public function lookup( $reference ) { ++$this->calls; return null; }
		};
		$gateway = new C\Payway_Gateway( array( 'merchant_id' => 'merchant_qa', 'site_id' => '00020220' ), $lookup );
		qa_payment_check( 'idle' === C\run_payment_recovery( $gateway, time() ) && 0 === $lookup->calls,
			'automatic worker cannot query while manual GET is in flight' );
	} finally { file_put_contents( $prefix . '.release', 'go', LOCK_EX ); }
	$until = microtime( true ) + 20;
	do { $status = proc_get_status( $process ); if ( ! $status['running'] ) { break; } usleep( 10000 ); }
	while ( microtime( true ) < $until );
	if ( $status['running'] ) { proc_terminate( $process ); throw new RuntimeException( 'manual worker did not exit' ); }
	$worker_out = stream_get_contents( $pipes[1] ); $worker_err = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] ); fclose( $pipes[2] ); proc_close( $process );
	qa_payment_check( 0 === $status['exitcode'] && is_file( $prefix . '.result' ) && 'pending' === file_get_contents( $prefix . '.result' )
		&& '' === trim( $worker_out ) && '' === trim( $worker_err ), 'manual worker finishes uncertain without duplicate query' );
	qa_payment_check( 'payment_pending' === C\reservation_by_id( $race['event_id'], $race['reservation_id'] )->status
		&& 0 === admin_qa_tickets( $race['order_id'] ), 'cross-process overlap retains capacity and creates no tickets' );
	$handler = qa_payment_fixture(); admin_qa_ready( $handler );
	$handler_id = (int) $handler['attempt']['id'];
	list( $redirect, $traffic ) = admin_qa_handler_request( 'csrf', $handler_id, $flags );
	qa_payment_check( str_contains( $redirect, 'result=nonce' ) && '' === $traffic,
		'registered handler rejects CSRF without provider request' );
	list( $redirect, $traffic ) = admin_qa_handler_request( 'valid', $handler_id, $flags );
	qa_payment_check( str_contains( $redirect, 'result=pending' ) && "GET\n" === $traffic
		&& 'payment_pending' === C\reservation_by_id( $handler['event_id'], $handler['reservation_id'] )->status,
		'registered handler verifies via one synthetic GET and redirects to operational result' );

	// Add bounded historical rows; these are never candidates for payment recovery.
	for ( $n = 0; $n < 27; $n++ ) {
		$reference = $n ? 'LCDA-' . strtoupper( bin2hex( random_bytes( 16 ) ) ) : '<script>alert(1)</script>';
		$wpdb->insert( C\payment_attempts_table(), array( 'event_id' => $f['event_id'], 'reservation_id' => $f['reservation_id'],
			'order_id' => $f['order_id'], 'attempt_key' => wp_generate_uuid4(), 'merchant_reference' => $reference,
			'amount_minor' => 23000, 'currency' => 'ARS', 'status' => 'declined', 'active_slot' => null,
			'created_gmt' => gmdate( 'Y-m-d H:i:s' ), 'updated_gmt' => gmdate( 'Y-m-d H:i:s' ) ) );
		qa_payment_check( 1 === $wpdb->rows_affected, 'historical attempt fixture persisted' );
		if ( 0 === $n ) { $unsafe_id = (int) $wpdb->insert_id; }
	}
	$first = Admin\payment_operations_list( 'declined', 'none', 1 );
	$second = Admin\payment_operations_list( 'declined', 'none', 2 );
	qa_payment_check( 27 === $first[1] && 25 === count( $first[0] ) && 2 === count( $second[0]), 'SQL filters and server pagination use persisted rows' );
	qa_payment_check( array( 'declined', 'none', 2 ) === Admin\payment_operations_filters( array( 'status' => 'declined', 'recovery' => 'none', 'paged' => '2' ) ),
		'request filters are parsed by production code' );
	$_GET = array( 'page' => Admin\PAYMENT_OPERATIONS_PAGE, 'status' => 'declined', 'recovery' => 'none', 'paged' => '2' );
	ob_start(); Admin\payment_operations_render(); $html = ob_get_clean();
	qa_payment_check( str_contains( $html, '27 intentos' ) && str_contains( $html, 'Página 2 de 2' )
		&& str_contains( $html, 'Operaciones de pago</h1>' ) && ! str_contains( $html, 'synthetic_test_key' ),
		'production list screen renders filtered second page without secrets' );
	$_GET = array();
	ob_start(); Admin\payment_operations_render_detail( $unsafe_id ); $html = ob_get_clean();
	qa_payment_check( ! str_contains( $html, '<script>' ) && str_contains( $html, '&lt;script&gt;'), 'detail escapes malicious persisted reference' );
	$wpdb->insert( C\payment_recovery_table(), array( 'attempt_id' => $unsafe_id, 'status' => 'manual_intervention',
		'attempts' => 6, 'due_at' => 0, 'lease_until' => 0, 'last_code' => 'secret-provider-payload', 'updated_gmt' => gmdate( 'Y-m-d H:i:s' ) ) );
	ob_start(); Admin\payment_operations_render_detail( $unsafe_id ); $html = ob_get_clean();
	qa_payment_check( str_contains( $html, 'Intervención manual requerida' ) && str_contains( $html, 'Código no reconocido' )
		&& ! str_contains( $html, 'secret-provider-payload' ), 'manual state is explicit and unknown diagnostic redacted' );

	$rejected = qa_payment_fixture(); admin_qa_ready( $rejected );
	$GLOBALS['admin_qa_http']['mode'] = 'rejected'; $GLOBALS['admin_qa_http']['id']++;
	qa_payment_check( 'settled' === admin_qa_action( (int) $rejected['attempt']['id'] ), 'verified rejection settles through admin action' );
	qa_payment_check( 'declined' === C\payment_attempt_row( $rejected['attempt_key'] )->status
		&& 'checkout_active' === C\reservation_by_id( $rejected['event_id'], $rejected['reservation_id'] )->status
		&& 'pending' === wc_get_order( $rejected['order_id'] )->get_status()
		&& 0 === admin_qa_tickets( $rejected['order_id'] ), 'rejection does not pay order or issue tickets' );
	qa_payment_check( 'ineligible' === admin_qa_action( (int) $rejected['attempt']['id'] ), 'rejected attempt cannot be queried again' );

	$approved = qa_payment_fixture(); admin_qa_ready( $approved );
	$GLOBALS['admin_qa_http']['mode'] = 'approved'; $GLOBALS['admin_qa_http']['id']++;
	qa_payment_check( 'settled' === admin_qa_action( (int) $approved['attempt']['id'] ), 'verified approval settles through admin action' );
	qa_payment_check( 'approved' === C\payment_attempt_row( $approved['attempt_key'] )->status
		&& 'paid' === C\reservation_by_id( $approved['event_id'], $approved['reservation_id'] )->status
		&& wc_get_order( $approved['order_id'] )->get_date_paid()
		&& in_array( wc_get_order( $approved['order_id'] )->get_status(), array( 'processing', 'completed' ), true )
		&& 2 === admin_qa_tickets( $approved['order_id'] ), 'approval pays Woo order and issues exactly two tickets' );
	qa_payment_check( 'ineligible' === admin_qa_action( (int) $approved['attempt']['id'] ) && 2 === admin_qa_tickets( $approved['order_id'] ),
		'repeated approval cannot duplicate tickets' );
	foreach ( $GLOBALS['admin_qa_http']['calls'] as $call ) { qa_payment_check( 'GET' === $call[1], 'injected provider traffic contains GET only' ); }
	qa_payment_check( ! C\checkout_enabled(), 'public checkout remains closed' );
	echo "Payment admin real $storage suite passed.\n";
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL payment admin: ' . $error->getMessage() . "\n" ); exit( 1 ); }
