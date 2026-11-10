<?php
/** T4-B2.1: trusted query, envelope checks, late results and interrupted settlement. */
use CasaEventos\Commerce;

class T4_Verified_Gateway implements Commerce\Trusted_Payment_Gateway {
	public $result = array();
	public $queries = 0;
	public function identity() { return array( 'merchant_id' => 'merchant-1', 'site_id' => 'site-1' ); }
	public function query_verified( array $attempt ) { ++$this->queries; return $this->result; }
	public function initiate( array $attempt, array $payment_method ) { throw new Exception( 'no charge in reconciliation' ); }
	public function query( array $attempt ) { throw new Exception( 'use authenticated query' ); }
	public function refund( array $request ) { throw new Exception( 'no refund in reconciliation' ); }
}

class T4_Reconciliation_Order {
	private $base;
	public $status = 'pending';
	public $paid = false;
	public $transaction_id = '';
	public $notes = array();
	public $completions = 0;
	public function __construct( $base ) { $this->base = $base; }
	public function get_id() { return $this->base->get_id(); }
	public function get_created_via() { return $this->base->get_created_via(); }
	public function get_status() { return $this->status; }
	public function get_currency() { return $this->base->get_currency(); }
	public function get_total() { return $this->base->get_total(); }
	public function get_items( $kind ) { return $this->base->get_items( $kind ); }
	public function get_meta( $key ) { return $this->base->get_meta( $key ); }
	public function get_date_paid() { return $this->paid; }
	public function get_transaction_id() { return $this->transaction_id; }
	public function payment_complete( $id ) { ++$this->completions; $this->transaction_id = $id; $this->paid = true; $this->status = 'processing'; }
	public function add_order_note( $note ) { $this->notes[] = $note; }
}

t_group( 'T4-B2.1/verified server query' );
$attempt = $GLOBALS['wpdb']->attempts[0];
$order = new T4_Reconciliation_Order( $GLOBALS['t10_order'] );
$GLOBALS['t10_order'] = $order;
$gateway = new T4_Verified_Gateway();
$evidence = array( 'verified' => true, 'event_id' => (int) $attempt->event_id,
	'reservation_id' => (int) $attempt->reservation_id, 'order_id' => (int) $attempt->order_id,
	'attempt_key' => $attempt->attempt_key, 'merchant_reference' => $attempt->merchant_reference,
	'amount_minor' => (int) $attempt->amount_minor, 'currency' => 'ARS', 'merchant_id' => 'merchant-1',
	'site_id' => 'site-1', 'status' => 'approved', 'transaction_id' => 'tx-1' );
t_eq( true, Commerce\verified_payment_evidence( $gateway, $attempt, $evidence ), 'full verified envelope accepted' );
foreach ( array( 'verified' => false, 'order_id' => 999, 'reservation_id' => 999, 'event_id' => 999,
	'attempt_key' => 'wrong', 'merchant_reference' => 'wrong', 'amount_minor' => 22999,
	'currency' => 'USD', 'merchant_id' => 'wrong', 'site_id' => 'wrong', 'status' => 'pending',
	'transaction_id' => '' ) as $key => $wrong ) {
	$bad = $evidence;
	$bad[ $key ] = $wrong;
	t_eq( false, Commerce\verified_payment_evidence( $gateway, $attempt, $bad ), 'reject mismatched ' . $key );
}
$gateway->result = $evidence;
$gateway->result['verified'] = false;
t2_error( 'payment_evidence', Commerce\reconcile_payment_attempt( $attempt->event_id, $attempt->attempt_key, $gateway ), 'unverified result cannot settle' );
t_eq( 'payment_pending', $GLOBALS['wpdb']->rows[0]->status, 'invalid evidence leaves T2 unchanged' );
$gateway->result = $evidence;
$gateway->result['status'] = 'unknown';
t2_error( 'payment_uncertain', Commerce\reconcile_payment_attempt( $attempt->event_id, $attempt->attempt_key, $gateway ), 'unknown result retains hold' );
t_eq( 'payment_pending', $GLOBALS['wpdb']->rows[0]->status, 'unknown result retains inventory' );
$gateway->result = $evidence;
$order->status = 'processing';
$order->paid = true;
$order->transaction_id = 'other-transaction';
t2_error( 'payment_manual', Commerce\reconcile_payment_attempt( $attempt->event_id, $attempt->attempt_key, $gateway ), 'unrelated paid Woo transaction is blocked before T2 transition' );
t_eq( 'payment_pending', $GLOBALS['wpdb']->rows[0]->status, 'unrelated Woo payment cannot mark T2 paid' );
$order->status = 'pending';
$order->paid = false;
$order->transaction_id = '';
t2_error( 'ticket_schema', Commerce\reconcile_payment_attempt( $attempt->event_id, $attempt->attempt_key, $gateway ), 'ticket write interruption is retryable' );
t_eq( 'paid', $GLOBALS['wpdb']->rows[0]->status, 'verified approval uses T2 paid transition' );
t_eq( 1, $order->completions, 'Woo payment completed once' );
t2_error( 'ticket_schema', Commerce\reconcile_payment_attempt( $attempt->event_id, $attempt->attempt_key, $gateway ), 'retry reaches missing ticket write without a second payment' );
t_eq( 1, $order->completions, 'replay does not complete Woo twice' );

t_group( 'T4-B2.1/late approval' );
$GLOBALS['wpdb']->rows[0]->status = 'expired';
$GLOBALS['wpdb']->rows[0]->payment_hash = '';
$GLOBALS['wpdb']->rows[0]->attempt_hash = hash( 'sha256', wp_generate_uuid4() );
$attempt->status = 'declined';
$gateway->result = $evidence;
t2_error( 'payment_manual', Commerce\reconcile_payment_attempt( $attempt->event_id, $attempt->attempt_key, $gateway ), 'late approval cannot restore released inventory' );
t_eq( 'expired', $GLOBALS['wpdb']->rows[0]->status, 'late approval does not mint another reservation' );
t_eq( 1, $order->completions, 'late approval does not complete order again' );
t_ok( in_array( 'LCDA payment reconciliation: late_approval', $order->notes, true ), 'late approval leaves fixed audit note' );
t_eq( 'manual_resolution', $attempt->status, 'late approval is durably classified for manual resolution' );

t_group( 'T4-B2.1/confirmed rejection' );
$GLOBALS['wpdb']->rows[0]->status = 'payment_pending';
$GLOBALS['wpdb']->rows[0]->payment_hash = '';
$GLOBALS['wpdb']->rows[0]->attempt_hash = hash( 'sha256', $attempt->attempt_key );
$attempt->status = 'reconciliation_required';
$attempt->active_slot = 1;
$order->status = 'pending';
$order->paid = false;
$order->transaction_id = '';
$gateway->result = $evidence;
$gateway->result['status'] = 'declined';
$gateway->result['transaction_id'] = 'tx-declined';
$declined = Commerce\reconcile_payment_attempt( $attempt->event_id, $attempt->attempt_key, $gateway );
t_eq( 'declined', $declined['status'] ?? null, 'confirmed decline settles attempt' );
t_eq( 'checkout_active', $GLOBALS['wpdb']->rows[0]->status, 'confirmed decline releases hold during checkout window' );
t_eq( 'declined', $attempt->status, 'attempt records terminal rejection' );
t_eq( null, $attempt->active_slot, 'rejected attempt frees retry slot' );
t_eq( 1, $order->completions, 'rejection never completes Woo payment' );
