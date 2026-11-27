<?php
/** Real Casa Eventos/Woo/InnoDB payment races in a disposable, Job-contained runtime. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$root = getenv( 'LCDA_QA_ROOT' );
if ( ! $root || trim( (string) @file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' ) ) { exit( 2 ); }
require $root . '/site/wordpress/wp-load.php';
require __DIR__ . '/payment-fixture-shared.php';

function race_check( $condition, $label ) {
	if ( ! $condition ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
function race_write( $path, $value ) {
	if ( false === file_put_contents( $path, wp_json_encode( $value, JSON_THROW_ON_ERROR ), LOCK_EX ) ) { throw new RuntimeException( 'fixture write failed' ); }
}
function race_wait( $path, $seconds = 20 ) {
	$until = microtime( true ) + $seconds;
	while ( ! is_file( $path ) && microtime( true ) < $until ) { usleep( 10000 ); }
	if ( ! is_file( $path ) ) { throw new RuntimeException( 'worker barrier timeout' ); }
}
function race_start( $mode, $data, $group, $number ) {
	$root = getenv( 'LCDA_QA_ROOT' );
	$prefix = $root . '/race-' . $group . '-' . $number;
	$input = $prefix . '.json';
	race_write( $input, $data );
	$php = getenv( 'LCDA_TEST_PHP' ); $ext = getenv( 'LCDA_TEST_EXTDIR' );
	$flags = array( '-d', 'extension_dir=' . $ext, '-d', 'extension=mysqli', '-d', 'extension=zip',
		'-d', 'extension=curl', '-d', 'extension=mbstring', '-d', 'extension=openssl',
		'-d', 'extension=gd', '-d', 'extension=intl', '-d', 'extension=fileinfo' );
	$command = array_merge( array( $php ), $flags, array( __DIR__ . '/payment-race-worker.php', $mode, $prefix, $input ) );
	$process = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $root, getenv() );
	if ( ! is_resource( $process ) ) { throw new RuntimeException( 'worker start failed' ); }
	fclose( $pipes[0] );
	return array( 'process' => $process, 'pipes' => $pipes, 'prefix' => $prefix );
}
function race_stop( &$worker, $crash = false ) {
	$prefix = $worker['prefix']; $process = $worker['process'];
	if ( $crash && ! proc_terminate( $process ) ) { throw new RuntimeException( 'worker termination failed' ); }
	$until = microtime( true ) + 15;
	do { $status = proc_get_status( $process ); if ( ! $status['running'] ) { break; } usleep( 10000 ); }
	while ( microtime( true ) < $until );
	if ( $status['running'] ) { throw new RuntimeException( 'worker exit uncertain' ); }
	$stdout = stream_get_contents( $worker['pipes'][1] );
	$stderr = stream_get_contents( $worker['pipes'][2] );
	fclose( $worker['pipes'][1] ); fclose( $worker['pipes'][2] );
	proc_close( $process );
	if ( ! $crash && ( 0 !== $status['exitcode'] || '' !== trim( $stdout ) || '' !== trim( $stderr ) ) ) {
		throw new RuntimeException( 'worker failed or produced unexpected output' );
	}
	if ( $crash && ! is_file( $prefix . '.result' ) ) { throw new RuntimeException( 'crashed worker did not persist checkpoint' ); }
	$result = json_decode( file_get_contents( $prefix . '.result' ), true, 512, JSON_THROW_ON_ERROR );
	$worker['process'] = null;
	return $result;
}
function race_workers( $mode, $data, $count, $group, $host_barrier = false ) {
	$workers = array();
	for ( $i = 0; $i < $count; $i++ ) { $workers[] = race_start( $mode, $data, $group, $i ); }
	foreach ( $workers as $worker ) { race_wait( $worker['prefix'] . '.ready' ); }
	if ( $host_barrier ) {
		file_put_contents( getenv( 'LCDA_QA_ROOT' ) . '/race-job-ready', 'ready', LOCK_EX );
		race_wait( getenv( 'LCDA_QA_ROOT' ) . '/race-job-go' );
	}
	foreach ( $workers as $worker ) { file_put_contents( $worker['prefix'] . '.go', 'go', LOCK_EX ); }
	$results = array();
	foreach ( $workers as &$worker ) { $results[] = race_stop( $worker ); } unset( $worker );
	$connections = array_column( $results, 'connection_id' );
	$coordinator_connection = (int) $GLOBALS['wpdb']->get_var( 'SELECT CONNECTION_ID()' );
	race_check( count( array_unique( $connections ) ) === $count
		&& ! in_array( $coordinator_connection, $connections, true ), 'independent worker MySQL connections' );
	return $results;
}
function race_fixture() {
	$fixture = qa_payment_fixture();
	$fixture['identity'] = array_intersect_key( $fixture['attempt'], array_flip( array( 'id', 'event_id', 'reservation_id', 'order_id', 'attempt_key', 'merchant_reference', 'amount_minor', 'currency' ) ) );
	return $fixture;
}
function race_state( $fixture, $status, $hash ) {
	static $inspection = 0;
	$expected = array_intersect_key( $fixture, array_flip( array( 'event_id', 'reservation_id', 'order_id',
		'type_id', 'attempt_key', 'identity', 'order_count', 'stock_before' ) ) );
	$expected['status'] = $status;
	$expected['auth_hash'] = $hash;
	$expected['storage'] = getenv( 'LCDA_QA_ORDER_STORAGE' );
	$results = race_workers( 'verify', $expected, 1, 'verify-' . $inspection++ );
	race_check( true === $results[0]['value'], 'fresh-process persisted Woo, reservation, attempt and ticket state' );
}
function race_claim( $fixture, $group, $host = false ) {
	$results = race_workers( 'claim', $fixture, 4, $group, $host );
	$won = array_values( array_filter( $results, static function ( $item ) { return isset( $item['value']['dispatch_secret'] ); } ) );
	race_check( 1 === count( $won ), 'exactly one claim winner' );
	$secret = $won[0]['value']['dispatch_secret'];
	$claim = $won[0]['value']; unset( $claim['dispatch_secret'] );
	race_state( $fixture, 'unknown', hash( 'sha256', $secret ) );
	return array( $claim, $secret );
}

try {
	$storage = getenv( 'LCDA_QA_ORDER_STORAGE' );
	race_check( in_array( $storage, array( 'Legacy', 'Hpos' ), true ), 'explicit Woo storage mode requested' );
	$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	race_check( $hpos === ( 'Hpos' === $storage ), 'requested Woo storage mode active before orders' );
	$admin = get_user_by( 'login', 'qa-admin' ); wp_set_current_user( $admin->ID );
	for ( $round = 0; $round < 3; $round++ ) {
		$f = race_fixture();
		list( $claim, $secret ) = race_claim( $f, 'claim-' . $round, 0 === $round );
		$results = race_workers( 'consume', array_merge( $f, array( 'claim' => $claim, 'secret' => $secret ) ), 4, 'consume-' . $round );
		race_check( 1 === count( array_filter( $results, static function ( $item ) { return true === $item['value']; } ) ), 'exactly one authorization consumption' );
		race_state( $f, 'unknown', '' );
		$replay = \CasaEventos\Commerce\claim_payment_attempt_dispatch( $f['event_id'], $f['reservation_id'], $f['attempt_key'] );
		race_check( is_wp_error( $replay ) && false === \CasaEventos\Commerce\consume_payment_dispatch( $claim, $secret ), 'claim and consumption replays rejected' );
	}
	$f = race_fixture();
	$worker = race_start( 'crash_claim', $f, 'crash-claim', 0 ); race_wait( $worker['prefix'] . '.ready' );
	file_put_contents( $worker['prefix'] . '.go', 'go' ); race_wait( $worker['prefix'] . '.result' );
	$value = race_stop( $worker, true )['value'];
	race_check( isset( $value['dispatch_secret'] ), 'claim persisted before worker crash' );
	race_state( $f, 'unknown', hash( 'sha256', $value['dispatch_secret'] ) );
	$blocked = \CasaEventos\Commerce\claim_payment_attempt_dispatch( $f['event_id'], $f['reservation_id'], $f['attempt_key'] );
	race_check( is_wp_error( $blocked ), 'crashed claim cannot be reclaimed' );
	$other = \CasaEventos\Commerce\prepare_payment_attempt( $f['event_id'], $f['reservation_id'], $f['request_key'], $f['secret'], wp_generate_uuid4() );
	race_check( is_wp_error( $other ), 'crashed claim blocks a second payment attempt' );
	$marked = \CasaEventos\Commerce\mark_payment_attempt_reconciliation_required( $f['event_id'], $f['attempt_key'] );
	race_check( ! is_wp_error( $marked ), 'stranded claim escalated without dispatch' );
	race_state( $f, 'reconciliation_required', '' );
	$f = race_fixture(); list( $claim, $secret ) = race_claim( $f, 'crash-consume-claim' );
	$worker = race_start( 'crash_consume', array_merge( $f, array( 'claim' => $claim, 'secret' => $secret ) ), 'crash-consume', 0 );
	race_wait( $worker['prefix'] . '.ready' ); file_put_contents( $worker['prefix'] . '.go', 'go' );
	race_wait( $worker['prefix'] . '.result' ); $value = race_stop( $worker, true )['value'];
	race_check( true === $value, 'authorization consumed before simulated process crash' );
	race_state( $f, 'unknown', '' );
	race_check( false === \CasaEventos\Commerce\consume_payment_dispatch( $claim, $secret ), 'crashed consumption cannot repeat' );
	foreach ( array( 'timeout', 'ambiguous' ) as $response ) {
		$f = race_fixture();
		$log = $root . '/race-post-' . $response . '.log';
		$data = array_merge( $f, array( 'purchase' => array( 'event_id' => $f['event_id'], 'reservation_id' => $f['reservation_id'],
			'request_key' => $f['request_key'], 'session_secret' => $f['secret'], 'attempt_key' => $f['attempt_key'] ),
			'method' => array( 'token' => '12345678-1234-1234-1234-123456789abc', 'payment_method_id' => 1, 'bin' => '450799' ),
			'post_log' => $log, 'response' => $response ) );
		$results = race_workers( 'dispatch', $data, 4, 'dispatch-' . $response );
		$sent = is_file( $log ) ? file( $log, FILE_IGNORE_NEW_LINES ) : array();
		race_check( 1 === count( $sent ) && 'POST' === $sent[0], 'one offline POST callback under dispatch race' );
		$outcomes = array_values( array_filter( $results, static function ( $item ) {
			return ( $item['value']['status'] ?? '' ) === 'reconciliation_required';
		} ) );
		race_check( 1 === count( $outcomes ) && 'uncertain' === ( $outcomes[0]['value']['classification'] ?? null ),
			$response . ' classified uncertain by production orchestration' );
		race_state( $f, 'reconciliation_required', '' );
		$repeat = race_workers( 'dispatch', $data, 1, 'replay-' . $response );
		race_check( isset( $repeat[0]['value']['error'] ) && 1 === count( file( $log ) ), 'uncertain dispatch replay makes no POST' );
	}
	$f = race_fixture();
	$worker = race_start( 'lock_holder', $f, 'lock-holder', 0 ); race_wait( $worker['prefix'] . '.ready' );
	file_put_contents( $worker['prefix'] . '.go', 'go' ); race_wait( $worker['prefix'] . '.result' );
	$owner = json_decode( file_get_contents( $worker['prefix'] . '.result' ), true, 512, JSON_THROW_ON_ERROR );
	$lock = \CasaEventos\Commerce\lock_name( $f['event_id'] ); global $wpdb;
	$current = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
	$used = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) );
	race_check( true === $owner['value'] && $used === $owner['connection_id'] && $used !== $current, 'GET_LOCK belongs to independent worker connection' );
	$probe = race_workers( 'lock_probe', $f, 1, 'lock-probe');
	race_check( 'casa_tickets_busy' === $probe[0]['value'], 'other connection cannot acquire owned lock' );
	race_check( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $lock ) ) === 0, 'other connection cannot satisfy ownership predicate' );
	race_stop( $worker, true );
	$until = microtime( true ) + 10;
	while ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) ) && microtime( true ) < $until ) { usleep( 10000 ); }
	$acquired = \CasaEventos\Commerce\acquire( $f['event_id'] );
	race_check( true === $acquired && \CasaEventos\Commerce\owns_lock( $f['event_id'] ), 'connection termination releases lock for legitimate acquisition' );
	\CasaEventos\Commerce\release( $f['event_id'] );
	\CasaEventos\Commerce\release( $f['event_id'] );
	echo "Real payment concurrency suite passed ($storage).\n";
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL payment concurrency: ' . $error->getMessage() . "\n" ); exit( 1 ); }
