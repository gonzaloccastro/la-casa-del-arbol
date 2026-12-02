<?php
/** Installation phases. Every WordPress boot first probes the execution-owned DB. */
if ( PHP_SAPI !== 'cli' || ! in_array( $argv[1] ?? '', array( 'config', 'install', 'activate' ), true ) ) { exit( 2 ); }
require dirname( __DIR__ ) . '/mysql/connection.php';

function qa_setup_check( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }

try {
	$db = qa_mysql_connect(); $db->close();
	$root = getenv( 'LCDA_QA_ROOT' );
	qa_setup_check( is_dir( $root ) && trim( (string) file_get_contents( $root . '/owner.id' ) ) === getenv( 'LCDA_TEST_ID' ), 'Run root mismatch.' );
	$site = $root . '/site/wordpress';
	$phase = $argv[1];
	if ( 'config' === $phase ) {
		$config = $site . '/wp-config.php';
		qa_setup_check( ! file_exists( $config ), 'WordPress config already exists.' );
		$constants = array(
			'DB_NAME' => getenv( 'LCDA_TEST_DB' ), 'DB_USER' => 'lcda_test',
			'DB_PASSWORD' => getenv( 'LCDA_TEST_PASSWORD' ), 'DB_HOST' => '127.0.0.1:' . getenv( 'LCDA_TEST_PORT' ),
			'DB_CHARSET' => 'utf8mb4', 'DB_COLLATE' => '', 'WP_HOME' => 'http://qa.invalid',
			'WP_SITEURL' => 'http://qa.invalid', 'WP_HTTP_BLOCK_EXTERNAL' => true,
			'DISABLE_WP_CRON' => true, 'AUTOMATIC_UPDATER_DISABLED' => true,
			'WP_AUTO_UPDATE_CORE' => false, 'WP_DEBUG' => false, 'WP_ENVIRONMENT_TYPE' => 'local',
		);
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $key ) { $constants[ $key ] = bin2hex( random_bytes( 32 ) ); }
		$source = "<?php\n";
		$source .= 'require_once ' . var_export( dirname( __DIR__ ) . '/mysql/connection.php', true ) . ";\n";
		$source .= '$lcda_guard = qa_mysql_connect(); $lcda_guard->close(); unset($lcda_guard);' . "\n";
		foreach ( $constants as $name => $value ) { $source .= 'define(' . var_export( $name, true ) . ', ' . var_export( $value, true ) . ");\n"; }
		// The database is already run-unique; a short prefix keeps Woo table names below MySQL's 64-character limit.
		$source .= '$table_prefix = ' . var_export( 'qa_', true ) . ";\n";
		$source .= "if ( ! defined('ABSPATH') ) { define('ABSPATH', __DIR__ . '/'); }\nrequire_once ABSPATH . 'wp-settings.php';\n";
		qa_setup_check( false !== file_put_contents( $config, $source, LOCK_EX ), 'Cannot create WordPress config.' );
		$mu = $site . '/wp-content/mu-plugins';
		qa_setup_check( is_dir( $mu ) || mkdir( $mu, 0700, true ), 'Cannot create MU plugin directory.' );
		$blocker = <<<'PHP'
<?php
/** Offline QA: loaded before ordinary plugins on every WordPress boot. */
add_filter( 'pre_http_request', static function () { return new WP_Error( 'lcda_qa_http_blocked', 'Offline QA blocks HTTP.' ); }, PHP_INT_MAX );
add_filter( 'pre_wp_mail', static function () { return true; }, PHP_INT_MAX );
add_filter( 'pre_schedule_event', static function () { return false; }, PHP_INT_MAX );
add_filter( 'pre_reschedule_event', static function () { return false; }, PHP_INT_MAX );
add_filter( 'automatic_updater_disabled', '__return_true', PHP_INT_MAX );
add_filter( 'pre_site_transient_update_core', static function () { return (object) array( 'updates' => array(), 'version_checked' => wp_get_wp_version(), 'last_checked' => time() ); }, PHP_INT_MAX );
add_filter( 'pre_site_transient_update_plugins', static function () { return (object) array( 'response' => array() ); }, PHP_INT_MAX );
PHP;
		qa_setup_check( false !== file_put_contents( $mu . '/qa-offline.php', $blocker, LOCK_EX ), 'Cannot create offline guard.' );
		echo "PASS generated guarded wp-config and offline MU plugin\n";
		exit( 0 );
	}
	if ( 'install' === $phase ) { define( 'WP_INSTALLING', true ); }
	require $site . '/wp-load.php';
	qa_setup_check( '7.1.2' === $GLOBALS['wp_version'], 'Wrong WordPress runtime version.' );
	if ( 'install' === $phase ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		qa_setup_check( ! is_blog_installed(), 'WordPress already installed.' );
		$result = wp_install( 'LCDA disposable QA', 'qa-admin', 'qa@example.invalid', false, '', bin2hex( random_bytes( 24 ) ) );
		qa_setup_check( is_array( $result ) && ! empty( $result['user_id'] ) && is_blog_installed(), 'WordPress install failed.' );
		update_option( 'woocommerce_currency', 'ARS' );
		update_option( 'woocommerce_price_num_decimals', '2' );
		update_option( 'woocommerce_calc_taxes', 'no' );
		// Set this before the next bootstrap registers the Event post type's rewrite rules.
		if ( 'Browser' === ( $argv[2] ?? '' ) ) {
			update_option( 'permalink_structure', '/%postname%/' );
			update_option( 'WPLANG', 'es_AR' );
		}
		echo "PASS WordPress installed, ARS, two decimals, taxes disabled\n";
	} else {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		qa_setup_check( is_blog_installed(), 'WordPress installation missing.' );
		$woo = activate_plugin( 'woocommerce/woocommerce.php' );
		qa_setup_check( ! is_wp_error( $woo ) && is_plugin_active( 'woocommerce/woocommerce.php' ), 'WooCommerce activation failed.' );
		qa_setup_check( defined( 'WC_VERSION' ) && '11.2.0' === WC_VERSION, 'Wrong WooCommerce runtime version.' );
		global $wpdb;
		$woo_table = $wpdb->prefix . 'woocommerce_attribute_taxonomies';
		qa_setup_check( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $woo_table ) ) === $woo_table, 'WooCommerce table installation incomplete.' );
		$casa = activate_plugin( 'casa-eventos/casa-eventos.php' );
		qa_setup_check( ! is_wp_error( $casa ) && is_plugin_active( 'casa-eventos/casa-eventos.php' ), 'Casa Eventos activation failed.' );
		$storage = getenv( 'LCDA_QA_ORDER_STORAGE' );
		if ( in_array( $storage, array( 'Legacy', 'Hpos' ), true ) ) {
			update_option( 'woocommerce_custom_orders_table_enabled', 'Hpos' === $storage ? 'yes' : 'no' );
		}
		echo "PASS WooCommerce 11.2.0 and Casa Eventos activated\n";
		if ( 'Browser' === ( $argv[2] ?? '' ) ) {
			qa_setup_check( wp_get_theme( 'astra' )->exists() && wp_get_theme( 'la-casa-del-arbol' )->exists(), 'Real theme and Astra required.' );
			switch_theme( 'la-casa-del-arbol' );
		}
	}
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL setup: ' . $error->getMessage() . "\n" ); exit( 1 ); }
