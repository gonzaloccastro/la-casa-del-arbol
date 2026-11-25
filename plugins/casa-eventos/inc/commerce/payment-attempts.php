<?php
/** T4-B1 payment attempt coordination. No gateway transport or payment confirmation. */
namespace CasaEventos\Commerce;
if ( ! defined( 'ABSPATH' ) ) { exit; }

const PAYMENT_ATTEMPT_SCHEMA = 2;
const PAYMENT_ATTEMPT_SCHEMA_OPTION = 'lcda_payment_attempt_schema';

/** Implementations must return normalized results; this foundation never calls one. */
interface Payment_Gateway {
	public function initiate( array $attempt, array $payment_method );
	public function query( array $attempt );
	public function refund( array $request );
}

function payment_attempts_table() {
	global $wpdb;
	return $wpdb->prefix . 'lcda_payment_attempts';
}

function install_payment_attempts() {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'get_charset_collate' ) ) { return false; }
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = payment_attempts_table();
	$sql = "CREATE TABLE $table (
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
		dispatch_auth_hash char(64) NOT NULL DEFAULT '',
		created_gmt datetime NOT NULL,
		updated_gmt datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY attempt_key (attempt_key),
		UNIQUE KEY merchant_reference (merchant_reference),
		UNIQUE KEY active_reservation (reservation_id,active_slot),
		KEY reservation_history (reservation_id,id)
	) " . $wpdb->get_charset_collate() . ';';
	dbDelta( $sql );
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { return false; }
	$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . $table );
	if ( ! is_array( $columns ) || array_diff( array( 'id', 'event_id', 'reservation_id', 'order_id', 'attempt_key', 'merchant_reference', 'amount_minor', 'currency', 'status', 'active_slot', 'dispatch_auth_hash', 'created_gmt', 'updated_gmt' ), $columns ) ) { return false; }
	foreach ( array( 'attempt_key' => array( 'attempt_key' ), 'merchant_reference' => array( 'merchant_reference' ), 'active_reservation' => array( 'reservation_id', 'active_slot' ) ) as $name => $expected ) {
		$index = $wpdb->get_results( "SHOW INDEX FROM $table WHERE Key_name = '" . $name . "'" );
		if ( ! is_array( $index ) || count( $index ) !== count( $expected ) || (int) $index[0]->Non_unique !== 0
			|| array_map( static function ( $column ) { return $column->Column_name; }, $index ) !== $expected ) { return false; }
	}
	update_option( PAYMENT_ATTEMPT_SCHEMA_OPTION, PAYMENT_ATTEMPT_SCHEMA, false );
	return true;
}
function maybe_install_payment_attempts() {
	if ( (int) get_option( PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) !== PAYMENT_ATTEMPT_SCHEMA ) { install_payment_attempts(); }
}
add_action( 'init', __NAMESPACE__ . '\\maybe_install_payment_attempts', 5 );

/** Pure transition policy. Verified signals are reserved for the future authenticated adapter. */
function payment_attempt_next_state( $status, $signal ) {
	$transitions = array(
		'prepared' => array( 'dispatch_claimed' => 'unknown' ),
		'unknown' => array( 'ambiguous' => 'reconciliation_required', 'verified_approved' => 'approved', 'verified_declined' => 'declined' ),
		'reconciliation_required' => array( 'verified_approved' => 'approved', 'verified_declined' => 'declined' ),
		'approved' => array(), 'declined' => array(),
	);
	return $transitions[ $status ][ $signal ] ?? null;
}

/** Recovery never invents a new attempt or treats a late result as a new sale. */
function payment_attempt_recovery_action( $attempt_status, $reservation_status ) {
	if ( 'payment_pending' !== $reservation_status ) { return 'manual_incident'; }
	if ( 'prepared' === $attempt_status ) { return 'claim_same_attempt'; }
	if ( in_array( $attempt_status, array( 'unknown', 'reconciliation_required' ), true ) ) { return 'query_existing_reference'; }
	if ( in_array( $attempt_status, array( 'approved', 'declined' ), true ) ) { return 'reconcile_verified_result'; }
	return 'manual_incident';
}

/** Only identifiers and fixed codes may reach the Woo log. No payloads or exception text. */
function payment_attempt_audit( $action, $attempt_id, $event_id, $order_id ) {
	if ( ! in_array( $action, array( 'created', 'replayed', 'requires_reconciliation', 'blocked', 'invalid_evidence', 'late_approval', 'conflicting_result' ), true )
		|| ! function_exists( 'wc_get_logger' ) ) { return; }
	wc_get_logger()->info( $action, array( 'source' => 'casa-eventos-payment', 'attempt_id' => (int) $attempt_id,
		'event_id' => (int) $event_id, 'order_id' => (int) $order_id ) );
}

function payment_attempt_row( $attempt_key ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . payment_attempts_table() . ' WHERE attempt_key = %s', $attempt_key ) );
	return $wpdb->last_error ? error( 'payment_ledger', 'No se puede consultar el intento.' ) : $row;
}

function payment_attempt_result( $row, $replayed ) {
	return array( 'id' => (int) $row->id, 'event_id' => (int) $row->event_id,
		'reservation_id' => (int) $row->reservation_id, 'order_id' => (int) $row->order_id,
		'attempt_key' => (string) $row->attempt_key, 'merchant_reference' => (string) $row->merchant_reference,
		'amount_minor' => (int) $row->amount_minor, 'currency' => (string) $row->currency,
		'status' => (string) $row->status, 'replayed' => $replayed );
}

/**
 * Reserve one attempt under T2's event lock before any possible network call.
 * A lost response blocks another attempt. Neither a new key nor a replay sends money.
 */
function prepare_payment_attempt( $event_id, $reservation_id, $request_key, $secret, $attempt_key, $now = null ) {
	global $wpdb;
	$event_id = integer_value( $event_id, 1 );
	$reservation_id = integer_value( $reservation_id, 1 );
	$session_hash = checkout_session_hash( $secret );
	if ( null === $event_id || null === $reservation_id || ! $session_hash
		|| ! is_string( $attempt_key ) || ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $attempt_key ) ) {
		return error( 'payment_request', 'El intento de pago no es valido.' );
	}
	if ( ! available() || (int) get_option( PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) !== PAYMENT_ATTEMPT_SCHEMA ) {
		return error( 'payment_schema', 'Los intentos de pago no estan disponibles.' );
	}
	$owned_before = ! empty( $GLOBALS['lcda_config_locks'][ $event_id ] );
	$lock = acquire( $event_id );
	if ( is_wp_error( $lock ) ) { return $lock; }
	try {
		$reservation = reservation_owner_row( $event_id, $reservation_id, $request_key );
		if ( is_wp_error( $reservation ) ) { return $reservation; }
		if ( ! hash_equals( (string) $reservation->session_hash, $session_hash ) || ! $reservation->order_id ) {
			return error( 'payment_owner', 'El pedido no corresponde a esta compra.' );
		}
		$order = wc_get_order( (int) $reservation->order_id );
		if ( ! $order || ! checkout_order_matches( $order, $reservation, (string) $order->get_meta( '_lcda_ticket_buyer_hash' ) )
			|| 'ARS' !== $order->get_currency() || 2 !== (int) wc_get_price_decimals() ) {
			return error( 'payment_order', 'El pedido o su total requieren conciliacion.' );
		}
		$amount = ars_minor( (string) $order->get_total() );
		if ( null === $amount || $amount <= 0 || $amount !== ars_minor( (string) $order->get_meta( '_lcda_ticket_buyer_total' ) ) ) {
			return error( 'payment_amount', 'El total del pedido requiere conciliacion.' );
		}
		$existing = payment_attempt_row( $attempt_key );
		if ( is_wp_error( $existing ) ) { return $existing; }
		if ( $existing ) {
			if ( (int) $existing->event_id !== $event_id || (int) $existing->reservation_id !== $reservation_id
				|| (int) $existing->order_id !== (int) $order->get_id() || (int) $existing->amount_minor !== $amount
				|| 'ARS' !== $existing->currency ) { return error( 'payment_conflict', 'La clave ya pertenece a otro intento.' ); }
			payment_attempt_audit( 'replayed', $existing->id, $event_id, $order->get_id() );
			return payment_attempt_result( $existing, true );
		}
		$active = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . payment_attempts_table() . ' WHERE reservation_id = %d AND active_slot = 1 LIMIT 1', $reservation_id ) );
		if ( $wpdb->last_error || null !== $active ) { return error( 'payment_pending', 'Otro intento requiere conciliacion.' ); }
		if ( 'checkout_active' !== $reservation->status ) { return error( 'payment_pending', 'La reserva no admite otro intento.' ); }
		$reference = 'LCDA-' . strtoupper( bin2hex( random_bytes( 16 ) ) );
		$timestamp = gmdate( 'Y-m-d H:i:s' );
		$inserted = $wpdb->query( $wpdb->prepare(
			'INSERT INTO ' . payment_attempts_table() . ' (event_id,reservation_id,order_id,attempt_key,merchant_reference,amount_minor,currency,status,active_slot,created_gmt,updated_gmt) '
			. 'SELECT %d,%d,%d,%s,%s,%d,%s,%s,1,%s,%s WHERE IS_USED_LOCK(%s) = CONNECTION_ID()',
			$event_id, $reservation_id, (int) $order->get_id(), $attempt_key, $reference, $amount, 'ARS', 'prepared', $timestamp, $timestamp, lock_name( $event_id )
		) );
		if ( 1 !== $inserted ) { return error( 'payment_uncertain', 'El intento requiere conciliacion.' ); }
		$hold = retain_gateway_handoff_reservation( $event_id, $reservation_id, $request_key, $secret, $attempt_key, $now );
		if ( is_wp_error( $hold ) ) {
			payment_attempt_audit( 'requires_reconciliation', 0, $event_id, $order->get_id() );
			return error( 'payment_uncertain', 'El intento y la reserva requieren conciliacion.' );
		}
		$row = payment_attempt_row( $attempt_key );
		if ( is_wp_error( $row ) || ! $row ) { return error( 'payment_uncertain', 'El intento requiere conciliacion.' ); }
		payment_attempt_audit( 'created', $row->id, $event_id, $order->get_id() );
		return payment_attempt_result( $row, false );
	} catch ( \Throwable $exception ) {
		return error( 'payment_uncertain', 'El intento requiere conciliacion.' );
	} finally { if ( ! $owned_before ) { release( $event_id ); } }
}

/** Durable dispatch fence. Claiming is not a network request; a lost claim response is unknown. */
function claim_payment_attempt_dispatch( $event_id, $reservation_id, $attempt_key ) {
	global $wpdb;
	$event_id = integer_value( $event_id, 1 );
	$reservation_id = integer_value( $reservation_id, 1 );
	if ( null === $event_id || null === $reservation_id || ! is_string( $attempt_key ) ) {
		return error( 'payment_request', 'El intento no es valido.' );
	}
	$owned_before = ! empty( $GLOBALS['lcda_config_locks'][ $event_id ] );
	$lock = acquire( $event_id );
	if ( is_wp_error( $lock ) ) { return $lock; }
	try {
		$row = payment_attempt_row( $attempt_key );
		$reservation = reservation_by_id( $event_id, $reservation_id );
		if ( is_wp_error( $row ) || is_wp_error( $reservation ) || ! $row || ! $reservation
			|| (int) $row->event_id !== $event_id || (int) $row->reservation_id !== $reservation_id
			|| (int) $row->order_id !== (int) $reservation->order_id
			|| 'payment_pending' !== $reservation->status
			|| ! hash_equals( (string) $reservation->attempt_hash, hash( 'sha256', $attempt_key ) )
			|| 'prepared' !== $row->status ) {
			return error( 'payment_pending', 'El intento requiere conciliacion antes de otro envio.' );
		}
		$allowed = reservation_payment_send_check( $reservation, time() );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$order = wc_get_order( (int) $row->order_id );
		if ( ! $order || ! checkout_order_matches( $order, $reservation, (string) $order->get_meta( '_lcda_ticket_buyer_hash' ) )
			|| 'ARS' !== $order->get_currency() || 2 !== (int) wc_get_price_decimals()
			|| ars_minor( (string) $order->get_total() ) !== (int) $row->amount_minor ) {
			return error( 'payment_amount', 'El pedido cambio y no puede enviarse a cobro.' );
		}
		$dispatch_secret = bin2hex( random_bytes( 32 ) );
		$updated = $wpdb->query( $wpdb->prepare(
			'UPDATE ' . payment_attempts_table() . " SET status = 'unknown', dispatch_auth_hash = %s, updated_gmt = %s WHERE id = %d AND status = 'prepared' AND active_slot = 1 AND dispatch_auth_hash = '' AND IS_USED_LOCK(%s) = CONNECTION_ID()",
			hash( 'sha256', $dispatch_secret ), gmdate( 'Y-m-d H:i:s' ), (int) $row->id, lock_name( $event_id )
		) );
		if ( 1 !== $updated ) { return error( 'payment_uncertain', 'El envio requiere conciliacion.' ); }
		$row->status = 'unknown';
		return array_merge( payment_attempt_result( $row, false ), array( 'dispatch_secret' => $dispatch_secret ) );
	} catch ( \Throwable $exception ) { return error( 'payment_uncertain', 'El envio requiere conciliacion.' ); }
	finally { if ( ! $owned_before ) { release( $event_id ); } }
}

/** One durable consumption before HTTP. A lost response is never retried. */
function consume_payment_dispatch( array $attempt, $dispatch_secret ) {
	global $wpdb;
	if ( ! is_string( $dispatch_secret ) || ! preg_match( '/^[a-f0-9]{64}$/D', $dispatch_secret )
		|| ! is_int( $attempt['id'] ?? null ) || ! is_int( $attempt['event_id'] ?? null )
		|| ! is_string( $attempt['attempt_key'] ?? null ) || ! is_string( $attempt['merchant_reference'] ?? null )
		|| ! is_int( $attempt['reservation_id'] ?? null ) || ! is_int( $attempt['order_id'] ?? null )
		|| ! is_int( $attempt['amount_minor'] ?? null ) || 'ARS' !== ( $attempt['currency'] ?? null ) ) { return false; }
	$updated = $wpdb->query( $wpdb->prepare(
		'UPDATE ' . payment_attempts_table() . " SET dispatch_auth_hash = '', updated_gmt = %s WHERE id = %d AND event_id = %d AND reservation_id = %d AND order_id = %d AND attempt_key = %s AND merchant_reference = %s AND amount_minor = %d AND currency = 'ARS' AND status = 'unknown' AND active_slot = 1 AND dispatch_auth_hash = %s",
		gmdate( 'Y-m-d H:i:s' ), $attempt['id'], $attempt['event_id'], $attempt['reservation_id'], $attempt['order_id'],
		$attempt['attempt_key'], $attempt['merchant_reference'], $attempt['amount_minor'], hash( 'sha256', $dispatch_secret )
	) );
	return 1 === $updated;
}

/** Ambiguous transport can only escalate uncertainty; it never releases the T2 hold. */
function mark_payment_attempt_reconciliation_required( $event_id, $attempt_key ) {
	global $wpdb;
	$event_id = integer_value( $event_id, 1 );
	if ( null === $event_id || ! is_string( $attempt_key ) ) { return error( 'payment_request', 'El intento no es valido.' ); }
	$owned_before = ! empty( $GLOBALS['lcda_config_locks'][ $event_id ] );
	$lock = acquire( $event_id );
	if ( is_wp_error( $lock ) ) { return $lock; }
	try {
		$row = payment_attempt_row( $attempt_key );
		if ( is_wp_error( $row ) || ! $row || (int) $row->event_id !== $event_id ) {
			return error( 'payment_request', 'El intento no existe.' );
		}
		if ( 'reconciliation_required' === $row->status ) { return payment_attempt_result( $row, true ); }
		if ( 'unknown' !== $row->status ) { return error( 'payment_pending', 'El intento no admite esta transicion.' ); }
		$updated = $wpdb->query( $wpdb->prepare(
			'UPDATE ' . payment_attempts_table() . " SET status = 'reconciliation_required', dispatch_auth_hash = '', updated_gmt = %s WHERE id = %d AND status = 'unknown' AND active_slot = 1 AND IS_USED_LOCK(%s) = CONNECTION_ID()",
			gmdate( 'Y-m-d H:i:s' ), (int) $row->id, lock_name( $event_id )
		) );
		if ( 1 !== $updated ) { return error( 'payment_uncertain', 'El intento requiere conciliacion.' ); }
		$row->status = 'reconciliation_required';
		payment_attempt_audit( 'requires_reconciliation', $row->id, $event_id, $row->order_id );
		return payment_attempt_result( $row, false );
	} catch ( \Throwable $exception ) { return error( 'payment_uncertain', 'El intento requiere conciliacion.' ); }
	finally { if ( ! $owned_before ) { release( $event_id ); } }
}
