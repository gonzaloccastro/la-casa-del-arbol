<?php
/** B2.3B-3: bounded, read-only provider recovery for persisted uncertain attempts. */
namespace CasaEventos\Commerce;
if ( ! defined( 'ABSPATH' ) ) { exit; }

const PAYMENT_RECOVERY_SCHEMA = 1;
const PAYMENT_RECOVERY_OPTION = 'lcda_payment_recovery_schema';
const PAYMENT_RECOVERY_HOOK = 'casa_eventos/recover_payment';
const PAYMENT_RECOVERY_MAX_ATTEMPTS = 6;
const PAYMENT_RECOVERY_LEASE = 600;

function payment_recovery_table() { global $wpdb; return $wpdb->prefix . 'lcda_payment_recovery'; }

function install_payment_recovery() {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! method_exists( $wpdb, 'get_charset_collate' ) ) { return false; }
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = payment_recovery_table();
	dbDelta( "CREATE TABLE $table (
		attempt_id bigint(20) unsigned NOT NULL,
		status varchar(24) NOT NULL DEFAULT 'pending',
		attempts smallint(5) unsigned NOT NULL DEFAULT 0,
		due_at bigint(20) unsigned NOT NULL DEFAULT 0,
		lease_until bigint(20) unsigned NOT NULL DEFAULT 0,
		last_code varchar(40) NOT NULL DEFAULT '',
		updated_gmt datetime NOT NULL,
		PRIMARY KEY  (attempt_id),
		KEY status_due (status,due_at)
	) " . $wpdb->get_charset_collate() . ';' );
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { return false; }
	$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . $table );
	if ( ! is_array( $columns ) || array_diff( array( 'attempt_id', 'status', 'attempts', 'due_at', 'lease_until', 'last_code', 'updated_gmt' ), $columns ) ) { return false; }
	$primary = $wpdb->get_results( "SHOW INDEX FROM $table WHERE Key_name = 'PRIMARY'" );
	if ( ! is_array( $primary ) || 1 !== count( $primary ) || 'attempt_id' !== $primary[0]->Column_name
		|| 0 !== (int) $primary[0]->Non_unique ) { return false; }
	update_option( PAYMENT_RECOVERY_OPTION, PAYMENT_RECOVERY_SCHEMA, false );
	return true;
}

function payment_recovery_interval( $schedules ) {
	$schedules['lcda_payment_recovery_5m'] = array( 'interval' => 300, 'display' => 'LCDA payment recovery' );
	return $schedules;
}
add_filter( 'cron_schedules', __NAMESPACE__ . '\\payment_recovery_interval' );

/** Cron is only a wake-up; the database is the durable queue and repairs missed wakes. */
function maybe_schedule_payment_recovery() {
	if ( (int) get_option( PAYMENT_RECOVERY_OPTION, 0 ) !== PAYMENT_RECOVERY_SCHEMA ) { install_payment_recovery(); }
	if ( (int) get_option( PAYMENT_RECOVERY_OPTION, 0 ) !== PAYMENT_RECOVERY_SCHEMA
		|| wp_next_scheduled( PAYMENT_RECOVERY_HOOK ) ) { return; }
	wp_schedule_event( time() + 60, 'lcda_payment_recovery_5m', PAYMENT_RECOVERY_HOOK );
}
add_action( 'init', __NAMESPACE__ . '\\maybe_schedule_payment_recovery', 6 );

/** Exponential delay caps at one hour. Exhaustion leaves the financial hold intact. */
function payment_recovery_next( $attempts, $now ) {
	return (int) $now + min( 3600, 60 * ( 2 ** max( 0, (int) $attempts - 1 ) ) );
}

/** Missing configuration is visible but does not spend a provider retry. */
function payment_recovery_unconfigured( $row, $now ) {
	global $wpdb;
	$table = payment_recovery_table();
	$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $table (attempt_id,status,attempts,due_at,lease_until,last_code,updated_gmt) VALUES (%d,'pending',0,0,0,'',%s)",
		(int) $row->id, gmdate( 'Y-m-d H:i:s', $now ) ) );
	if ( $wpdb->last_error ) { return; }
	$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'pending', due_at = %d, last_code = 'unconfigured', updated_gmt = %s
		WHERE attempt_id = %d AND status IN ('pending','running') AND lease_until <= %d AND due_at <= %d",
		$now + 300, gmdate( 'Y-m-d H:i:s', $now ), (int) $row->id, $now, $now ) );
}

/** One candidate per invocation bounds cron work and HTTP calls. */
function payment_recovery_candidate( $now ) {
	global $wpdb;
	$attempts = payment_attempts_table();
	$recovery = payment_recovery_table();
	$row = $wpdb->get_row( $wpdb->prepare(
		"SELECT a.id,a.event_id,a.order_id,a.attempt_key,r.attempts,r.status AS recovery_status
		FROM $attempts a LEFT JOIN $recovery r ON r.attempt_id = a.id
		WHERE a.status IN ('unknown','reconciliation_required') AND a.active_slot = 1
		AND (r.attempt_id IS NULL OR (r.status IN ('pending','running') AND r.due_at <= %d AND r.lease_until <= %d))
		AND a.updated_gmt <= %s
		ORDER BY a.id LIMIT 1", $now, $now, gmdate( 'Y-m-d H:i:s', $now - 60 )
	) );
	return $wpdb->last_error ? null : $row;
}

/** Repair a crash after financial settlement but before recording worker completion. */
function payment_recovery_repair_terminal( $now ) {
	global $wpdb;
	$table = payment_recovery_table();
	$attempts = payment_attempts_table();
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT r.attempt_id,r.status AS recovery_status,r.lease_until,a.status FROM $table r
		JOIN $attempts a ON a.id = r.attempt_id WHERE r.status IN ('running','pending','manual_intervention')
		AND r.lease_until <= %d AND ((a.status IN ('approved','declined') AND r.status <> 'settled')
		OR (a.status = 'manual_resolution' AND r.status <> 'manual_intervention'))
		ORDER BY r.attempt_id LIMIT 1", $now ) );
	if ( $wpdb->last_error || ! $row ) { return false; }
	$manual = 'manual_resolution' === $row->status;
	$target = $manual ? 'manual_intervention' : 'settled';
	$code = $manual ? 'payment_manual' : $row->status;
	return 1 === $wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, due_at = 0, lease_until = 0,
		last_code = %s, updated_gmt = %s WHERE attempt_id = %d AND status = %s AND lease_until = %d
		AND EXISTS (SELECT 1 FROM $attempts a WHERE a.id = $table.attempt_id AND a.status = %s)",
		$target, $code, gmdate( 'Y-m-d H:i:s', $now ), (int) $row->attempt_id,
		$row->recovery_status, (int) $row->lease_until, $row->status ) );
}

/** Atomic claim prevents two PHP workers from querying or settling the same attempt. */
function payment_recovery_claim( $row, $now ) {
	global $wpdb;
	$table = payment_recovery_table();
	$attempts = payment_attempts_table();
	$wpdb->query( $wpdb->prepare(
		"INSERT IGNORE INTO $table (attempt_id,status,attempts,due_at,lease_until,last_code,updated_gmt) VALUES (%d,'pending',0,0,0,'',%s)",
		(int) $row->id, gmdate( 'Y-m-d H:i:s', $now )
	) );
	if ( $wpdb->last_error ) { return false; }
	return 1 === $wpdb->query( $wpdb->prepare(
		"UPDATE $table SET status = 'running', attempts = attempts + 1, due_at = 0, lease_until = %d, updated_gmt = %s
		WHERE attempt_id = %d AND status IN ('pending','running') AND due_at <= %d AND lease_until <= %d
		AND attempts < %d AND EXISTS (SELECT 1 FROM $attempts a WHERE a.id = $table.attempt_id
		AND a.status IN ('unknown','reconciliation_required') AND a.active_slot = 1)",
		$now + PAYMENT_RECOVERY_LEASE, gmdate( 'Y-m-d H:i:s', $now ), (int) $row->id,
		$now, $now, PAYMENT_RECOVERY_MAX_ATTEMPTS
	) );
}

/** State changes are conditional on our lease, so a stale worker cannot overwrite another. */
function payment_recovery_finish( $id, $lease, $status, $due, $code, $now ) {
	global $wpdb;
	if ( ! in_array( $status, array( 'pending', 'settled', 'manual_intervention' ), true ) ) { return false; }
	$allowed = array( 'approved', 'declined', 'unknown', 'payment_uncertain', 'payment_evidence',
		'payment_mismatch', 'payment_manual', 'payment_schema', 'payment_ledger', 'busy', 'exception', 'exhausted' );
	if ( ! in_array( $code, $allowed, true )
		&& ! ( is_string( $code ) && str_starts_with( $code, 'provider_' )
			&& in_array( substr( $code, 9 ), PAYWAY_LOOKUP_ERROR_CODES, true ) ) ) { $code = 'exception'; }
	$table = payment_recovery_table();
	return 1 === $wpdb->query( $wpdb->prepare(
		"UPDATE $table SET status = %s, due_at = %d, lease_until = 0, last_code = %s, updated_gmt = %s
		WHERE attempt_id = %d AND status = 'running' AND lease_until = %d",
		$status, $due, $code, gmdate( 'Y-m-d H:i:s', $now ), $id, $lease
	) );
}

function payment_recovery_manual_note( $order_id, $code ) {
	try {
		$order = wc_get_order( (int) $order_id );
		if ( $order && method_exists( $order, 'add_order_note' ) ) {
			$order->add_order_note( 'LCDA payment recovery: manual intervention (' . $code . ')' );
		}
	} catch ( \Throwable $exception ) { /* Recovery state remains durable even if Woo notes fail. */ }
}

/** Verify one persisted uncertain attempt through the same lease and GET reconciliation as cron. */
function verify_payment_attempt_manually( $id, $gateway = null, $now = null ) {
	global $wpdb;
	$now = null === $now ? time() : (int) $now;
	if ( ! available() || (int) get_option( PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) !== PAYMENT_ATTEMPT_SCHEMA
		|| (int) get_option( PAYMENT_RECOVERY_OPTION, 0 ) !== PAYMENT_RECOVERY_SCHEMA
		|| ! is_int( $id ) || $id < 1 ) { return 'unavailable'; }
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT a.id,a.event_id,a.order_id,a.attempt_key,r.attempts FROM ' . payment_attempts_table()
		. ' a LEFT JOIN ' . payment_recovery_table() . ' r ON r.attempt_id = a.id'
		. " WHERE a.id = %d AND a.status IN ('unknown','reconciliation_required') AND a.active_slot = 1 LIMIT 1", $id ) );
	if ( $wpdb->last_error || ! $row ) { return 'ineligible'; }
	if ( null === $gateway ) {
		try {
			$merchant = getenv( 'LCDA_PAYWAY_SANDBOX_MERCHANT_ID' );
			$site = getenv( 'LCDA_PAYWAY_SANDBOX_SITE_ID' );
			$gateway = new Payway_Gateway( array( 'merchant_id' => $merchant, 'site_id' => $site ),
				Payway_Sandbox_Transport::from_environment( $merchant, $site ) );
		} catch ( \Throwable $exception ) { return 'unconfigured'; }
	}
	if ( ! $gateway instanceof Trusted_Payment_Gateway ) { return 'unavailable'; }
	// The durable claim rejects an active lease, a future retry and exhausted jobs.
	if ( ! payment_recovery_claim( $row, $now ) ) { return 'busy'; }
	return payment_recovery_process_claim( $row, $gateway, $now );
}

/** Shared post-claim work; both entry points consume the same recovery lease. */
function payment_recovery_process_claim( $row, Trusted_Payment_Gateway $gateway, $now ) {
	$lease = $now + PAYMENT_RECOVERY_LEASE;
	try { $result = reconcile_payment_attempt( (int) $row->event_id, (string) $row->attempt_key, $gateway ); }
	catch ( \Throwable $exception ) { $result = error( 'payment_uncertain', 'La conciliacion requiere reintento.' ); }
	$current = payment_attempt_row( (string) $row->attempt_key );
	$code = is_wp_error( $result ) ? $result->get_error_code() : ( $result['status'] ?? 'exception' );
	if ( is_string( $code ) && str_starts_with( $code, 'casa_tickets_' ) ) { $code = substr( $code, 13 ); }
	if ( 'payment_evidence' === $code && $gateway instanceof Payway_Gateway ) {
		$provider_code = $gateway->last_lookup_error_code();
		if ( $provider_code ) { $code = 'provider_' . $provider_code; }
	}
	if ( ! is_wp_error( $current ) && $current && in_array( $current->status, array( 'approved', 'declined' ), true ) ) {
		payment_recovery_finish( (int) $row->id, $lease, 'settled', 0, $current->status, $now );
		return 'settled';
	}
	if ( ! is_wp_error( $current ) && $current && 'manual_resolution' === $current->status ) { $code = 'payment_manual'; }
	$tries = (int) ( $row->attempts ?? 0 ) + 1;
	$manual = in_array( $code, array( 'payment_manual', 'payment_mismatch' ), true ) || $tries >= PAYMENT_RECOVERY_MAX_ATTEMPTS;
	$final_code = $manual && $tries >= PAYMENT_RECOVERY_MAX_ATTEMPTS ? 'exhausted' : $code;
	$finished = payment_recovery_finish( (int) $row->id, $lease, $manual ? 'manual_intervention' : 'pending',
		$manual ? 0 : payment_recovery_next( $tries, $now ), $final_code, $now );
	if ( $manual && $finished ) { payment_recovery_manual_note( $row->order_id, $final_code ); }
	return $manual ? 'manual_intervention' : 'pending';
}

/** Injected gateway is used only by offline tests; cron builds the existing GET transport. */
function run_payment_recovery( $gateway = null, $now = null ) {
	global $wpdb;
	$now = null === $now ? time() : (int) $now;
	if ( ! available() || (int) get_option( PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) !== PAYMENT_ATTEMPT_SCHEMA
		|| (int) get_option( PAYMENT_RECOVERY_OPTION, 0 ) !== PAYMENT_RECOVERY_SCHEMA ) { return 'unavailable'; }
	if ( payment_recovery_repair_terminal( $now ) ) { return 'repaired'; }
	$row = payment_recovery_candidate( $now );
	if ( ! $row ) { return 'idle'; }
	// A crashed final claim is exhausted after its lease, without releasing stock.
	if ( (int) ( $row->attempts ?? 0 ) >= PAYMENT_RECOVERY_MAX_ATTEMPTS ) {
		$table = payment_recovery_table();
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'manual_intervention', lease_until = 0, last_code = 'exhausted', updated_gmt = %s WHERE attempt_id = %d AND status = 'running' AND lease_until <= %d",
			gmdate( 'Y-m-d H:i:s', $now ), (int) $row->id, $now ) );
		if ( 1 === $changed ) { payment_recovery_manual_note( $row->order_id, 'exhausted' ); }
		return 'manual_intervention';
	}
	if ( null === $gateway ) {
		try {
			$merchant = getenv( 'LCDA_PAYWAY_SANDBOX_MERCHANT_ID' );
			$site = getenv( 'LCDA_PAYWAY_SANDBOX_SITE_ID' );
			$gateway = new Payway_Gateway( array( 'merchant_id' => $merchant, 'site_id' => $site ),
				Payway_Sandbox_Transport::from_environment( $merchant, $site ) );
		} catch ( \Throwable $exception ) { payment_recovery_unconfigured( $row, $now ); return 'unconfigured'; }
	}
	if ( ! $gateway instanceof Trusted_Payment_Gateway ) { return 'unavailable'; }
	if ( ! payment_recovery_claim( $row, $now ) ) { return 'busy'; }
	return payment_recovery_process_claim( $row, $gateway, $now );
}
add_action( PAYMENT_RECOVERY_HOOK, __NAMESPACE__ . '\\run_payment_recovery' );
