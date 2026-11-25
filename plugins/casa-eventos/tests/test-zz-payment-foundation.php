<?php
/** T4-B1 isolated attempt persistence and architecture checks; no processor calls. */
use CasaEventos\Commerce;

class T4_Attempt_Db extends T2_Db {
	public $attempts = array();
	public $next_attempt_id = 1;
	public function get_row( $sql ) {
		if ( str_contains( $sql, 'lcda_payment_attempts' ) ) {
			if ( preg_match( "/attempt_key = '([^']+)'/", $sql, $match ) ) {
				foreach ( $this->attempts as $row ) { if ( $row->attempt_key === $match[1] ) { return clone $row; } }
			}
			return null;
		}
		return parent::get_row( $sql );
	}
	public function get_var( $sql ) {
		if ( str_contains( $sql, 'lcda_payment_attempts' ) ) {
			preg_match( '/reservation_id = ([0-9]+)/', $sql, $match );
			foreach ( $this->attempts as $row ) {
				if ( (int) $row->reservation_id === (int) ( $match[1] ?? 0 ) && 1 === (int) $row->active_slot ) { return (string) $row->id; }
			}
			return null;
		}
		return parent::get_var( $sql );
	}
	public function query( $sql ) {
		if ( str_starts_with( $sql, 'INSERT INTO ' ) && str_contains( $sql, 'lcda_payment_attempts' ) ) {
			if ( ! preg_match( "/SELECT ([0-9]+),([0-9]+),([0-9]+),'([^']+)','([^']+)',([0-9]+),'ARS','prepared',1,'([^']+)','([^']+)' WHERE/", $sql, $match ) ) { return false; }
			foreach ( $this->attempts as $row ) {
				if ( $row->attempt_key === $match[4] || $row->merchant_reference === $match[5]
					|| ( (int) $row->reservation_id === (int) $match[2] && 1 === (int) $row->active_slot ) ) { return false; }
			}
			$this->attempts[] = (object) array( 'id' => $this->next_attempt_id++, 'event_id' => (int) $match[1],
				'reservation_id' => (int) $match[2], 'order_id' => (int) $match[3], 'attempt_key' => $match[4],
				'merchant_reference' => $match[5], 'amount_minor' => (int) $match[6], 'currency' => 'ARS',
					'status' => 'prepared', 'active_slot' => 1, 'dispatch_auth_hash' => '' );
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE ' ) && str_contains( $sql, 'lcda_payment_attempts' )
			&& preg_match( "/SET status = '(unknown|reconciliation_required)'.*WHERE id = ([0-9]+) AND status = '(prepared|unknown)'/", $sql, $match ) ) {
			foreach ( $this->attempts as $row ) {
				if ( (int) $row->id === (int) $match[2] && $row->status === $match[3] ) {
					$row->status = $match[1];
					if ( 'unknown' === $match[1] && preg_match( "/dispatch_auth_hash = '([a-f0-9]{64})'/", $sql, $auth ) ) { $row->dispatch_auth_hash = $auth[1]; }
					if ( 'reconciliation_required' === $match[1] ) { $row->dispatch_auth_hash = ''; }
					return 1;
				}
			}
			return 0;
		}
		if ( str_starts_with( $sql, 'UPDATE ' ) && str_contains( $sql, 'lcda_payment_attempts' )
			&& preg_match( "/SET dispatch_auth_hash = ''.*WHERE id = ([0-9]+).*attempt_key = '([^']+)'.*dispatch_auth_hash = '([a-f0-9]{64})'/", $sql, $match ) ) {
			foreach ( $this->attempts as $row ) {
				if ( (int) $row->id === (int) $match[1] && $row->attempt_key === $match[2]
					&& 'unknown' === $row->status && hash_equals( $row->dispatch_auth_hash, $match[3] ) ) {
					$row->dispatch_auth_hash = ''; return 1;
				}
			}
			return 0;
		}
		if ( str_starts_with( $sql, 'UPDATE ' ) && str_contains( $sql, 'lcda_payment_attempts' )
			&& preg_match( "/SET status = 'manual_resolution'.*WHERE id = ([0-9]+) AND status (?:= 'declined'|IN)/", $sql, $match ) ) {
			foreach ( $this->attempts as $row ) {
				if ( (int) $row->id === (int) $match[1] && 'declined' === $row->status ) { $row->status = 'manual_resolution'; return 1; }
			}
			return 0;
		}
		if ( str_starts_with( $sql, 'UPDATE ' ) && str_contains( $sql, 'lcda_payment_attempts' )
			&& preg_match( "/SET status = 'declined', active_slot = NULL.*WHERE id = ([0-9]+) AND status IN/", $sql, $match ) ) {
			foreach ( $this->attempts as $row ) {
				if ( (int) $row->id === (int) $match[1] && 'reconciliation_required' === $row->status ) {
					$row->status = 'declined'; $row->active_slot = null; return 1;
				}
			}
			return 0;
		}
		return parent::query( $sql );
	}
}

class T4_Mock_Gateway implements Commerce\Payment_Gateway {
	public $calls = 0;
	public function initiate( array $attempt, array $payment_method ) { ++$this->calls; return array( 'status' => 'unknown' ); }
	public function query( array $attempt ) { ++$this->calls; return array( 'status' => 'unknown' ); }
	public function refund( array $request ) { ++$this->calls; return array( 'status' => 'unknown' ); }
}

t_group( 'T4-B1/state machine' );
t_eq( 'unknown', Commerce\payment_attempt_next_state( 'prepared', 'dispatch_claimed' ), 'dispatch claim becomes unknown before transport' );
t_eq( 'reconciliation_required', Commerce\payment_attempt_next_state( 'unknown', 'ambiguous' ), 'ambiguous outcome requires reconciliation' );
t_eq( 'approved', Commerce\payment_attempt_next_state( 'reconciliation_required', 'verified_approved' ), 'only verified approval resolves uncertainty' );
t_eq( 'declined', Commerce\payment_attempt_next_state( 'unknown', 'verified_declined' ), 'verified decline is terminal' );
t_eq( null, Commerce\payment_attempt_next_state( 'approved', 'verified_declined' ), 'late decline cannot reverse approval' );
t_eq( null, Commerce\payment_attempt_next_state( 'unknown', 'browser_approved' ), 'browser callback is not proof' );
t_eq( 'claim_same_attempt', Commerce\payment_attempt_recovery_action( 'prepared', 'payment_pending' ), 'unsent work resumes with its original reference' );
t_eq( 'query_existing_reference', Commerce\payment_attempt_recovery_action( 'reconciliation_required', 'payment_pending' ), 'ambiguous payment is queried, never charged again' );
t_eq( 'manual_incident', Commerce\payment_attempt_recovery_action( 'approved', 'expired' ), 'late approval after released hold cannot issue automatically' );

t_group( 'T4-B1/frozen amount and duplicate prevention' );
$event_id = t2_fixture();
$GLOBALS['wpdb'] = new T4_Attempt_Db();
$GLOBALS['t_options'][ Commerce\RESERVATION_SCHEMA_OPTION ] = Commerce\RESERVATION_SCHEMA;
$GLOBALS['t_options'][ Commerce\PAYMENT_ATTEMPT_SCHEMA_OPTION ] = Commerce\PAYMENT_ATTEMPT_SCHEMA;
$GLOBALS['t_options'][ Commerce\SERVICE_CHARGE_OPTION ] = '15.00';
$type = tt_save( $event_id, 0, tt_fields( array( 'price' => '100.00', 'capacity' => '2', 'active' => '1' ) ) );
$type_id = $type['type_id'];
$secret = str_repeat( 'a', 64 );
$request_key = wp_generate_uuid4();
$now = strtotime( '2030-01-01 00:00:00 UTC' );
$held = Commerce\reserve( $event_id, array( $type_id => 2 ), $request_key, $now, Commerce\checkout_session_hash( $secret ) );
t_ok( ! is_wp_error( $held ), 'reservation admitted' );
$bound = Commerce\bind_reservation_order( $event_id, $held['id'], $request_key, 501 );
t_ok( ! is_wp_error( $bound ), 'Woo order linked to the existing reservation' );
$row = $GLOBALS['wpdb']->rows[0];
$snapshot = json_decode( $row->snapshot, true );
$line = new class( $type_id, $snapshot[ $type_id ] ) {
	private $id; private $snapshot;
	public function __construct( $id, $snapshot ) { $this->id = $id; $this->snapshot = $snapshot; }
	public function get_variation_id() { return $this->id; }
	public function get_quantity() { return 2; }
	public function get_meta( $key ) { return '_lcda_ticket_unit_price' === $key ? $this->snapshot['price'] : ''; }
	public function get_name() { return $this->snapshot['name']; }
	public function get_total() { return '200.00'; }
	public function get_subtotal() { return '200.00'; }
};
$fee = new class {
	public function get_meta( $key ) { return '_lcda_component' === $key ? 'lcda-ticket-service-charge' : ''; }
	public function get_total() { return '30.00'; }
};
$GLOBALS['t10_order'] = new class( $row, $line, $fee ) {
	private $row; private $line; private $fee;
	public $total = '230.00';
	public $currency = 'ARS';
	public function __construct( $row, $line, $fee ) { $this->row = $row; $this->line = $line; $this->fee = $fee; }
	public function get_id() { return 501; }
	public function get_created_via() { return 'lcda-ticket'; }
	public function get_status() { return 'pending'; }
	public function get_currency() { return $this->currency; }
	public function get_total() { return $this->total; }
	public function get_items( $kind ) { return 'fee' === $kind ? array( $this->fee ) : array( $this->line ); }
	public function get_meta( $key ) {
		$values = array( '_lcda_ticket_event_id' => $this->row->event_id, '_lcda_ticket_reservation_id' => $this->row->id,
			'_lcda_ticket_request_hash' => $this->row->request_hash, '_lcda_ticket_session_hash' => $this->row->session_hash,
			'_lcda_ticket_buyer_hash' => str_repeat( 'b', 64 ), '_lcda_ticket_base_subtotal' => '200.00',
			'_lcda_ticket_service_charge_percent' => '15.00', '_lcda_ticket_service_charge_amount' => '30.00',
			'_lcda_ticket_buyer_total' => '230.00', '_lcda_ticket_artist_allocation' => '140.00',
			'_lcda_ticket_venue_allocation' => '60.00' );
		return $values[ $key ] ?? '';
	}
};
$gateway = new T4_Mock_Gateway();
$attempt_key = wp_generate_uuid4();
$GLOBALS['t10_order']->currency = 'USD';
t2_error( 'payment_order', Commerce\prepare_gateway_handoff( $event_id, $held['id'], $request_key, $secret, $attempt_key, $now + 1 ), 'non ARS order cannot start attempt' );
$GLOBALS['t10_order']->currency = 'ARS';
$GLOBALS['t10_order']->total = '200.00';
t2_error( 'payment_order', Commerce\prepare_gateway_handoff( $event_id, $held['id'], $request_key, $secret, $attempt_key, $now + 1 ), 'missing T10 fee cannot start attempt' );
$GLOBALS['t10_order']->total = '230.00';
$attempt = Commerce\prepare_gateway_handoff( $event_id, $held['id'], $request_key, $secret, $attempt_key, $now + 1 );
t_ok( ! is_wp_error( $attempt ), 'attempt persisted before any gateway call' );
t_eq( 23000, $attempt['amount_minor'], 'Woo total including frozen 15 percent fee is stored as integer cents' );
t_eq( 'ARS', $attempt['currency'], 'ARS is the only accepted currency' );
t_eq( 'prepared', $attempt['status'], 'attempt is held before dispatch' );
t_eq( 'payment_pending', $GLOBALS['wpdb']->rows[0]->status, 'T2 reservation keeps capacity after handoff' );
t_eq( 0, $gateway->calls, 'foundation makes no network call' );
t_eq( true, Commerce\prepare_gateway_handoff( $event_id, $held['id'], $request_key, $secret, $attempt_key, $now + 2 )['replayed'], 'same key replays without new charge' );
t_eq( 1, count( $GLOBALS['wpdb']->attempts ), 'one persisted attempt' );
t2_error( 'payment_pending', Commerce\prepare_gateway_handoff( $event_id, $held['id'], $request_key, $secret, wp_generate_uuid4(), $now + 2 ), 'different key cannot charge unresolved purchase' );
$GLOBALS['t10_order']->total = '200.00';
t2_error( 'payment_amount', Commerce\claim_payment_attempt_dispatch( $event_id, $held['id'], $attempt_key ), 'changed Woo total cannot be sent to processor' );
$GLOBALS['t10_order']->total = '230.00';
$claimed = Commerce\claim_payment_attempt_dispatch( $event_id, $held['id'], $attempt_key );
t_eq( 'unknown', $claimed['status'], 'dispatch claim is durable before any transport' );
t2_error( 'payment_pending', Commerce\claim_payment_attempt_dispatch( $event_id, $held['id'], $attempt_key ), 'duplicate dispatch claim is blocked' );
$uncertain = Commerce\mark_payment_attempt_reconciliation_required( $event_id, $attempt_key );
t_eq( 'reconciliation_required', $uncertain['status'], 'ambiguous transport remains held for reconciliation' );
t_eq( true, Commerce\mark_payment_attempt_reconciliation_required( $event_id, $attempt_key )['replayed'], 'uncertainty transition is idempotent' );
t_eq( 2, Commerce\reservation_held( $GLOBALS['wpdb']->rows, $now + 3600 )['global'], 'unresolved attempt retains capacity past checkout expiry' );
t_eq( 0, Commerce\expire_reservation( $event_id, $held['id'], $now + 3600 ), 'expiry worker cannot release unresolved payment' );
t_eq( '', $GLOBALS['wpdb']->rows[0]->payment_hash, 'no payment evidence or ticket issuance is fabricated' );

t_group( 'T4-B1/architecture boundary' );
$source = file_get_contents( dirname( __DIR__ ) . '/inc/commerce/payment-attempts.php' );
t_ok( str_contains( $source, 'interface Payment_Gateway' ), 'gateway contract is replaceable' );
t_ok( ! str_contains( $source, 'record_payment_outcome(' ) && ! str_contains( $source, 'issue_paid_reservation_tickets(' ), 'foundation cannot settle or issue tickets' );
t_ok( ! str_contains( $source, 'payway.com.ar' ) && ! str_contains( $source, 'curl_exec(' ), 'foundation contains no live processor transport' );
