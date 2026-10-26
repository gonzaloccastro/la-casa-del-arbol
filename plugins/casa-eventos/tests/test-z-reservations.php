<?php
/** T2 coordinator decisions with the existing Woo doubles and a deterministic SQL stand-in. */
use CasaEventos\Commerce;
use CasaEventos\Core;

class T2_Db {
	public $prefix = 'unit_';
	public $last_error = '';
	public $busy = false;
	public $rows = array();
	public $next_id = 1;
	public $lose_insert_response = false;

	public function prepare( $sql, ...$args ) {
		$escaped = array_map( static function ( $value ) {
			return is_int( $value ) ? $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $args );
		return vsprintf( $sql, $escaped );
	}
	public function get_var( $sql ) {
		if ( str_contains( $sql, 'GET_LOCK(' ) ) { return $this->busy ? '0' : '1'; }
		if ( str_contains( $sql, 'IS_USED_LOCK(' ) ) { return $this->busy ? '0' : '1'; }
		if ( str_contains( $sql, 'RELEASE_LOCK(' ) ) { return '1'; }
		if ( preg_match( '/COUNT\(\*\).*event_id = ([0-9]+)/', $sql, $match ) ) {
			return count( array_filter( $this->rows, static fn( $r ) => (int) $r->event_id === (int) $match[1] ) );
		}
		return null;
	}
	public function get_row( $sql ) {
		if ( ! preg_match( '/event_id = ([0-9]+) AND (request_hash = \'([a-f0-9]+)\'|id = ([0-9]+))/', $sql, $match ) ) { return null; }
		foreach ( $this->rows as $row ) {
			if ( (int) $row->event_id === (int) $match[1]
				&& ( isset( $match[3] ) && $match[3] !== '' ? $row->request_hash === $match[3] : (int) $row->id === (int) $match[4] ) ) {
				return clone $row;
			}
		}
		return null;
	}
	public function get_results( $sql ) {
		preg_match( '/event_id = ([0-9]+)/', $sql, $match );
		return array_values( array_filter( $this->rows, static fn( $r ) => (int) $r->event_id === (int) ( $match[1] ?? 0 ) ) );
	}
	public function insert( $table, $data, $formats ) {
		foreach ( $this->rows as $row ) {
			if ( (int) $row->event_id === (int) $data['event_id'] && $row->request_hash === $data['request_hash'] ) { return false; }
		}
		$data['id'] = $this->next_id++;
		$this->rows[] = (object) $data;
		if ( $this->lose_insert_response ) { $this->lose_insert_response = false; return false; }
		return 1;
	}
	public function update( $table, $data, $where, $formats, $where_formats ) {
		foreach ( $this->rows as $row ) {
			if ( (int) $row->id === (int) $where['id'] && (int) $row->event_id === (int) $where['event_id']
				&& $row->status === $where['status'] ) {
				foreach ( $data as $key => $value ) { $row->$key = $value; }
				return 1;
			}
		}
		return 0;
	}
	public function query( $sql ) {
		if ( $this->busy ) { return 0; }
		if ( str_starts_with( $sql, 'INSERT INTO ' ) ) {
			if ( ! preg_match( "/SELECT ([0-9]+),'([a-f0-9]+)','([a-f0-9]*)','([a-f0-9]+)','([^']+)','([^']+)','checkout_active',([0-9]+),([0-9]+),'' WHERE/", $sql, $m ) ) { return false; }
			$result = $this->insert( '', array( 'event_id' => (int) $m[1], 'request_hash' => $m[2], 'session_hash' => $m[3], 'payload_hash' => $m[4],
				'quantities' => $m[5], 'snapshot' => $m[6], 'status' => 'checkout_active', 'created_at' => (int) $m[7],
				'expires_at' => (int) $m[8], 'attempt_hash' => '', 'order_id' => null, 'payment_hash' => '', 'refund_hash' => '' ), array() );
			return $result;
		}
		if ( preg_match( "/SET order_id = ([0-9]+), status = 'checkout_active' WHERE event_id = ([0-9]+) AND id = ([0-9]+)/", $sql, $m ) ) {
			foreach ( $this->rows as $row ) {
				if ( (int) $row->event_id === (int) $m[2] && (int) $row->id === (int) $m[3] && null === $row->order_id ) {
					$row->order_id = (int) $m[1]; return 1;
				}
			}
			return 0;
		}
		if ( ! preg_match( "/SET status = '([a-z_]+)'(.*?) WHERE event_id = ([0-9]+) AND id = ([0-9]+) AND status = '([a-z_]+)'/", $sql, $match ) ) { return false; }
		foreach ( $this->rows as $row ) {
			if ( (int) $row->event_id === (int) $match[3] && (int) $row->id === (int) $match[4]
				&& $row->status === $match[5]
				&& ( ! preg_match( '/expires_at <= ([0-9]+)/', $sql, $expiry ) || (int) $row->expires_at <= (int) $expiry[1] ) ) {
				$row->status = $match[1];
				preg_match_all( "/, (attempt_hash|payment_hash|refund_hash) = '([a-f0-9]*)'/", $match[2], $fields, PREG_SET_ORDER );
				foreach ( $fields as $field ) { $row->{$field[1]} = $field[2]; }
				return 1;
			}
		}
		return 0;
	}
}

function t2_fixture() {
	Commerce\release_all();
	$GLOBALS['wpdb'] = new T2_Db();
	$id = tt_fixture();
	$GLOBALS['t_posts'][ $id ]->post_status = 'publish';
	$GLOBALS['t_meta'][ $id ]['_casa_start'] = '2099-11-20 21:00:00';
	$GLOBALS['t_meta'][ $id ]['_casa_access_mode'] = 'tickets';
	$GLOBALS['t_options'][ Commerce\RESERVATION_SCHEMA_OPTION ] = Commerce\RESERVATION_SCHEMA;
	return $id;
}
function t2_key() { return wp_generate_uuid4(); }
function t2_error( $code, $result, $message ) { t_ok( is_wp_error( $result ) && 'casa_tickets_' . $code === $result->get_error_code(), $message ); }

t_group( 'T2/reservation admission and replay' );
$id = t2_fixture();
$first = tt_save( $id, 0, tt_fields( array( 'capacity' => '8', 'active' => '1' ) ) );
$second = tt_save( $id, 0, tt_fields( array( 'name' => 'Anticipada', 'capacity' => '8', 'active' => '1' ) ) );
t_ok( ! is_wp_error( $first ) && ! is_wp_error( $second ), 'two active T1 types configured' );
$a = $first['type_id']; $b = $second['type_id'];
$now = strtotime( '2030-01-01 00:00:00 UTC' );
$key = t2_key();
$one = Commerce\reserve( $id, array( $a => 6, $b => 4 ), $key, $now );
t_ok( ! is_wp_error( $one ) && 'checkout_active' === $one['status'], 'vector admitted as one reservation' );
t_eq( $now + 1200, $one['expires_at'], '20 minute fixed server expiry' );
t_eq( true, Commerce\reserve( $id, array( $b => 4, $a => 6 ), $key, $now + 60 )['replayed'], 'same key and vector replayed' );
t_eq( 1, count( $GLOBALS['wpdb']->rows ), 'replay never inserts' );
t2_error( 'conflict', Commerce\reserve( $id, array( $a => 5 ), $key, $now ), 'same key different vector rejected' );
t2_error( 'quantity', Commerce\reserve( $id, array( $a => 7, $b => 4 ), t2_key(), $now ), 'aggregate ten maximum enforced' );
t_eq( 10, Commerce\reservation_held( $GLOBALS['wpdb']->rows, $now )['global'], 'both types count toward one global hold' );

t_group( 'T2/type and global capacity' );
t2_error( 'capacity', Commerce\reserve( $id, array( $a => 3 ), t2_key(), $now ), 'per-type remaining stock excludes hold' );
$GLOBALS['t_meta'][ $id ]['_casa_capacity'] = 10;
t2_error( 'capacity', Commerce\reserve( $id, array( $b => 1 ), t2_key(), $now ), 'global capacity overrides summed type stock' );
t_eq( false, Commerce\zero_consumption( Commerce\parent_product( $id ) ), 'T1 stock edits stop when ledger has history' );

t_group( 'T2/expiry and unknown payment' );
t_eq( 'expired', Commerce\reserve( $id, array( $a => 6, $b => 4 ), $key, $now + 1200 )['status'], 'expired retry never extends checkout' );
t_eq( 0, Commerce\reservation_held( $GLOBALS['wpdb']->rows, $now + 1200 )['global'], 'expired active hold is excluded immediately' );
t_eq( 1, Commerce\expire_reservation( $id, $one['id'], $now + 1200 ), 'worker records expiry once' );
t_eq( 0, Commerce\expire_reservation( $id, $one['id'], $now + 1200 ), 'worker retry has no effect' );
$two_key = t2_key();
$two = Commerce\reserve( $id, array( $a => 6, $b => 4 ), $two_key, $now + 1200 );
t_ok( ! is_wp_error( $two ), 'expired capacity may be reused' );
$attempt_key = t2_key();
$pending = Commerce\retain_unknown_payment( $id, $two['id'], $two_key, $attempt_key, $now + 1201 );
t_eq( 'payment_pending', $pending['status'], 'unknown payment retains hold' );
t_eq( 0, Commerce\expire_reservation( $id, $two['id'], $now + 2400 ), 'worker cannot expire unknown payment' );
t_eq( 10, Commerce\reservation_held( $GLOBALS['wpdb']->rows, $now + 3600 )['global'], 'pending hold survives original expiry' );
t2_error( 'capacity', Commerce\reserve( $id, array( $a => 1 ), t2_key(), $now + 3600 ), 'unknown outcome cannot oversell' );

t_group( 'T2/payment lifecycle and owner key' );
t2_error( 'owner', Commerce\record_payment_outcome( $id, $two['id'], t2_key(), $attempt_key, 'paid', 'receipt-1', $now + 3601 ), 'different owner cannot settle' );
$paid = Commerce\record_payment_outcome( $id, $two['id'], $two_key, $attempt_key, 'paid', 'receipt-1', $now + 3601 );
t_eq( 'paid', $paid['status'], 'verified adapter outcome transitions pending to paid' );
t_eq( true, Commerce\record_payment_outcome( $id, $two['id'], $two_key, $attempt_key, 'paid', 'receipt-1', $now + 3602 )['replayed'], 'paid result idempotent' );
t_eq( 10, Commerce\reservation_held( $GLOBALS['wpdb']->rows, $now + 3602 )['global'], 'paid capacity retained as sold occupancy' );
t2_error( 'conflict', Commerce\record_payment_outcome( $id, $two['id'], $two_key, $attempt_key, 'failed', 'receipt-2', $now + 3602 ), 'late failure cannot undo paid state' );
$refunded = Commerce\record_confirmed_refund( $id, $two['id'], $two_key, 'refund-1', $now + 3603 );
t2_error( 'refund_evidence', $refunded, 'bare refund reference cannot establish gateway evidence' );
t_eq( 10, Commerce\reservation_held( $GLOBALS['wpdb']->rows, $now + 3604 )['global'], 'unverified refund keeps capacity occupied' );
$mixed = array( (object) array( 'id' => 999, 'status' => 'paid', 'expires_at' => 0,
	'quantities' => wp_json_encode( array( $a => 2, $b => 1 ) ) ) );
$partial = Commerce\reservation_held( $mixed, $now, array( 999 => array( $a => 1 ) ) );
t_eq( 2, $partial['global'], 'confirmed partial refund restores one event place' );
t_eq( 1, $partial['types'][ $a ], 'confirmed partial refund restores only selected ticket type' );
t_eq( 1, $partial['types'][ $b ], 'unaffected ticket type remains occupied' );
t2_error( 'ledger', Commerce\reservation_held( $mixed, $now, array( 999 => array( $a => 3 ) ) ), 'over-refund freezes capacity' );

t_group( 'T2/interrupted write' );
$id = t2_fixture();
$created = tt_save( $id, 0, tt_fields( array( 'capacity' => '1', 'active' => '1' ) ) );
$GLOBALS['wpdb']->lose_insert_response = true;
$key = t2_key();
$lost = Commerce\reserve( $id, array( $created['type_id'] => 1 ), $key, $now );
t2_error( 'uncertain', $lost, 'lost insert receipt is not success' );
$retry = Commerce\reserve( $id, array( $created['type_id'] => 1 ), $key, $now + 1 );
t_ok( ! is_wp_error( $retry ) && $retry['replayed'], 'same key recovers committed insert' );
t_eq( 1, count( $GLOBALS['wpdb']->rows ), 'recovery inserts no duplicate' );
$bound = Commerce\bind_reservation_order( $id, $retry['id'], $key, 42 );
t_ok( is_array( $bound ) && ! $bound['replayed'], 'one order reference bound' );
t_eq( true, Commerce\bind_reservation_order( $id, $retry['id'], $key, 42 )['replayed'], 'order binding replays' );
t2_error( 'conflict', Commerce\bind_reservation_order( $id, $retry['id'], $key, 43 ), 'different order cannot replace binding' );
$GLOBALS['wpdb']->busy = true;
t2_error( 'busy', Commerce\reserve( $id, array( $created['type_id'] => 1 ), t2_key(), $now ), 'busy event lock fails closed' );


t_group( 'T9/selector reflects held type and global capacity' );
$id = t2_fixture();
$GLOBALS['t_meta'][ $id ]['_casa_capacity'] = 3;
$first = tt_save( $id, 0, tt_fields( array( 'name' => 'General', 'capacity' => '5', 'active' => '1', 'maximum' => '3' ) ) );
$second = tt_save( $id, 0, tt_fields( array( 'name' => 'Anticipada', 'capacity' => '5', 'active' => '1', 'maximum' => '3' ) ) );
$a = $first['type_id']; $b = $second['type_id'];
t_ok( ! is_wp_error( Commerce\reserve( $id, array( $a => 2 ), t2_key(), $now ) ), 'fixture hold consumes two of three event places' );
t_eq( false, Commerce\checkout_sales_enabled( $id ), 'closed public gate hides selector' );
remove_all_filters( 'casa_eventos/ticket_sales_available' );
add_filter( 'casa_eventos/ticket_sales_available', '__return_true' );
add_filter( 'casa_eventos/t3_checkout_enabled', '__return_true' );
$data = Commerce\checkout_selector_data( $id, $now );
t_ok( ! is_wp_error( $data ), 'selector reads a reconciled ledger' );
t_eq( 1, $data['global_available'], 'global availability excludes active hold' );
$by_id = array_column( $data['types'], null, 'id' );
t_eq( 1, $by_id[ $a ]['available'], 'held type respects global remainder' );
t_eq( 1, $by_id[ $b ]['maximum'], 'other type cannot exceed remaining global capacity' );
t_eq( 'ARS', $by_id[ $a ]['currency'], 'selector uses persisted type currency' );
$GLOBALS['t_meta'][ $id ]['_casa_capacity'] = 10;
$GLOBALS['tt_products'][ $b ]->update_meta_data( '_lcda_ticket_currency', 'USD' );
t2_error( 'currency', Commerce\reserve( $id, array( $a => 1, $b => 1 ), t2_key(), $now ), 'mixed currency rejected before another hold is inserted' );
t_eq( 1, count( $GLOBALS['wpdb']->rows ), 'mixed currency leaves ledger unchanged' );
remove_filter( 'casa_eventos/ticket_sales_available', '__return_true' );
remove_filter( 'casa_eventos/t3_checkout_enabled', '__return_true' );

t_group( 'T10/reservation price and setting snapshot' );
$id = t2_fixture();
$type = tt_save( $id, 0, tt_fields( array( 'price' => '10000,00', 'capacity' => '4', 'active' => '1' ) ) );
$GLOBALS['t_options'][ Commerce\SERVICE_CHARGE_OPTION ] = '15.00';
$key = t2_key();
$session = str_repeat( 'a', 64 );
$held = Commerce\reserve( $id, array( $type['type_id'] => 2 ), $key, $now, $session );
t_ok( ! is_wp_error( $held ), 'guest holds two tickets without an order or payment' );
$snapshot = json_decode( $GLOBALS['wpdb']->rows[0]->snapshot, true );
t_eq( '15.00', $snapshot['_pricing']['service_charge_percent'], 'server setting is frozen in reservation' );
t_eq( '10000.00', $snapshot[ $type['type_id'] ]['price'], 'per-ticket base price stays in snapshot' );
$GLOBALS['t_options'][ Commerce\SERVICE_CHARGE_OPTION ] = '20.00';
t_eq( true, Commerce\reserve( $id, array( $type['type_id'] => 2 ), $key, $now + 1, $session )['replayed'], 'retry reuses original reservation' );
t_eq( '15.00', json_decode( $GLOBALS['wpdb']->rows[0]->snapshot, true )['_pricing']['service_charge_percent'], 'setting change cannot reprice the hold' );
t_eq( false, Commerce\checkout_sales_enabled( $id ), 'public sales remain closed by default' );

/** Small Woo order doubles verify the reserved amount is required before handoff. */
if ( ! function_exists( 'wc_format_decimal' ) ) {
	function wc_format_decimal( $value, $decimals = 2 ) { return number_format( (float) $value, $decimals, '.', '' ); }
}
if ( ! function_exists( 'wc_get_price_excluding_tax' ) ) {
	function wc_get_price_excluding_tax( $type, $args ) { return wc_format_decimal( (float) $args['price'] * $args['qty'] ); }
}
$row = $GLOBALS['wpdb']->rows[0];
$line = new class( $type['type_id'], $snapshot[ $type['type_id'] ] ) {
	private $id; private $snapshot;
	public function __construct( $id, $snapshot ) { $this->id = $id; $this->snapshot = $snapshot; }
	public function get_variation_id() { return $this->id; }
	public function get_quantity() { return 2; }
	public function get_meta( $key ) { return '_lcda_ticket_unit_price' === $key ? $this->snapshot['price'] : ''; }
	public function get_name() { return $this->snapshot['name']; }
	public function get_total() { return '20000.00'; }
	public function get_subtotal() { return '20000.00'; }
};
$fee = new class {
	public function get_meta( $key ) { return '_lcda_component' === $key ? 'lcda-ticket-service-charge' : ''; }
	public function get_total() { return '3000.00'; }
};
$order = new class( $row, $line, $fee ) {
	private $row; private $line; private $fee;
	public $total = '23000.00';
	public function __construct( $row, $line, $fee ) { $this->row = $row; $this->line = $line; $this->fee = $fee; }
	public function get_created_via() { return 'lcda-ticket'; }
	public function get_status() { return 'pending'; }
	public function get_currency() { return 'ARS'; }
	public function get_total() { return $this->total; }
	public function get_items( $kind ) { return 'fee' === $kind ? array( $this->fee ) : array( $this->line ); }
	public function get_meta( $key ) {
		$values = array( '_lcda_ticket_event_id' => $this->row->event_id, '_lcda_ticket_reservation_id' => $this->row->id,
			'_lcda_ticket_request_hash' => $this->row->request_hash, '_lcda_ticket_session_hash' => $this->row->session_hash,
			'_lcda_ticket_buyer_hash' => str_repeat( 'b', 64 ), '_lcda_ticket_base_subtotal' => '20000.00',
			'_lcda_ticket_service_charge_percent' => '15.00', '_lcda_ticket_service_charge_amount' => '3000.00',
			'_lcda_ticket_buyer_total' => '23000.00', '_lcda_ticket_artist_allocation' => '14000.00',
			'_lcda_ticket_venue_allocation' => '6000.00' );
		return $values[ $key ] ?? '';
	}
};
t_eq( true, Commerce\checkout_order_matches( $order, $row, str_repeat( 'b', 64 ) ), 'Woo line, fee, total and snapshots reconcile' );
$order->total = '20000.00';
t_eq( false, Commerce\checkout_order_matches( $order, $row, str_repeat( 'b', 64 ) ), 'missing fee in buyer total blocks handoff' );

$refund_item = static function ( $source_id, $total, $quantity, $kind ) {
	return new class( $source_id, $total, $quantity, $kind ) {
		private $source_id; private $total; private $quantity; private $kind;
		public function __construct( $source_id, $total, $quantity, $kind ) {
			$this->source_id = $source_id; $this->total = $total; $this->quantity = $quantity; $this->kind = $kind;
		}
		public function get_meta( $key ) { return '_refunded_item_id' === $key ? $this->source_id : ''; }
		public function get_total() { return $this->total; }
		public function get_quantity() { return $this->quantity; }
		public function is_type( $kind ) { return $kind === $this->kind; }
	};
};
$refund = static function ( $items ) {
	return new class( $items ) {
		private $items;
		public function __construct( $items ) { $this->items = $items; }
		public function get_items( $types ) { return $this->items; }
	};
};
$partial_selection = array( 'line_items' => array( 11 => array( 'qty' => 1, 'refund_total' => '100.00' ),
	22 => array( 'qty' => 0, 'refund_total' => '15.00' ) ) );
$partial_items = array( $refund_item( 11, '-100.00', -1, 'line_item' ), $refund_item( 22, '-15.00', 0, 'fee' ) );
t_eq( true, Commerce\refund_woo_matches_selection( $refund( $partial_items ), $partial_selection ), 'partial Woo refund includes proportional fee' );
t_eq( false, Commerce\refund_woo_matches_selection( $refund( array( $partial_items[0] ) ), $partial_selection ), 'partial refund without fee fails reconciliation' );
$full_selection = array( 'line_items' => array( 11 => array( 'qty' => 2, 'refund_total' => '200.00' ),
	22 => array( 'qty' => 0, 'refund_total' => '30.00' ) ) );
t_eq( true, Commerce\refund_woo_matches_selection( $refund( array( $refund_item( 11, '-200.00', -2, 'line_item' ),
	$refund_item( 22, '-30.00', 0, 'fee' ) ) ), $full_selection ), 'full Woo refund includes entire service charge' );

if ( ! function_exists( 'wc_get_order' ) ) {
	function wc_get_order( $id ) { return $GLOBALS['t10_order'] ?? null; }
}
$GLOBALS['t10_order'] = $order;
$GLOBALS['t_options'][ Commerce\TICKET_SCHEMA_OPTION ] = Commerce\TICKET_SCHEMA;
t2_error( 'ticket_unpaid', Commerce\paid_ticket_source( 123 ), 'pending order cannot issue tickets' );
unset( $GLOBALS['t10_order'] );
