<?php
/** Independent connection: cancellation must fail closed while reconciliation owns the event lock. */
if ( PHP_SAPI !== 'cli' || count( $argv ) !== 2 || ! ctype_digit( $argv[1] ) ) { exit( 2 ); }
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$root = getenv( 'LCDA_QA_ROOT' );
if ( ! $root || trim( (string) @file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' ) ) { exit( 3 ); }
require $root . '/site/wordpress/wp-load.php';
wp_set_current_user( get_user_by( 'login', 'qa-admin' )->ID );
$result = \CasaEventos\Core\save_event( (int) $argv[1], array( 'status' => 'cancelled' ), null );
if ( is_wp_error( $result ) && 'casa_tickets_busy' === $result->get_error_code() ) { exit( 0 ); }
fwrite( STDERR, is_wp_error( $result ) ? $result->get_error_code() : 'cancellation unexpectedly committed' );
exit( 1 );
