<?php
/** Independent process for the MySQL dispatch and lock races. */
require __DIR__ . '/connection.php';

$mode = $argv[1] ?? '';
$id = isset( $argv[2] ) ? (int) $argv[2] : 0;
$db = qa_mysql_connect();
$table = qa_mysql_table();
$lock = 'lcda-test-' . getenv( 'LCDA_TEST_ID' );
$result = array( 'connection_id' => (int) $db->query( 'SELECT CONNECTION_ID()' )->fetch_row()[0] );

if ( 'claim' === $mode ) {
	$event_lock = 'lcda-config-' . md5( 'qa_' . getenv( 'LCDA_TEST_ID' ) . '_:1' );
	$escaped_lock = $db->real_escape_string( $event_lock );
	if ( (int) $db->query( "SELECT GET_LOCK('$escaped_lock', 0)" )->fetch_row()[0] !== 1 ) {
		$result['changed'] = 0;
		echo json_encode( $result ), "\n";
		exit( 0 );
	}
	$secret = bin2hex( random_bytes( 32 ) );
	$stmt = $db->prepare( "UPDATE $table SET status = 'unknown', dispatch_auth_hash = ?, updated_gmt = UTC_TIMESTAMP() WHERE id = ? AND status = 'prepared' AND active_slot = 1 AND dispatch_auth_hash = '' AND IS_USED_LOCK(?) = CONNECTION_ID()" );
	$hash = hash( 'sha256', $secret );
	$stmt->bind_param( 'sis', $hash, $id, $event_lock );
	$stmt->execute();
	$result['changed'] = $stmt->affected_rows;
	if ( 1 === $stmt->affected_rows ) { $result['secret'] = $secret; }
	$db->query( "SELECT RELEASE_LOCK('$escaped_lock')" );
} elseif ( 'consume' === $mode ) {
	$hash = hash( 'sha256', getenv( 'LCDA_TEST_SECRET' ) ?: '' );
	$stmt = $db->prepare( "UPDATE $table SET dispatch_auth_hash = '', updated_gmt = UTC_TIMESTAMP() WHERE id = ? AND event_id = 1 AND reservation_id = 1 AND order_id = 1 AND attempt_key = ? AND merchant_reference = ? AND amount_minor = 100 AND currency = 'ARS' AND status = 'unknown' AND active_slot = 1 AND dispatch_auth_hash = ?" );
	$key = getenv( 'LCDA_TEST_ATTEMPT_KEY' );
	$reference = getenv( 'LCDA_TEST_REFERENCE' );
	$stmt->bind_param( 'isss', $id, $key, $reference, $hash );
	$stmt->execute();
	$result['changed'] = $stmt->affected_rows;
} elseif ( 'lock' === $mode || 'hold' === $mode ) {
	$result['changed'] = (int) $db->query( "SELECT GET_LOCK('" . $db->real_escape_string( $lock ) . "', 0)" )->fetch_row()[0];
	if ( 'hold' === $mode ) {
		echo json_encode( $result ), "\n";
		flush();
		sleep( 30 );
		exit( 0 );
	}
	if ( 1 === $result['changed'] ) { $db->query( "SELECT RELEASE_LOCK('" . $db->real_escape_string( $lock ) . "')" ); }
} else {
	throw new RuntimeException( 'Unknown worker mode.' );
}

echo json_encode( $result ), "\n";
