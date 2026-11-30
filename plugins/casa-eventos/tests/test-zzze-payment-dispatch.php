<?php
/** B2.3B-1 offline dispatch and irreversible claim fixtures. */
use CasaEventos\Commerce;

t_group( 'T4-B2.3B-1/durable dispatch' );
$db = $GLOBALS['wpdb'];
$row = $db->attempts[0];
$reservation = $db->rows[0];
$order = $GLOBALS['t10_order'];
$purchase = array( 'event_id' => (int) $row->event_id, 'reservation_id' => (int) $row->reservation_id,
	'request_key' => $request_key, 'session_secret' => $secret, 'attempt_key' => $row->attempt_key );
$method = array( 'token' => '12345678-1234-1234-1234-123456789abc', 'payment_method_id' => 1, 'bin' => '450799' );
$reply = array( 'id' => 971344, 'site_transaction_id' => $row->merchant_reference,
	'site_id' => '00020220', 'amount' => (int) $row->amount_minor, 'currency' => 'ARS',
	'payment_type' => 'single', 'sub_payments' => array(), 'status' => 'approved',
	'status_details' => array( 'error' => null ) );
$sent = array();
$response = t4_create_reply( 201, $reply );
$http = static function ( $url, $args ) use ( &$sent, &$response, $row ) {
	t_eq( false, ! empty( $GLOBALS['lcda_config_locks'][ $row->event_id ] ), 'no event lock spans HTTP dispatch' );
	$sent[] = array( $url, $args ); return $response;
};
$transport = new Commerce\Payway_Sandbox_Create( 'merchant-1', '00020220', str_repeat( 'x', 32 ), $http );
$reset = static function () use ( $row, $reservation, $order ) {
	$row->status = 'prepared'; $row->active_slot = 1; $row->dispatch_auth_hash = '';
	$reservation->status = 'payment_pending';
	$order->status = 'pending'; $order->paid = false; $order->transaction_id = '';
};
$reset();
$tickets_before = count( $db->tickets ?? array() );
$held_before = Commerce\reservation_held( $db->rows, time() + 3600 )['global'];
$result = Commerce\dispatch_payway_payment( $purchase, $method, $transport );
t_eq( 'reconciliation_required', $result['status'] ?? null, 'POST leaves attempt awaiting verified reconciliation' );
t_eq( 'acknowledged', $result['classification'] ?? null, 'POST reply is only an acknowledgement' );
t_eq( 1, count( $sent ), 'one POST after the durable claim and consumption' );
$sent_body = json_decode( $sent[0][1]['body'], true );
t_eq( $row->merchant_reference, $sent_body['site_transaction_id'], 'POST uses frozen reference' );
t_eq( (int) $row->amount_minor, $sent_body['amount'], 'POST uses frozen amount' );
t_eq( 'ARS', $sent_body['currency'], 'POST uses frozen currency' );
t_eq( '', $row->dispatch_auth_hash, 'authorization is consumed durably' );
t_eq( 'reconciliation_required', $row->status, 'uncertainty persists' );
t2_error( 'payment_pending', Commerce\dispatch_payway_payment( $purchase, $method, $transport ), 'sequential replay cannot dispatch' );
t_eq( 1, count( $sent ), 'replay makes no second POST' );
t_eq( 'pending', $order->get_status(), 'POST cannot complete Woo order' );
t_eq( $tickets_before, count( $db->tickets ?? array() ), 'POST cannot issue tickets' );
t_eq( $held_before, Commerce\reservation_held( $db->rows, time() + 3600 )['global'], 'POST cannot release stock' );
t_ok( ! str_contains( wp_json_encode( $result ), $method['token'] ), 'result excludes token' );
t_ok( ! str_contains( wp_json_encode( $result ), str_repeat( 'x', 32 ) ), 'result excludes private key' );

$reset();
$wrong = $purchase; $wrong['amount_minor'] = 1;
t2_error( 'payment_request', Commerce\dispatch_payway_payment( $wrong, $method, $transport ), 'caller amount rejected before claim' );
$wrong = $purchase; $wrong['merchant_reference'] = 'other';
t2_error( 'payment_request', Commerce\dispatch_payway_payment( $wrong, $method, $transport ), 'caller reference rejected before claim' );
$wrong = $purchase; $wrong['order_id'] = 999;
t2_error( 'payment_request', Commerce\dispatch_payway_payment( $wrong, $method, $transport ), 'caller order identity rejected before claim' );
$bad_method = $method; $bad_method['token'] = 'invalid';
t2_error( 'payment_request', Commerce\dispatch_payway_payment( $purchase, $bad_method, $transport ), 'bad token rejected before claim' );
t_eq( 'prepared', $row->status, 'preclaim failures leave attempt unsent' );
t_eq( 1, count( $sent ), 'preclaim failures make no POST' );
$original_expiry = $reservation->expires_at;
$reservation->expires_at = time() - 1;
t2_error( 'expired', Commerce\claim_payment_attempt_dispatch( $row->event_id, $row->reservation_id, $row->attempt_key ), 'expired prepared attempt cannot be sent' );
$reservation->expires_at = $original_expiry;
t_eq( 'prepared', $row->status, 'expired claim leaves attempt unsent' );
$order->status = 'completed';
t2_error( 'payment_amount', Commerce\claim_payment_attempt_dispatch( $row->event_id, $row->reservation_id, $row->attempt_key ), 'nonpending order cannot dispatch' );
$order->status = 'pending';

$claim = Commerce\claim_payment_attempt_dispatch( $row->event_id, $row->reservation_id, $row->attempt_key );
t_eq( 'unknown', $claim['status'] ?? null, 'claim is durable before dispatch' );
t_ok( preg_match( '/^[a-f0-9]{64}$/D', $claim['dispatch_secret'] ?? '' ) === 1, 'winner alone receives random secret' );
t2_error( 'payment_pending', Commerce\claim_payment_attempt_dispatch( $row->event_id, $row->reservation_id, $row->attempt_key ), 'competing claim loses' );
$public_attempt = $claim; unset( $public_attempt['dispatch_secret'] );
t_eq( null, $transport->create( $public_attempt, $method ), 'unknown row alone cannot authorize POST' );
t_eq( null, $transport->create( $public_attempt, $method, str_repeat( 'a', 64 ) ), 'forged authorization cannot dispatch' );
t_eq( 1, count( $sent ), 'claim crash or forged secret makes no POST' );
t_eq( 'acknowledged', $transport->create( $public_attempt, $method, $claim['dispatch_secret'] )['classification'] ?? null, 'claimed authorization can dispatch once' );
t_eq( 2, count( $sent ), 'one POST from the claim winner' );
t_eq( null, $transport->create( $public_attempt, $method, $claim['dispatch_secret'] ), 'consumed authorization cannot replay' );
t_eq( 2, count( $sent ), 'consumed replay makes no POST' );

$reset();
$stranded = Commerce\claim_payment_attempt_dispatch( $row->event_id, $row->reservation_id, $row->attempt_key );
$before = count( $sent );
Commerce\mark_payment_attempt_reconciliation_required( $row->event_id, $row->attempt_key );
$stranded_attempt = $stranded; unset( $stranded_attempt['dispatch_secret'] );
t_eq( null, $transport->create( $stranded_attempt, $method, $stranded['dispatch_secret'] ), 'crash before dispatch cannot be resumed by stale authority' );
t_eq( $before, count( $sent ), 'crash before network makes no POST' );
t_eq( 'reconciliation_required', $row->status, 'stranded claim remains for reconciliation' );
t_eq( '', $row->dispatch_auth_hash, 'reconciliation revokes stranded authorization' );

$reset();
$mismatch = $reply; $mismatch['amount']++;
$response = t4_create_reply( 201, $mismatch );
$before = count( $sent );
$outcome = Commerce\dispatch_payway_payment( $purchase, $method, $transport );
t_eq( 'uncertain', $outcome['classification'] ?? null, 'mismatched provider acknowledgement cannot settle' );
t_eq( $before + 1, count( $sent ), 'mismatched acknowledgement follows one POST' );
t2_error( 'payment_pending', Commerce\dispatch_payway_payment( $purchase, $method, $transport ), 'duplicate acknowledgement cannot cause dispatch' );
t_eq( $before + 1, count( $sent ), 'duplicate acknowledgement makes no second POST' );

foreach ( array( 429, 500 ) as $code ) {
	$reset(); $response = t4_create_reply( $code, array( 'error' => $method['token'] ) );
	$before = count( $sent );
	$outcome = Commerce\dispatch_payway_payment( $purchase, $method, $transport );
	t_eq( 'uncertain', $outcome['classification'] ?? null, 'HTTP ' . $code . ' is uncertain' );
	t_eq( $before + 1, count( $sent ), 'HTTP ' . $code . ' sends once' );
	t2_error( 'payment_pending', Commerce\dispatch_payway_payment( $purchase, $method, $transport ), 'HTTP ' . $code . ' replay blocked' );
}
$reset(); $response = new WP_Error( 'http_request_failed', 'timeout ' . $method['token'] );
$before = count( $sent );
$outcome = Commerce\dispatch_payway_payment( $purchase, $method, $transport );
t_eq( 'uncertain', $outcome['classification'] ?? null, 'timeout is uncertain' );
t_eq( $before + 1, count( $sent ), 'timeout sends once' );
t2_error( 'payment_pending', Commerce\dispatch_payway_payment( $purchase, $method, $transport ), 'timeout cannot retry' );
t_eq( $before + 1, count( $sent ), 'no second POST after timeout' );
$new_key = $purchase;
$new_key['attempt_key'] = wp_generate_uuid4();
t2_error( 'payment_pending', Commerce\dispatch_payway_payment( $new_key, $method, $transport ), 'new key cannot bypass uncertain active attempt' );
t_eq( $before + 1, count( $sent ), 'new key makes no second POST after timeout' );
t_eq( 'pending', $order->get_status(), 'failures never complete Woo order' );
t_eq( $tickets_before, count( $db->tickets ?? array() ), 'failures never issue tickets' );
