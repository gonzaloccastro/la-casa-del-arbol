<?php
/** Independent WordPress process for the run-owned payment concurrency suite. */
if ( PHP_SAPI !== 'cli' || count( $argv ) !== 4 ) { exit( 2 ); }
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$root = getenv( 'LCDA_QA_ROOT' );
if ( ! $root || trim( (string) @file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' ) ) { exit( 3 ); }
require $root . '/site/wordpress/wp-load.php';
$mode = $argv[1]; $prefix = $argv[2]; $input = $argv[3];
if ( ! str_starts_with( realpath( dirname( $prefix ) ) ?: '', realpath( $root ) ?: "\0" )
	|| ! str_starts_with( realpath( $input ) ?: '', ( realpath( $root ) ?: "\0" ) . DIRECTORY_SEPARATOR ) ) { exit( 4 ); }
$data = json_decode( file_get_contents( $input ), true, 512, JSON_THROW_ON_ERROR );
$db = $GLOBALS['wpdb'];
$connection = (int) $db->get_var( 'SELECT CONNECTION_ID()' );
file_put_contents( $prefix . '.ready', (string) $connection, LOCK_EX );
$deadline = microtime( true ) + 30;
while ( ! is_file( $prefix . '.go' ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
if ( ! is_file( $prefix . '.go' ) ) { exit( 5 ); }
try {
	$event = (int) $data['event_id'];
	$key = $data['attempt_key'];
	$result = array( 'connection_id' => $connection, 'mode' => $mode );
	switch ( $mode ) {
		case 'claim': case 'crash_claim':
			$value = \CasaEventos\Commerce\claim_payment_attempt_dispatch( $event, (int) $data['reservation_id'], $key );
			$result['value'] = is_wp_error( $value ) ? array( 'error' => $value->get_error_code() ) : $value;
			break;
		case 'consume': case 'crash_consume':
			$result['value'] = \CasaEventos\Commerce\consume_payment_dispatch( $data['claim'], $data['secret'] );
			break;
		case 'dispatch':
			$recording_failed = false;
			$http = static function ( $url, $args ) use ( $data, &$recording_failed ) {
				if ( 'POST' !== ( $args['method'] ?? null ) || 'https://developers.decidir.com/api/v2/payments' !== $url ) {
					throw new RuntimeException( 'unexpected offline HTTP request' );
				}
				$body = json_decode( $args['body'], true );
				if ( ! is_array( $body ) || $body['site_transaction_id'] !== $data['reference'] ) {
					throw new RuntimeException( 'unexpected payment reference' );
				}
				$record = "POST\n";
				$written = @file_put_contents( $data['post_log'], $record, FILE_APPEND | LOCK_EX );
				if ( strlen( $record ) !== $written ) {
					$recording_failed = true;
					throw new RuntimeException( 'callback record incomplete' );
				}
				return 'timeout' === $data['response']
					? new WP_Error( 'http_request_failed', 'timeout' )
					: array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
			};
			$transport = new \CasaEventos\Commerce\Payway_Sandbox_Create( 'merchant-1', '00020220', str_repeat( 'x', 32 ), $http );
			$value = \CasaEventos\Commerce\dispatch_payway_payment( $data['purchase'], $data['method'], $transport );
			// The production transport catches callback exceptions; the QA recorder must still fail the worker.
			if ( $recording_failed ) { throw new RuntimeException( 'callback record incomplete' ); }
			$result['value'] = is_wp_error( $value ) ? array( 'error' => $value->get_error_code() ) : $value;
			break;
		case 'verify':
			require_once __DIR__ . '/payment-race-verify.php';
			$result['value'] = qa_payment_race_verify( $data );
			break;
		case 'lock_holder':
			$value = \CasaEventos\Commerce\acquire( $event );
			$result['value'] = ! is_wp_error( $value ) && \CasaEventos\Commerce\owns_lock( $event );
			break;
		case 'lock_probe':
			$value = \CasaEventos\Commerce\acquire( $event );
			$result['value'] = is_wp_error( $value ) ? $value->get_error_code() : 'acquired';
			if ( ! is_wp_error( $value ) ) { \CasaEventos\Commerce\release( $event ); }
			break;
		default: exit( 6 );
	}
	$completed = $prefix . '.result';
	$draft = $completed . '.tmp';
	if ( false === file_put_contents( $draft, wp_json_encode( $result ), LOCK_EX ) || ! rename( $draft, $completed ) ) {
		throw new RuntimeException( 'worker result checkpoint failed' );
	}
	if ( str_starts_with( $mode, 'crash_' ) || 'lock_holder' === $mode ) {
		while ( microtime( true ) < $deadline ) { usleep( 10000 ); }
		exit( 7 );
	}
} catch ( Throwable $error ) {
	fwrite( STDERR, 'Worker failed: ' . get_class( $error ) . "\n" );
	exit( 8 );
}
