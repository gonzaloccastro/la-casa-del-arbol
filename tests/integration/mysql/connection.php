<?php
/** Connection guard: no SQL mutation before identifying this disposable instance. */
function qa_mysql_connect() {
	foreach ( array( 'LCDA_TEST_ID', 'LCDA_TEST_PORT', 'LCDA_TEST_DATADIR', 'LCDA_TEST_DB', 'LCDA_TEST_PASSWORD', 'LCDA_TEST_PIDFILE', 'LCDA_TEST_SERVER_PID' ) as $name ) {
		if ( ! getenv( $name ) ) { throw new RuntimeException( "Missing $name" ); }
	}
	$id = getenv( 'LCDA_TEST_ID' );
	$name = getenv( 'LCDA_TEST_DB' );
	if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || $name !== 'lcda_' . $id ) {
		throw new RuntimeException( 'Invalid execution identity.' );
	}
	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
	$db = mysqli_init();
	$db->options( MYSQLI_OPT_CONNECT_TIMEOUT, 2 );
	$db->real_connect( '127.0.0.1', 'lcda_test', getenv( 'LCDA_TEST_PASSWORD' ), $name, (int) getenv( 'LCDA_TEST_PORT' ) );
	$server = $db->query( 'SELECT @@datadir, @@port, @@version, @@pid_file' )->fetch_row();
	$actual = realpath( $server[0] );
	$expected = realpath( getenv( 'LCDA_TEST_DATADIR' ) );
	if ( ! $actual || ! $expected || strcasecmp( str_replace( '\\', '/', $actual ), str_replace( '\\', '/', $expected ) ) !== 0
		|| (int) $server[1] !== (int) getenv( 'LCDA_TEST_PORT' ) || strpos( $server[2], '8.4.' ) !== 0
		|| realpath( $server[3] ) !== realpath( getenv( 'LCDA_TEST_PIDFILE' ) )
		|| trim( (string) @file_get_contents( getenv( 'LCDA_TEST_PIDFILE' ) ) ) !== getenv( 'LCDA_TEST_SERVER_PID' ) ) {
		$db->close();
		throw new RuntimeException( 'Connected server is not the execution-owned MySQL 8.4 instance.' );
	}
	$marker = $db->query( 'SELECT run_id FROM lcda_run_owner LIMIT 1' )->fetch_row();
	if ( ! $marker || ! hash_equals( $id, $marker[0] ) ) {
		$db->close();
		throw new RuntimeException( 'Disposable database ownership marker mismatch.' );
	}
	return $db;
}

function qa_mysql_table() {
	return 'qa_' . getenv( 'LCDA_TEST_ID' ) . '_lcda_payment_attempts';
}
