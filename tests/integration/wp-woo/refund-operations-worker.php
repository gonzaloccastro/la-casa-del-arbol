<?php
/** Concurrent administrator request in the run-owned QA site. */
if ( PHP_SAPI !== 'cli' || count( $argv ) !== 4 || ! ctype_digit( $argv[1] ) || ! in_array( $argv[2], array( 'a', 'b' ), true ) ) { exit( 2 ); }
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$root = getenv( 'LCDA_QA_ROOT' );
$prefix = $argv[3];
if ( ! $root || dirname( $prefix ) !== $root || trim( (string) file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' ) ) { exit( 3 ); }
define( 'WP_ADMIN', true );
require $root . '/site/wordpress/wp-load.php';
wp_set_current_user( get_user_by( 'login', 'qa-admin' )->ID );
file_put_contents( $prefix . '.' . $argv[2] . '.ready', 'ready', LOCK_EX );
$until = microtime( true ) + 20;
while ( ! is_file( $prefix . '.go' ) && microtime( true ) < $until ) { usleep( 10000 ); }
if ( ! is_file( $prefix . '.go' ) ) { exit( 4 ); }
$result = \CasaEventos\Admin\refund_ops_prepare( (int) $argv[1] );
echo wp_json_encode( is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : $result );
