<?php
/** Offline admin boundary and bounded query checks. No provider network or WordPress runtime. */
use CasaEventos\Admin as PaymentAdmin;

require_once dirname( __DIR__ ) . '/inc/admin/payment-operations.php';
t_group( 'Payment operations admin' );

$old_cap = $GLOBALS['t_caps']['manage_options'] ?? false;
$GLOBALS['t_caps']['manage_options'] = false;
t_eq( 'forbidden', PaymentAdmin\payment_operations_manual_action( array(), 'POST' ), 'staff cannot verify payment' );
try { PaymentAdmin\payment_operations_render(); t_ok( false, 'staff screen denied' ); }
catch ( RuntimeException $exception ) { t_ok( str_contains( $exception->getMessage(), 'No tenés permiso' ), 'staff screen denied' ); }
$GLOBALS['t_caps']['manage_options'] = true;
t_eq( 'method', PaymentAdmin\payment_operations_manual_action( array(), 'GET' ), 'verification requires POST' );
t_eq( 'nonce', PaymentAdmin\payment_operations_manual_action( array( 'attempt_id' => '1' ), 'POST' ), 'missing nonce denied' );
t_eq( 'nonce', PaymentAdmin\payment_operations_manual_action( array( 'attempt_id' => '1', '_wpnonce' => 'invalid' ), 'POST' ), 'invalid nonce denied' );
t_eq( 'nonce', PaymentAdmin\payment_operations_manual_action( array( 'attempt_id' => '1 OR 1=1', '_wpnonce' => 'invalid' ), 'POST' ), 'forged ID denied' );
t_eq( array( 'all', 'all', 1 ), PaymentAdmin\payment_operations_filters( array( 'status' => array( 'approved' ), 'recovery' => '<script>', 'paged' => '-4' ) ), 'filters reject invalid values' );
t_eq( array( 'approved', 'manual_intervention', 3 ), PaymentAdmin\payment_operations_filters( array( 'status' => 'approved', 'recovery' => 'manual_intervention', 'paged' => '3' ) ), 'filters preserve allowlisted values' );
t_eq( 0, PaymentAdmin\payment_operations_id( (string) PHP_INT_MAX . '9' ), 'oversized ID denied' );
t_ok( ! str_contains( PaymentAdmin\payment_operations_text( '<script>secret</script>' ), '<script>' ), 'untrusted text escaped' );
t_eq( 'Código no reconocido', PaymentAdmin\payment_operations_code( 'provider_secret-key' ), 'unknown diagnostic is redacted' );
t_eq( '92.233.720.368.547.758,00 ARS', PaymentAdmin\payment_operations_amount( (object) array( 'amount_minor' => PHP_INT_MAX - 7, 'currency' => 'ARS' ) ), 'large persisted amount formats without float loss' );
t_eq( 'Cupo retenido por pago pendiente', PaymentAdmin\payment_operations_capacity( (object) array( 'status' => 'payment_pending' ), true ), 'uncertain reservation shows retained capacity' );
t_eq( 'Relación inconsistente; revisar', PaymentAdmin\payment_operations_capacity( null, false ), 'missing relationship is highlighted' );

class T4_Operations_Db {
	public $prefix = 'unit_';
	public $last_error = '';
	public $queries = array();
	public function prepare( $sql, ...$args ) {
		foreach ( $args as $arg ) { $sql = preg_replace( '/%[ds]/', is_int( $arg ) ? (string) $arg : "'" . str_replace( "'", "''", $arg ) . "'", $sql, 1 ); }
		return $sql;
	}
	public function get_var( $sql ) { $this->queries[] = $sql; return 51; }
	public function get_results( $sql ) { $this->queries[] = $sql; return array(); }
	public function get_row( $sql ) {
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'SELECT a.id' ) ) { return (object) array( 'id' => 3, 'event_id' => 4,
			'reservation_id' => 8, 'order_id' => 17, 'merchant_reference' => '<script>secret</script>',
			'amount_minor' => 1200, 'currency' => 'ARS', 'status' => 'approved', 'created_gmt' => '2026-11-30 00:00:00',
			'updated_gmt' => '2026-11-30 00:00:00', 'recovery_status' => 'settled', 'recovery_attempts' => 1,
			'due_at' => 0, 'lease_until' => 0, 'last_code' => 'secret-provider-payload' ); }
		return (object) array( 'id' => 8, 'event_id' => 4, 'order_id' => 17, 'status' => 'payment_pending' );
	}
}
$old_db = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = new T4_Operations_Db();
$list = PaymentAdmin\payment_operations_list( 'approved', 'pending', 3 );
t_eq( 51, $list[1], 'filtered list returns total' );
t_ok( str_contains( $GLOBALS['wpdb']->queries[0], "a.status = 'approved'" ) && str_contains( $GLOBALS['wpdb']->queries[0], "r.status = 'pending'" ), 'count applies both filters' );
t_ok( str_contains( $GLOBALS['wpdb']->queries[1], 'ORDER BY a.id DESC LIMIT 25 OFFSET 50' ), 'pagination happens in SQL' );
t_ok( ! str_contains( $GLOBALS['wpdb']->queries[1], 'attempt_key' ) && ! str_contains( $GLOBALS['wpdb']->queries[1], 'dispatch_auth_hash' ), 'list does not select payment secrets' );
$relationship = PaymentAdmin\payment_operations_relation( (object) array( 'reservation_id' => 8, 'event_id' => 4, 'order_id' => 17 ) );
t_eq( 'payment_pending', $relationship[0]->status, 'reservation is read from its own ledger' );
t_ok( $relationship[2] === $GLOBALS['t10_order'], 'order is loaded through Woo CRUD abstraction' );
t_ok( str_contains( $GLOBALS['wpdb']->queries[2], 'WHERE id = 8 AND event_id = 4 LIMIT 1' ), 'relationship query binds reservation and event' );
ob_start();
PaymentAdmin\payment_operations_render_detail( 3 );
$html = ob_get_clean();
t_ok( str_contains( $html, '&lt;script&gt;secret&lt;/script&gt;' ) && ! str_contains( $html, '<script>' ), 'detail escapes persisted reference' );
t_ok( ! str_contains( $html, 'secret-provider-payload' ) && str_contains( $html, 'Código no reconocido' ), 'detail redacts unknown operational code' );
$GLOBALS['wpdb'] = $old_db;
$GLOBALS['t_caps']['manage_options'] = $old_cap;
