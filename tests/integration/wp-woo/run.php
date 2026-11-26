<?php
/** Real WordPress/WooCommerce and Casa Eventos dbDelta schema tests. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$site = getenv( 'LCDA_QA_ROOT' ) . '/site/wordpress';
require $site . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

function qa_check( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo "PASS $message\n";
}
function qa_table_shape( $table, $expected_columns ) {
	global $wpdb;
	$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
	qa_check( 'InnoDB' === $engine, 'payment attempt table uses InnoDB' );
	$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . $table );
	qa_check( ! array_diff( $expected_columns, $columns ), 'required columns present' );
	$indexes = $wpdb->get_results( 'SHOW INDEX FROM ' . $table, ARRAY_A );
	$by_name = array();
	foreach ( $indexes as $row ) { $by_name[ $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = $row; }
	foreach ( array( 'attempt_key' => array( 'attempt_key' ), 'merchant_reference' => array( 'merchant_reference' ),
		'active_reservation' => array( 'reservation_id', 'active_slot' ) ) as $name => $expected ) {
		$rows = $by_name[ $name ] ?? array(); ksort( $rows );
		qa_check( count( $rows ) === count( $expected ) && array_column( $rows, 'Column_name' ) === $expected
			&& ! array_filter( array_column( $rows, 'Non_unique' ) ), 'unique index ' . $name );
	}
}
function qa_order_ids() {
	return array_map( static function ( $order ) { return (int) $order->get_id(); }, wc_get_orders( array( 'limit' => -1, 'return' => 'objects' ) ) );
}
function qa_order_snapshot( $order_id ) {
	$order = wc_get_order( $order_id );
	return array( $order->get_id(), $order->get_status(), $order->get_currency(), $order->get_total(),
		$order->get_created_via(), $order->get_meta( '_lcda_qa_schema_marker' ), count( $order->get_items() ) );
}

try {
	global $wpdb;
	qa_check( '7.1.2' === $GLOBALS['wp_version'] && defined( 'WC_VERSION' ) && '11.2.0' === WC_VERSION, 'pinned WordPress and WooCommerce loaded' );
	qa_check( is_plugin_active( 'casa-eventos/casa-eventos.php' ) && did_action( 'init' ) > 0, 'Casa Eventos init migration hook executed' );
	qa_check( WP_HTTP_BLOCK_EXTERNAL && DISABLE_WP_CRON && AUTOMATIC_UPDATER_DISABLED
		&& has_filter( 'pre_http_request' ) && has_filter( 'pre_wp_mail' ) && has_filter( 'pre_schedule_event' ), 'offline guards loaded before plugin actions' );
	$http_block = apply_filters( 'pre_http_request', false, array(), 'https://example.invalid/' );
	qa_check( is_wp_error( $http_block ) && 'lcda_qa_http_blocked' === $http_block->get_error_code(), 'outgoing HTTP denied before transport' );
	qa_check( true === apply_filters( 'pre_wp_mail', null, array( 'to' => 'qa@example.invalid' ) ), 'mail intercepted before transport' );
	qa_check( false === apply_filters( 'pre_schedule_event', null, null, false ), 'WordPress cron scheduling denied' );
	qa_check( ! \CasaEventos\Commerce\checkout_enabled(), 'public checkout remains closed' );
	$table = \CasaEventos\Commerce\payment_attempts_table();
	qa_check( (int) get_option( \CasaEventos\Commerce\PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) === 2, 'fresh init recorded schema v2' );
	$required = array( 'id', 'event_id', 'reservation_id', 'order_id', 'attempt_key', 'merchant_reference',
		'amount_minor', 'currency', 'status', 'active_slot', 'dispatch_auth_hash', 'created_gmt', 'updated_gmt' );
	qa_table_shape( $table, $required );
	qa_check( \CasaEventos\Commerce\install_payment_attempts(), 'explicit fresh installer is idempotent' );
	$order = new WC_Order();
	$order->set_status( 'pending' ); $order->set_currency( 'ARS' ); $order->set_created_via( 'lcda-schema-qa' );
	$order->set_total( '123.45' ); $order->update_meta_data( '_lcda_qa_schema_marker', 'preserve' );
	qa_check( $order->save() > 0, 'WooCommerce fixture order saved through CRUD' );
	$order_id = $order->get_id();
	$reservation_table = \CasaEventos\Commerce\reservation_table();
	qa_check( 1 === $wpdb->insert( $reservation_table, array( 'event_id' => 77,
		'request_hash' => hash( 'sha256', 'qa-reservation' ), 'session_hash' => '',
		'payload_hash' => hash( 'sha256', 'qa-payload' ), 'quantities' => '{"1":1}', 'snapshot' => '{}',
		'status' => 'checkout_active', 'created_at' => time(), 'expires_at' => time() + 1200,
		'attempt_hash' => '', 'order_id' => $order_id ) ), 'reservation fixture saved' );
	$reservation_id = (int) $wpdb->insert_id;
	$order_ids = qa_order_ids();
	$order_before = qa_order_snapshot( $order_id );
	$reservation_before = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $reservation_table . ' WHERE id = %d', $reservation_id ), ARRAY_A );

	// Exact v1 table definition from commit 0d35557, payment-attempts.php.
	$wpdb->query( 'DROP TABLE ' . $table );
	$v1 = "CREATE TABLE $table (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		event_id bigint(20) unsigned NOT NULL,
		reservation_id bigint(20) unsigned NOT NULL,
		order_id bigint(20) unsigned NOT NULL,
		attempt_key char(36) NOT NULL,
		merchant_reference char(37) NOT NULL,
		amount_minor bigint(20) unsigned NOT NULL,
		currency char(3) NOT NULL,
		status varchar(32) NOT NULL,
		active_slot tinyint(1) unsigned DEFAULT NULL,
		created_gmt datetime NOT NULL,
		updated_gmt datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY attempt_key (attempt_key),
		UNIQUE KEY merchant_reference (merchant_reference),
		UNIQUE KEY active_reservation (reservation_id,active_slot),
		KEY reservation_history (reservation_id,id)
	) " . $wpdb->get_charset_collate();
	qa_check( false !== $wpdb->query( $v1 ), 'historical v1 fixture created' );
	update_option( \CasaEventos\Commerce\PAYMENT_ATTEMPT_SCHEMA_OPTION, 1, false );
	$fixtures = array(
		array( 11, 101, 201, '11111111-1111-1111-1111-111111111111', 'LCDA-11111111111111111111111111111111', 12345, 'prepared', 1 ),
		array( 11, 101, 201, '22222222-2222-2222-2222-222222222222', 'LCDA-22222222222222222222222222222222', 12345, 'declined', null ),
		array( 12, 102, 202, '33333333-3333-3333-3333-333333333333', 'LCDA-33333333333333333333333333333333', 98765, 'approved', null ),
	);
	foreach ( $fixtures as $f ) {
		$wpdb->insert( $table, array( 'event_id' => $f[0], 'reservation_id' => $f[1], 'order_id' => $f[2],
			'attempt_key' => $f[3], 'merchant_reference' => $f[4], 'amount_minor' => $f[5], 'currency' => 'ARS',
			'status' => $f[6], 'active_slot' => $f[7], 'created_gmt' => '2026-01-02 03:04:05', 'updated_gmt' => '2026-01-02 03:04:05' ) );
		qa_check( 1 === $wpdb->rows_affected, 'historical attempt inserted' );
	}
	$before = $wpdb->get_results( 'SELECT * FROM ' . $table . ' ORDER BY id', ARRAY_A );
	qa_check( 3 === count( $before ) && ! array_key_exists( 'dispatch_auth_hash', $before[0] ), 'v1 rows and columns confirmed' );
	qa_check( \CasaEventos\Commerce\install_payment_attempts(), 'real production dbDelta migrated v1 to v2' );
	qa_check( 2 === (int) get_option( \CasaEventos\Commerce\PAYMENT_ATTEMPT_SCHEMA_OPTION ), 'version option advanced after verification' );
	qa_table_shape( $table, $required );
	$after = $wpdb->get_results( 'SELECT * FROM ' . $table . ' ORDER BY id', ARRAY_A );
	qa_check( count( $after ) === count( $before ), 'all historical attempts retained' );
	foreach ( $after as $index => $row ) {
		qa_check( '' === $row['dispatch_auth_hash'], 'new dispatch hash initialized empty for historical row ' . $index );
		unset( $row['dispatch_auth_hash'] );
		qa_check( $row === $before[ $index ], 'historical financial identity and state preserved for row ' . $index );
	}
	qa_check( \CasaEventos\Commerce\install_payment_attempts(), 'repeated migration succeeds' );
	qa_check( $after === $wpdb->get_results( 'SELECT * FROM ' . $table . ' ORDER BY id', ARRAY_A ), 'repeated migration changes no rows' );
	qa_check( $order_ids === qa_order_ids() && $order_before === qa_order_snapshot( $order_id )
		&& $reservation_before === $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $reservation_table . ' WHERE id = %d', $reservation_id ), ARRAY_A ), 'migration preserved Woo order and reservation' );

	// Controlled failure: a v1-shaped read-only view cannot accept dbDelta ALTER.
	$backup = $wpdb->prefix . 'lcda_attempts_failure_backup';
	qa_check( false !== $wpdb->query( 'RENAME TABLE ' . $table . ' TO ' . $backup ), 'migration data backed up inside disposable DB' );
	$view_cols = implode( ',', array_keys( $before[0] ) );
	qa_check( false !== $wpdb->query( 'CREATE VIEW ' . $table . ' AS SELECT ' . $view_cols . ' FROM ' . $backup ), 'nonalterable v1 view failure fixture created' );
	update_option( \CasaEventos\Commerce\PAYMENT_ATTEMPT_SCHEMA_OPTION, 1, false );
	$wpdb->suppress_errors( true );
	$failed = \CasaEventos\Commerce\install_payment_attempts();
	$wpdb->suppress_errors( false );
	qa_check( false === $failed, 'controlled dbDelta migration failure detected' );
	qa_check( 1 === (int) get_option( \CasaEventos\Commerce\PAYMENT_ATTEMPT_SCHEMA_OPTION ), 'failed migration did not advance version option' );
	$attempt = \CasaEventos\Commerce\prepare_payment_attempt( 11, 101,
		'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', str_repeat( 'a', 64 ), 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb' );
	qa_check( is_wp_error( $attempt ) && 'casa_tickets_payment_schema' === $attempt->get_error_code(), 'incomplete schema fails payment preparation closed' );
	qa_check( $order_ids === qa_order_ids() && $order_before === qa_order_snapshot( $order_id )
		&& $reservation_before === $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $reservation_table . ' WHERE id = %d', $reservation_id ), ARRAY_A ), 'failed migration preserved Woo order and reservation' );
	echo "WordPress/WooCommerce schema suite passed.\n";
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL schema: ' . $error->getMessage() . "\n" ); exit( 1 ); }
