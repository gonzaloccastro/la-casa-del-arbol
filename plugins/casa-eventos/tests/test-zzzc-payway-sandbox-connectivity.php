<?php
/** The positional opt-in still requires the environment guard before any request. */
t_group( 'T4-B2.2C/Payway sandbox CLI guard' );
define( 'WP_CLI', true );
function wp_get_environment_type() { return 'local'; }
$args = array( 'execute' );
$previous_guard = getenv( 'LCDA_PAYWAY_SANDBOX_CONNECTIVITY' );
putenv( 'LCDA_PAYWAY_SANDBOX_CONNECTIVITY' );
$rejected = false;
try { require __DIR__ . '/sandbox-connectivity.php'; }
catch ( RuntimeException $exception ) { $rejected = true; }
if ( false !== $previous_guard ) { putenv( 'LCDA_PAYWAY_SANDBOX_CONNECTIVITY=' . $previous_guard ); }
t_ok( $rejected, 'positional execute cannot bypass the environment guard' );
