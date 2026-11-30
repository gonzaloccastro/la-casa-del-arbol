<?php
/** B2.3B-3: offline worker, durable lease, backoff and financial hold. */
use CasaEventos\Commerce;

class T4_Recovery_Transport implements Commerce\Payway_Query_Transport {
	public $code = 'not_found';
	public $queries = 0;
	public function lookup( $reference ) { ++$this->queries; return null; }
	public function last_error_code() { return $this->code; }
}

class T4_Recovery_Db extends T4_Attempt_Db {
	public $recovery = array();
	public function get_row( $sql ) {
		if ( str_contains( $sql, 'LEFT JOIN unit_lcda_payment_recovery r ON r.attempt_id = a.id' ) && str_contains( $sql, 'WHERE a.id =' ) ) {
			preg_match( '/WHERE a.id = ([0-9]+)/', $sql, $match );
			foreach ( $this->attempts as $attempt ) {
				if ( (int) $attempt->id === (int) ( $match[1] ?? 0 )
					&& in_array( $attempt->status, array( 'unknown', 'reconciliation_required' ), true )
					&& 1 === (int) $attempt->active_slot ) {
					return (object) array( 'id' => $attempt->id, 'event_id' => $attempt->event_id,
						'order_id' => $attempt->order_id, 'attempt_key' => $attempt->attempt_key,
						'attempts' => $this->recovery[ $attempt->id ]->attempts ?? null );
				}
			}
			return null;
		}
		if ( str_contains( $sql, 'JOIN unit_lcda_payment_attempts a ON a.id = r.attempt_id' ) ) {
			preg_match( '/r.lease_until <= ([0-9]+)/', $sql, $match );
			$now = (int) ( $match[1] ?? 0 );
			foreach ( $this->attempts as $attempt ) {
				$job = $this->recovery[ $attempt->id ] ?? null;
				if ( $job && in_array( $job->status, array( 'running', 'pending', 'manual_intervention' ), true )
					&& $job->lease_until <= $now && in_array( $attempt->status, array( 'approved', 'declined', 'manual_resolution' ), true )
					&& ( 'manual_resolution' !== $attempt->status || 'manual_intervention' !== $job->status ) ) {
					return (object) array( 'attempt_id' => $attempt->id, 'recovery_status' => $job->status,
						'lease_until' => $job->lease_until, 'status' => $attempt->status );
				}
			}
			return null;
		}
		if ( str_contains( $sql, 'LEFT JOIN unit_lcda_payment_recovery' ) ) {
			preg_match( '/r.due_at <= ([0-9]+)/', $sql, $match );
			$now = (int) ( $match[1] ?? 0 );
			foreach ( $this->attempts as $attempt ) {
				$job = $this->recovery[ $attempt->id ] ?? null;
				if ( in_array( $attempt->status, array( 'unknown', 'reconciliation_required' ), true )
					&& 1 === (int) $attempt->active_slot && ( ! $job || ( in_array( $job->status, array( 'pending', 'running' ), true )
					&& $job->due_at <= $now && $job->lease_until <= $now ) ) ) {
					return (object) array( 'id' => $attempt->id, 'event_id' => $attempt->event_id, 'order_id' => $attempt->order_id,
						'attempt_key' => $attempt->attempt_key, 'attempts' => $job->attempts ?? 0 );
				}
			}
			return null;
		}
		return parent::get_row( $sql );
	}
	public function query( $sql ) {
		if ( str_starts_with( $sql, 'INSERT IGNORE INTO unit_lcda_payment_recovery' ) ) {
			preg_match( '/VALUES \(([0-9]+),/', $sql, $m );
			$id = (int) ( $m[1] ?? 0 );
			if ( ! $id ) { return false; }
			if ( ! isset( $this->recovery[ $id ] ) ) { $this->recovery[ $id ] = (object) array(
				'status' => 'pending', 'attempts' => 0, 'due_at' => 0, 'lease_until' => 0, 'last_code' => '' ); }
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE unit_lcda_payment_recovery' ) ) {
			preg_match( '/WHERE attempt_id = ([0-9]+)/', $sql, $m );
			$id = (int) ( $m[1] ?? 0 ); $job = $this->recovery[ $id ] ?? null;
			if ( ! $job ) { return 0; }
			if ( str_contains( $sql, "SET status = 'running'" ) ) {
				preg_match( '/lease_until = ([0-9]+)/', $sql, $lease );
				preg_match( '/due_at <= ([0-9]+)/', $sql, $due );
				$now = (int) ( $due[1] ?? 0 );
				if ( ! in_array( $job->status, array( 'pending', 'running' ), true ) || $job->lease_until > $now
					|| $job->due_at > $now || $job->attempts >= Commerce\PAYMENT_RECOVERY_MAX_ATTEMPTS ) { return 0; }
				$job->status = 'running'; ++$job->attempts; $job->due_at = 0;
				$job->lease_until = (int) ( $lease[1] ?? 0 ); return 1;
			}
			if ( str_contains( $sql, "SET status = 'manual_intervention'" ) ) {
				$job->status = 'manual_intervention'; $job->lease_until = 0; $job->last_code = 'exhausted'; return 1;
			}
			if ( str_contains( $sql, "last_code = 'unconfigured'" ) ) {
				preg_match( '/due_at = ([0-9]+)/', $sql, $due );
				$job->status = 'pending'; $job->due_at = (int) $due[1]; $job->last_code = 'unconfigured'; return 1;
			}
			if ( str_contains( $sql, 'due_at = 0, lease_until = 0,' ) ) {
				preg_match( "/SET status = '([^']+)'/", $sql, $state );
				preg_match( "/last_code = '([^']+)'/", $sql, $code );
				preg_match( '/AND lease_until = ([0-9]+)/', $sql, $lease );
				preg_match( "/AND status = '([^']+)'/", $sql, $old_state );
				if ( $job->status !== ( $old_state[1] ?? null ) || $job->lease_until !== (int) ( $lease[1] ?? 0 ) ) { return 0; }
				$job->status = $state[1]; $job->last_code = $code[1]; $job->lease_until = 0; return 1;
			}
			preg_match( "/SET status = '([^']+)', due_at = ([0-9]+), lease_until = 0, last_code = '([^']+)'/", $sql, $fields );
			preg_match( '/AND lease_until = ([0-9]+)/', $sql, $lease );
			if ( ! $fields || 'running' !== $job->status || $job->lease_until !== (int) ( $lease[1] ?? 0 ) ) { return 0; }
			$job->status = $fields[1]; $job->due_at = (int) $fields[2]; $job->lease_until = 0; $job->last_code = $fields[3]; return 1;
		}
		return parent::query( $sql );
	}
}

t_group( 'T4-B2.3B-3/durable recovery' );
$old_db = $GLOBALS['wpdb'];
$db = new T4_Recovery_Db();
$db->attempts = $old_db->attempts; $db->rows = $old_db->rows;
$GLOBALS['wpdb'] = $db;
$GLOBALS['t_options'][ Commerce\PAYMENT_RECOVERY_OPTION ] = Commerce\PAYMENT_RECOVERY_SCHEMA;
$attempt = $db->attempts[0]; $reservation = $db->rows[0]; $order = $GLOBALS['t10_order'];
$attempt->status = 'reconciliation_required'; $attempt->active_slot = 1;
$reservation->status = 'payment_pending'; $reservation->attempt_hash = hash( 'sha256', $attempt->attempt_key );
$order->status = 'pending'; $order->paid = false; $order->transaction_id = '';
$now = time();
$gateway = new class extends T4_Verified_Gateway {
	public $reentry = null;
	public $at = 0;
	public function query_verified( array $attempt ) {
		++$this->queries;
		if ( null === $this->reentry ) { $this->reentry = Commerce\run_payment_recovery( $this, $this->at ); }
		return $this->result;
	}
};
$gateway->at = $now;
$evidence = array( 'verified' => true, 'event_id' => (int) $attempt->event_id,
	'reservation_id' => (int) $attempt->reservation_id, 'order_id' => (int) $attempt->order_id,
	'attempt_key' => $attempt->attempt_key, 'merchant_reference' => $attempt->merchant_reference,
	'amount_minor' => (int) $attempt->amount_minor, 'currency' => 'ARS', 'merchant_id' => 'merchant-1',
	'site_id' => 'site-1', 'status' => 'unknown' );
$gateway->result = $evidence;
Commerce\payment_recovery_unconfigured( (object) array( 'id' => $attempt->id ), $now );
$job = $db->recovery[ $attempt->id ];
t_eq( 0, $job->attempts, 'missing credentials do not spend provider retry' );
t_eq( 'unconfigured', $job->last_code, 'configuration failure has fixed operational code' );
$job->due_at = 0;
t_eq( 'pending', Commerce\run_payment_recovery( $gateway, $now ), 'unknown provider result schedules retry' );
t_eq( 1, $job->attempts, 'first lookup is recorded' );
t_eq( 'idle', $gateway->reentry, 'concurrent worker sees durable lease before provider lookup' );
t_eq( $now + 60, $job->due_at, 'retry uses backoff' );
t_eq( 'payment_pending', $reservation->status, 'unknown result retains inventory' );
t_eq( 'pending', $order->get_status(), 'unknown result does not complete Woo order' );
t_eq( 'idle', Commerce\run_payment_recovery( $gateway, $now ), 'early second worker cannot query' );
t_eq( 1, $gateway->queries, 'lease and due time prevent overlap' );
t_eq( 'pending', Commerce\run_payment_recovery( $gateway, $now + 60 ), 'repeated unknown is safe' );
t_eq( 2, $job->attempts, 'second lookup persisted' );
t_eq( $now + 180, $job->due_at, 'backoff grows' );

// A process dies after claiming: the next worker waits for lease expiry.
$job->status = 'running'; $job->lease_until = $now + 900; $job->due_at = 0;
t_eq( 'idle', Commerce\run_payment_recovery( $gateway, $now + 300 ), 'crashed worker lease blocks overlap' );
t_eq( 'pending', Commerce\run_payment_recovery( $gateway, $now + 901 ), 'expired lease resumes same attempt' );
t_eq( 3, $job->attempts, 'resume consumes a bounded retry' );

$transport = new T4_Recovery_Transport();
$failed_lookup = new Commerce\Payway_Gateway( array( 'merchant_id' => 'merchant-1', 'site_id' => '00020220' ), $transport );
$job->due_at = $now + 902;
t_eq( 'pending', Commerce\run_payment_recovery( $failed_lookup, $now + 902 ), 'missing record remains uncertain' );
t_eq( 'provider_not_found', $job->last_code, 'missing record has fixed diagnostic code' );
t_eq( 'payment_pending', $reservation->status, 'missing record retains inventory' );
$job->due_at = $now + 903;
$transport->code = 'timeout';
t_eq( 'pending', Commerce\run_payment_recovery( $failed_lookup, $now + 903 ), 'transport failure remains uncertain' );
t_eq( 'provider_timeout', $job->last_code, 'timeout has fixed diagnostic code' );
$job->due_at = $now + 904;
$transport->code = 'ambiguous';
t_eq( 'ambiguous', $failed_lookup->last_lookup_error_code(), 'ambiguous lookup classification is available without payload' );
t_eq( 'manual_intervention', Commerce\run_payment_recovery( $failed_lookup, $now + 904 ), 'bounded retries exhaust to manual intervention' );
$transport->code = 'secret-looking-value';
t_eq( null, $failed_lookup->last_lookup_error_code(), 'unrecognized transport text is not exposed' );
t_eq( Commerce\PAYMENT_RECOVERY_MAX_ATTEMPTS, $job->attempts, 'retry limit enforced' );
t_eq( 'payment_pending', $reservation->status, 'exhaustion does not release capacity' );
t_ok( in_array( 'LCDA payment recovery: manual intervention (exhausted)', $order->notes, true ), 'Woo order flags manual operation' );
t_eq( 'idle', Commerce\run_payment_recovery( $gateway, $now + 99999 ), 'manual intervention is not retried automatically' );
$job->status = 'running'; $job->lease_until = $now + 100000; $job->due_at = 0;
t_eq( 'manual_intervention', Commerce\run_payment_recovery( $gateway, $now + 100001 ), 'crashed final claim exhausts after lease' );
t_eq( 'manual_intervention', $job->status, 'final crash does not restart automatic lookup' );

// A verified rejection releases the pending payment through the shared reconciler.
$job->status = 'pending'; $job->attempts = 0; $job->due_at = 0;
$gateway->result = $evidence; $gateway->result['status'] = 'declined'; $gateway->result['transaction_id'] = 'tx-recovery-declined';
t_eq( 'settled', Commerce\run_payment_recovery( $gateway, $now + 100000 ), 'confirmed rejection settles' );
t_eq( 'declined', $attempt->status, 'attempt records confirmed rejection' );
t_eq( null, $attempt->active_slot, 'rejection frees attempt slot' );
t_eq( 'pending', $order->get_status(), 'rejection does not mark Woo paid' );
t_eq( 'idle', Commerce\run_payment_recovery( $gateway, $now + 100100 ), 'rejected attempt is not queried again' );

// Approval survives an interrupted ticket write; replay never pays Woo twice.
$attempt->status = 'reconciliation_required'; $attempt->active_slot = 1;
$reservation->status = 'payment_pending'; $reservation->payment_hash = '';
$reservation->attempt_hash = hash( 'sha256', $attempt->attempt_key );
$job->status = 'pending'; $job->attempts = 0; $job->due_at = 0;
$lookup = new T4_Payway_Transport();
$lookup->reply = array( 'authenticated' => true, 'http_status' => 200, 'merchant_id' => 'merchant-1',
	'payment' => array( 'id' => 971344, 'site_transaction_id' => $attempt->merchant_reference,
		'site_id' => '00020220', 'amount' => (int) $attempt->amount_minor, 'currency' => 'ARS',
		'payment_type' => 'single', 'sub_payments' => array(), 'status' => 'approved', 'status_details' => array( 'error' => null ) ) );
$payway = new Commerce\Payway_Gateway( array( 'merchant_id' => 'merchant-1', 'site_id' => '00020220' ), $lookup );
$before = $order->completions;
t_eq( 'pending', Commerce\run_payment_recovery( $payway, $now + 100200 ), 'confirmed GET approval retries interrupted ticket write' );
t_eq( 'paid', $reservation->status, 'verified approval marks reservation paid' );
t_eq( 'processing', $order->get_status(), 'verified approval completes Woo order' );
t_eq( $before + 1, $order->completions, 'Woo payment completed once' );
t_eq( array( $attempt->merchant_reference ), $lookup->queries, 'lookup uses persisted merchant reference only' );
t_eq( 'pending', Commerce\run_payment_recovery( $payway, $job->due_at ), 'interrupted ticket write resumes' );
t_eq( $before + 1, $order->completions, 'replay does not duplicate Woo payment' );

// A crash after settlement leaves only the worker row to repair.
$attempt->status = 'approved'; $job->status = 'running'; $job->lease_until = $now + 100300;
t_eq( 'repaired', Commerce\run_payment_recovery( $payway, $now + 100301 ), 'terminal attempt repairs stale worker lease' );
t_eq( 'settled', $job->status, 'repair records terminal operational status' );
t_eq( $before + 1, $order->completions, 'repair performs no payment or ticket write' );
$job->status = 'pending';
t_eq( 'repaired', Commerce\run_payment_recovery( $payway, $now + 100302 ), 'expired overlap cannot strand pending operational status' );
t_eq( 'settled', $job->status, 'pending terminal attempt is repaired' );
$job->status = 'manual_intervention';
t_eq( 'repaired', Commerce\run_payment_recovery( $payway, $now + 100303 ), 'late verified result repairs exhausted operational status' );
t_eq( 'settled', $job->status, 'manual escalation becomes settled after verified result' );
$attempt->status = 'manual_resolution'; $job->status = 'pending';
t_eq( 'repaired', Commerce\run_payment_recovery( $payway, $now + 100304 ), 'financial incident repairs pending worker state' );
t_eq( 'manual_intervention', $job->status, 'financial incident remains for manual intervention' );

$plugin_source = file_get_contents( dirname( __DIR__ ) . '/casa-eventos.php' );
$uninstall_source = file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
t_ok( str_contains( $plugin_source, 'wp_clear_scheduled_hook( CasaEventos\\Commerce\\PAYMENT_RECOVERY_HOOK )' ), 'deactivation clears recovery cron' );
t_ok( str_contains( $uninstall_source, "wp_clear_scheduled_hook( 'casa_eventos/recover_payment' )" ), 'uninstall clears recovery cron' );

$GLOBALS['t_recovery_cron_due'] = 0;
$GLOBALS['t_recovery_cron_calls'] = 0;
function wp_next_scheduled( $hook ) { return $GLOBALS['t_recovery_cron_due']; }
function wp_schedule_event( $due, $recurrence, $hook ) {
	++$GLOBALS['t_recovery_cron_calls'];
	if ( 1 === $GLOBALS['t_recovery_cron_calls'] ) { return false; }
	$GLOBALS['t_recovery_cron_due'] = $due;
	return true;
}
Commerce\maybe_schedule_payment_recovery();
t_eq( 0, $GLOBALS['t_recovery_cron_due'], 'transient cron scheduling failure leaves no false success' );
Commerce\maybe_schedule_payment_recovery();
t_ok( $GLOBALS['t_recovery_cron_due'] > time(), 'next init repairs missing cron event' );
Commerce\maybe_schedule_payment_recovery();
t_eq( 2, $GLOBALS['t_recovery_cron_calls'], 'existing cron event is not duplicated' );
$GLOBALS['t_recovery_cron_due'] = 0;
Commerce\maybe_schedule_payment_recovery();
t_eq( 3, $GLOBALS['t_recovery_cron_calls'], 'lost cron event is scheduled again' );
t_eq( 300, Commerce\payment_recovery_interval( array() )['lcda_payment_recovery_5m']['interval'], 'cron interval remains bounded' );

// Manual verification addresses one existing ledger row and shares the worker lease.
$attempt->status = 'reconciliation_required'; $attempt->active_slot = 1;
$reservation->status = 'payment_pending'; $reservation->payment_hash = '';
$reservation->attempt_hash = hash( 'sha256', $attempt->attempt_key );
$order->status = 'pending'; $order->paid = false; $order->transaction_id = '';
$job->status = 'pending'; $job->attempts = 0; $job->due_at = 0; $job->lease_until = 0;
$gateway->result = $evidence;
$manual_now = $now + 200000;
$queries_before = $gateway->queries;
t_eq( 'ineligible', Commerce\verify_payment_attempt_manually( 999999, $gateway, $manual_now ), 'manual lookup rejects unrelated ID' );
t_eq( $queries_before, $gateway->queries, 'unrelated ID never queries provider' );
t_eq( 'pending', Commerce\verify_payment_attempt_manually( (int) $attempt->id, $gateway, $manual_now ), 'unknown manual lookup stays pending' );
t_eq( 'payment_pending', $reservation->status, 'manual unknown keeps capacity' );
t_eq( 'busy', Commerce\verify_payment_attempt_manually( (int) $attempt->id, $gateway, $manual_now ), 'retry due time blocks repeated manual lookup' );
$job->status = 'running'; $job->lease_until = $manual_now + 1000; $job->due_at = 0;
t_eq( 'busy', Commerce\verify_payment_attempt_manually( (int) $attempt->id, $gateway, $manual_now + 1 ), 'automatic lease blocks manual lookup' );
t_eq( 'idle', Commerce\run_payment_recovery( $gateway, $manual_now + 1 ), 'manual and worker do not overlap' );
$job->status = 'pending'; $job->lease_until = 0; $job->due_at = 0;
$transport->code = 'timeout';
t_eq( 'pending', Commerce\verify_payment_attempt_manually( (int) $attempt->id, $failed_lookup, $manual_now + 2 ), 'provider error stays pending' );
t_eq( 'provider_timeout', $job->last_code, 'manual provider error is redacted to fixed code' );
t_eq( 'payment_pending', $reservation->status, 'manual provider error keeps capacity' );
$job->status = 'pending'; $job->due_at = 0;
$gateway->result['status'] = 'declined'; $gateway->result['transaction_id'] = 'manual-decline';
t_eq( 'settled', Commerce\verify_payment_attempt_manually( (int) $attempt->id, $gateway, $manual_now + 3 ), 'verified manual rejection settles' );
t_eq( 'declined', $attempt->status, 'manual rejection writes verified ledger state' );
t_eq( 'ineligible', Commerce\verify_payment_attempt_manually( (int) $attempt->id, $gateway, $manual_now + 4 ), 'settled attempt cannot query again' );
$attempt->status = 'reconciliation_required'; $attempt->active_slot = 1;
$reservation->status = 'payment_pending'; $reservation->payment_hash = '';
$reservation->attempt_hash = hash( 'sha256', $attempt->attempt_key );
$job->status = 'pending'; $job->attempts = 0; $job->due_at = 0;
$gateway->result['status'] = 'approved'; $gateway->result['transaction_id'] = 'manual-approval';
$before = $order->completions;
t_eq( 'pending', Commerce\verify_payment_attempt_manually( (int) $attempt->id, $gateway, $manual_now + 5 ), 'approval with interrupted ticket write stays retryable' );
t_eq( $before + 1, $order->completions, 'manual approval completes Woo once' );
t_eq( 'paid', $reservation->status, 'manual approval confirms reservation' );
$job->due_at = 0;
t_eq( 'pending', Commerce\verify_payment_attempt_manually( (int) $attempt->id, $gateway, $manual_now + 6 ), 'ticket write retry uses existing payment' );
t_eq( $before + 1, $order->completions, 'manual ticket retry does not duplicate payment' );

$GLOBALS['wpdb'] = $old_db;
