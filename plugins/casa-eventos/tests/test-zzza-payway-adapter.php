<?php
/** T4-B2.2A fields follow Payway PHP SDK V2.0.7 getters and official SDK response examples. */
use CasaEventos\Commerce;

class T4_Payway_Transport implements Commerce\Payway_Query_Transport {
	public $reply;
	public $queries = array();
	public function lookup( $reference ) { $this->queries[] = $reference; return $this->reply; }
}

t_group( 'T4-B2.2A/Payway normalization' );
$transport = new T4_Payway_Transport();
$gateway = new Commerce\Payway_Gateway( array( 'merchant_id' => 'merchant-1', 'site_id' => '00020220' ), $transport );
$attempt = array( 'event_id' => 1, 'reservation_id' => 2, 'order_id' => 3,
	'attempt_key' => '11111111-1111-1111-1111-111111111111',
	'merchant_reference' => 'LCDA-' . str_repeat( 'A', 32 ), 'amount_minor' => 2000, 'currency' => 'ARS' );
$payment = array( 'id' => 971344, 'site_transaction_id' => $attempt['merchant_reference'],
	'amount' => 2000, 'currency' => 'ars', 'status' => 'approved', 'site_id' => '00020220',
	'payment_type' => 'single', 'sub_payments' => array(), 'status_details' => array( 'error' => null ) );
$transport->reply = array( 'authenticated' => true, 'http_status' => 200,
	'merchant_id' => 'merchant-1', 'payment' => $payment );
$approved = $gateway->query_verified( $attempt );
t_eq( 'approved', $approved['status'] ?? null, 'documented approved response maps to approval' );
t_eq( '971344', $approved['transaction_id'] ?? null, 'Payway id is the transaction reference' );
t_eq( 2000, $approved['amount_minor'] ?? null, 'amount is unchanged ARS minor units' );
t_eq( true, Commerce\verified_payment_evidence( $gateway, (object) $attempt, $approved ), 'adapter evidence fits trusted reconciliation' );
t_eq( array( $attempt['merchant_reference'] ), $transport->queries, 'lookup uses persisted reference only' );

$transport->reply['payment']['status'] = 'rejected';
t_eq( 'declined', $gateway->query_verified( $attempt )['status'] ?? null, 'documented rejection maps to decline' );
foreach ( array( 'pending', 'processing', 'refunded', 'cancelled', 'APPROVED', '' ) as $status ) {
	$transport->reply['payment']['status'] = $status;
	t_eq( 'unknown', $gateway->query_verified( $attempt )['status'] ?? null, 'undocumented status stays unresolved: ' . $status );
}
$transport->reply['payment'] = $payment;
foreach ( array( 'site_transaction_id' => 'other', 'site_id' => 'other', 'amount' => 2001,
	'currency' => 'usd', 'status' => null, 'payment_type' => 'distributed',
	'sub_payments' => array( array( 'amount' => 2000 ) ) ) as $field => $wrong ) {
	$transport->reply['payment'] = $payment;
	$transport->reply['payment'][ $field ] = $wrong;
	t_eq( null, $gateway->query_verified( $attempt ), 'mismatched Payway field is unresolved: ' . $field );
}
$transport->reply['payment'] = $payment;
$transport->reply['payment']['id'] = null;
t_eq( 'unknown', $gateway->query_verified( $attempt )['status'] ?? null, 'missing transaction id never approves' );
$transport->reply['payment'] = $payment;
$transport->reply['payment']['status_details']['error'] = array( 'type' => 'api_error' );
t_eq( 'unknown', $gateway->query_verified( $attempt )['status'] ?? null, 'approval with error stays unresolved' );
$transport->reply['payment'] = $payment;
foreach ( array( 'authenticated' => false, 'http_status' => 202, 'merchant_id' => 'other' ) as $field => $wrong ) {
	$transport->reply = array( 'authenticated' => true, 'http_status' => 200,
		'merchant_id' => 'merchant-1', 'payment' => $payment );
	$transport->reply[ $field ] = $wrong;
	t_eq( null, $gateway->query_verified( $attempt ), 'transport proof is required: ' . $field );
}
try { $gateway->initiate( $attempt, array() ); t_ok( false, 'submission is inactive' ); }
catch ( LogicException $exception ) { t_ok( true, 'submission is inactive' ); }
try { $gateway->refund( array() ); t_ok( false, 'refund dispatch is inactive' ); }
catch ( LogicException $exception ) { t_ok( true, 'refund dispatch is inactive' ); }
$bad_attempt = $attempt;
$bad_attempt['order_id'] = 0;
$queries_before = count( $transport->queries );
t_eq( null, $gateway->query_verified( $bad_attempt ), 'invalid local identity is unresolved' );
t_eq( $queries_before, count( $transport->queries ), 'invalid attempt never reaches transport' );
