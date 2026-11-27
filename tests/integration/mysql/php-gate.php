<?php
/** Do not execute a suite until its parent has assigned this PHP process to its Job Object. */
if ( PHP_SAPI !== 'cli' || count( $argv ) < 3 ) { exit( 2 ); }
$gate = $argv[1];
$script = $argv[2];
$deadline = microtime( true ) + 10;
while ( ! is_file( $gate ) && microtime( true ) < $deadline ) { usleep( 10000 ); }
if ( ! is_file( $gate ) || trim( (string) file_get_contents( $gate ) ) !== 'go' ) { exit( 3 ); }
array_splice( $argv, 1, 2 );
$argv[0] = $script;
$argc = count( $argv );
require $script;
