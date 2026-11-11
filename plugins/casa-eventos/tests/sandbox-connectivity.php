<?php
/**
 * Explicitly opt-in, read-only sandbox healthcheck for later WP-CLI QA.
 * Run only in a disposable local WordPress clone:
 * LCDA_PAYWAY_SANDBOX_CONNECTIVITY=1 wp eval-file plugins/casa-eventos/tests/sandbox-connectivity.php -- --execute
 * Requires LCDA_PAYWAY_SANDBOX_PRIVATE_API_KEY, LCDA_PAYWAY_MERCHANT_ID and LCDA_PAYWAY_SITE_ID
 * in the process environment. Never pass keys on the command line.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( '--execute', $args ?? array(), true )
	|| '1' !== getenv( 'LCDA_PAYWAY_SANDBOX_CONNECTIVITY' )
	|| ! function_exists( 'wp_get_environment_type' ) || 'local' !== wp_get_environment_type()
	|| ! class_exists( 'CasaEventos\Commerce\Payway_Sandbox_Transport' ) ) {
	throw new RuntimeException( 'Sandbox healthcheck requires an explicit local WP-CLI opt-in.' );
}
$transport = CasaEventos\Commerce\Payway_Sandbox_Transport::from_environment(
	getenv( 'LCDA_PAYWAY_MERCHANT_ID' ), getenv( 'LCDA_PAYWAY_SITE_ID' )
);
if ( ! $transport->healthcheck() ) {
	WP_CLI::error( 'Sandbox healthcheck unresolved: ' . $transport->last_error_code() );
}
WP_CLI::success( 'Sandbox healthcheck returned HTTP 200 and valid JSON.' );
