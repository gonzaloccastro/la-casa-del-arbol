<?php
/** Real MySQL/InnoDB SQL protocol tests; no WordPress runtime is loaded. */
require __DIR__ . '/connection.php';

function check( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo "PASS $message\n";
}

function duplicate_fails( mysqli $db, $sql, $message ) {
	try {
		$db->query( $sql );
	} catch ( mysqli_sql_exception $error ) {
		check( 1062 === $error->getCode(), $message );
		return;
	}
	throw new RuntimeException( "$message: duplicate was accepted" );
}

function make_key( $n ) {
	$hex = md5( 'lcda-mysql-' . $n );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
}

function insert_attempt( mysqli $db, $table, $n, $reservation = 1, $slot = 1, $status = 'prepared' ) {
	$key = make_key( $n );
	$reference = 'LCDA-' . strtoupper( md5( 'reference-' . $n ) );
	$slot_sql = null === $slot ? 'NULL' : (string) (int) $slot;
	$sql = "INSERT INTO $table (event_id,reservation_id,order_id,attempt_key,merchant_reference,amount_minor,currency,status,active_slot,created_gmt,updated_gmt) VALUES (1,"
		. (int) $reservation . ",1,'$key','$reference',100,'ARS','$status',$slot_sql,UTC_TIMESTAMP(),UTC_TIMESTAMP())";
	$db->query( $sql );
	return array( $db->insert_id, $key, $reference, $sql );
}

function workers( $mode, $id, $count, $extra = array() ) {
	$php = getenv( 'LCDA_TEST_PHP' );
	$ext = getenv( 'LCDA_TEST_EXTDIR' );
	if ( ! is_file( $php ) || ! is_dir( $ext ) ) { throw new RuntimeException( 'Worker PHP runtime unavailable.' ); }
	$running = array();
	$environment = array_merge( getenv(), $extra );
	for ( $i = 0; $i < $count; $i++ ) {
		$command = array( $php, '-d', 'extension_dir=' . $ext, '-d', 'extension=mysqli', __DIR__ . '/worker.php', $mode, (string) $id );
		$process = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, __DIR__, $environment );
		if ( ! is_resource( $process ) ) { throw new RuntimeException( 'Could not start worker process.' ); }
		fclose( $pipes[0] );
		$running[] = array( $process, $pipes );
	}
	$results = array();
	foreach ( $running as list( $process, $pipes ) ) {
		$output = stream_get_contents( $pipes[1] );
		$error = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit = proc_close( $process );
		$row = json_decode( $output, true );
		if ( 0 !== $exit || ! is_array( $row ) ) { throw new RuntimeException( "Worker failed: $error $output" ); }
		$results[] = $row;
	}
	return $results;
}

try {
	$db = qa_mysql_connect();
	if ( ( $argv[1] ?? '' ) === 'probe' ) { exit( 0 ); }
	$table = qa_mysql_table();
	$source = file_get_contents( dirname( __DIR__, 3 ) . '/plugins/casa-eventos/inc/commerce/payment-attempts.php' );
	check( strpos( $source, "status = 'unknown', dispatch_auth_hash = %s" ) !== false
		&& strpos( $source, "AND IS_USED_LOCK(%s) = CONNECTION_ID()" ) !== false
		&& strpos( $source, "SET dispatch_auth_hash = '', updated_gmt = %s" ) !== false
		&& strpos( $source, "AND dispatch_auth_hash = %s" ) !== false, 'production claim and consumption SQL anchors match fixture' );
	$start_marker = '$sql = "CREATE TABLE $table (';
	$end_marker = ') " . $wpdb->get_charset_collate()';
	$start = strpos( $source, $start_marker );
	$end = false === $start ? false : strpos( $source, $end_marker, $start );
	check( false !== $start && false !== $end, 'production payment-attempt DDL found' );
	$definition = substr( $source, $start + strlen( '$sql = "' ), $end - $start - strlen( '$sql = "' ) ) . ')';
	$definition = str_replace( '$table', $table, $definition );
	$db->query( $definition . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' );
	$engine = $db->query( "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table'" )->fetch_row()[0] ?? null;
	check( 'InnoDB' === $engine, 'fresh production schema uses InnoDB' );
	$indexes = array();
	$rows = $db->query( "SHOW INDEX FROM $table" );
	while ( $row = $rows->fetch_assoc() ) { $indexes[ $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = array( $row['Column_name'], (int) $row['Non_unique'] ); }
	check( isset( $indexes['PRIMARY'][1] ) && $indexes['PRIMARY'][1] === array( 'id', 0 )
		&& $indexes['attempt_key'][1] === array( 'attempt_key', 0 )
		&& $indexes['merchant_reference'][1] === array( 'merchant_reference', 0 )
		&& $indexes['active_reservation'][1] === array( 'reservation_id', 0 )
		&& $indexes['active_reservation'][2] === array( 'active_slot', 0 ), 'expected unique indexes' );
	$columns = array();
	$rows = $db->query( "SHOW COLUMNS FROM $table" );
	while ( $row = $rows->fetch_assoc() ) { $columns[] = $row['Field']; }
	check( in_array( 'dispatch_auth_hash', $columns, true ) && in_array( 'active_slot', $columns, true ), 'dispatch columns present' );

	list( $id, $key, $reference, $sql ) = insert_attempt( $db, $table, 1 );
	duplicate_fails( $db, $sql, 'attempt_key unique' );
	$duplicate_reference = str_replace( "'$key'", "'" . make_key( 2 ) . "'", $sql );
	duplicate_fails( $db, $duplicate_reference, 'merchant_reference unique' );
	$duplicate_slot = str_replace( "'$reference'", "'LCDA-" . strtoupper( md5( 'reference-3' ) ) . "'", str_replace( "'$key'", "'" . make_key( 3 ) . "'", $sql ) );
	duplicate_fails( $db, $duplicate_slot, 'one active slot per reservation' );
	insert_attempt( $db, $table, 4, 1, null, 'declined' );
	insert_attempt( $db, $table, 5, 1, null, 'approved' );
	check( (int) $db->query( "SELECT COUNT(*) FROM $table WHERE reservation_id = 1 AND active_slot IS NULL" )->fetch_row()[0] === 2, 'multiple historical NULL slots' );

	$event_lock = 'lcda-config-' . md5( 'qa_' . getenv( 'LCDA_TEST_ID' ) . '_:1' );
	$escaped_lock = $db->real_escape_string( $event_lock );
	check( (int) $db->query( "SELECT GET_LOCK('$escaped_lock', 0)" )->fetch_row()[0] === 1, 'GET_LOCK acquired by primary connection' );
	check( (int) $db->query( "SELECT IS_USED_LOCK('$escaped_lock') = CONNECTION_ID()" )->fetch_row()[0] === 1, 'IS_USED_LOCK identifies owner' );
	$other = qa_mysql_connect();
	check( (int) $other->query( "SELECT IS_USED_LOCK('$escaped_lock') = CONNECTION_ID()" )->fetch_row()[0] === 0, 'other connection is not lock owner' );
	$other->query( "UPDATE $table SET status = 'unknown' WHERE id = $id AND IS_USED_LOCK('$escaped_lock') = CONNECTION_ID()" );
	check( 0 === $other->affected_rows, 'conditional UPDATE rejects nonowner' );
	$db->query( "SELECT RELEASE_LOCK('$escaped_lock')" );
	$test_lock = 'lcda-test-' . getenv( 'LCDA_TEST_ID' );
	$escaped_test_lock = $db->real_escape_string( $test_lock );
	check( (int) $db->query( "SELECT GET_LOCK('$escaped_test_lock', 0)" )->fetch_row()[0] === 1, 'test lock acquired for cross-process contention' );
	$busy = workers( 'lock', 0, 1 );
	check( $busy[0]['changed'] === 0 && $busy[0]['connection_id'] !== (int) $db->thread_id, 'independent connection cannot acquire held lock' );
	$db->query( "SELECT RELEASE_LOCK('$escaped_test_lock')" );
	$free = workers( 'lock', 0, 1 );
	check( $free[0]['changed'] === 1, 'independent connection acquires released lock' );

	for ( $round = 0; $round < 8; $round++ ) {
		$db->query( "UPDATE $table SET status = 'prepared', dispatch_auth_hash = '' WHERE id = $id" );
		$claims = workers( 'claim', $id, 6 );
		$winners = array_values( array_filter( $claims, static function ( $row ) { return 1 === $row['changed']; } ) );
		$connections = array_unique( array_column( $claims, 'connection_id' ) );
		check( count( $connections ) === 6 && count( $winners ) === 1, "round $round: six connections, one claim" );
		$secret = $winners[0]['secret'];
		$stored = $db->query( "SELECT status,dispatch_auth_hash FROM $table WHERE id = $id" )->fetch_assoc();
		check( $stored['status'] === 'unknown' && hash_equals( $stored['dispatch_auth_hash'], hash( 'sha256', $secret ) ), "round $round: unknown claim durable" );
		$wrong = workers( 'consume', $id, 1, array( 'LCDA_TEST_SECRET' => str_repeat( 'a', 64 ), 'LCDA_TEST_ATTEMPT_KEY' => $key, 'LCDA_TEST_REFERENCE' => $reference ) );
		check( $wrong[0]['changed'] === 0, "round $round: invalid authorization rejected" );
		$mismatch = workers( 'consume', $id, 1, array( 'LCDA_TEST_SECRET' => $secret, 'LCDA_TEST_ATTEMPT_KEY' => make_key( 99 ), 'LCDA_TEST_REFERENCE' => $reference ) );
		check( $mismatch[0]['changed'] === 0, "round $round: mismatched attempt rejected" );
		$consumes = workers( 'consume', $id, 6, array( 'LCDA_TEST_SECRET' => $secret, 'LCDA_TEST_ATTEMPT_KEY' => $key, 'LCDA_TEST_REFERENCE' => $reference ) );
		check( count( array_unique( array_column( $consumes, 'connection_id' ) ) ) === 6
			&& count( array_filter( $consumes, static function ( $row ) { return 1 === $row['changed']; } ) ) === 1, "round $round: one authorization consumption" );
		$replay = workers( 'consume', $id, 1, array( 'LCDA_TEST_SECRET' => $secret, 'LCDA_TEST_ATTEMPT_KEY' => $key, 'LCDA_TEST_REFERENCE' => $reference ) );
		check( $replay[0]['changed'] === 0 && $db->query( "SELECT dispatch_auth_hash FROM $table WHERE id = $id" )->fetch_row()[0] === '', "round $round: replay rejected" );
	}

	$db->query( "UPDATE $table SET status = 'prepared', dispatch_auth_hash = '' WHERE id = $id" );
	$claim = workers( 'claim', $id, 1 )[0];
	check( $claim['changed'] === 1, 'interrupted processing: claim committed' );
	$retry = workers( 'claim', $id, 1 )[0];
	check( $retry['changed'] === 0, 'interrupted processing: no second claim' );
	$state = $db->query( "SELECT status,dispatch_auth_hash FROM $table WHERE id = $id" )->fetch_assoc();
	check( $state['status'] === 'unknown' && hash_equals( $state['dispatch_auth_hash'], hash( 'sha256', $claim['secret'] ) ), 'interrupted processing retains durable unknown state' );

	$command = array( getenv( 'LCDA_TEST_PHP' ), '-d', 'extension_dir=' . getenv( 'LCDA_TEST_EXTDIR' ), '-d', 'extension=mysqli', __DIR__ . '/worker.php', 'hold', '0' );
	$process = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, __DIR__, getenv() );
	if ( ! is_resource( $process ) ) { throw new RuntimeException( 'Cannot start lock holder.' ); }
	fclose( $pipes[0] );
	$holder = json_decode( fgets( $pipes[1] ), true );
	check( is_array( $holder ) && $holder['changed'] === 1, 'worker holds GET_LOCK before termination' );
	check( (int) $db->query( "SELECT IS_USED_LOCK('lcda-test-" . getenv( 'LCDA_TEST_ID' ) . "')" )->fetch_row()[0] === $holder['connection_id'], 'lock owner is independent worker connection' );
	proc_terminate( $process );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $process );
	$released = workers( 'lock', 0, 1 );
	check( $released[0]['changed'] === 1, 'connection termination releases GET_LOCK' );
	$db->close();
	echo "MySQL SQL integration suite passed (8 concurrency rounds).\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL ' . $error->getMessage() . "\n" );
	exit( 1 );
}
