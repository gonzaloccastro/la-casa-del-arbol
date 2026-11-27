<?php
/** Controlled lifecycle helper; never connects to a database or external service. */
if ( PHP_SAPI !== 'cli' ) { exit( 2 ); }
$mode = $argv[1] ?? '';
if ( 'normal' === $mode ) {
	if ( isset( $argv[2] ) ) { file_put_contents( $argv[2], 'executed' ); }
	echo "fixture stdout\n"; exit( 0 );
}
if ( 'nonzero' === $mode ) { fwrite( STDERR, "fixture stderr\n" ); exit( 17 ); }
if ( 'large' === $mode ) {
	fwrite( STDOUT, str_repeat( 'o', 1200000 ) );
	fwrite( STDERR, str_repeat( 'e', 1200000 ) );
	exit( 0 );
}
if ( 'sleep' === $mode ) {
	if ( isset( $argv[2] ) ) { file_put_contents( $argv[2], 'started' ); }
	sleep( 30 ); exit( 0 );
}
if ( 'child' === $mode ) {
	$php = PHP_BINARY;
	$command = array( $php, __FILE__, 'sleep', $argv[2] );
	$child = proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	if ( ! is_resource( $child ) ) { exit( 4 ); }
	fclose( $pipes[0] );
	sleep( 30 ); exit( 0 );
}
exit( 2 );
