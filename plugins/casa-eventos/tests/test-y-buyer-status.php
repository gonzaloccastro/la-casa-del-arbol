<?php
/** Buyer status decisions and session expiry without a WordPress runtime. */
use CasaEventos\Commerce;

t_group( 'Buyer status access' );
$now = 2000000000;
$row = (object) array( 'session_hash' => str_repeat( 'a', 64 ), 'created_at' => $now - 60,
	'status' => 'checkout_active', 'expires_at' => $now + 120 );
t_ok( Commerce\buyer_access_valid( $row, str_repeat( 'a', 64 ), $now ), 'original guest session can inspect purchase' );
t_ok( ! Commerce\buyer_access_valid( $row, str_repeat( 'b', 64 ), $now ), 'foreign session cannot inspect purchase' );
t_ok( ! Commerce\buyer_access_valid( $row, '', $now ), 'missing session cannot inspect purchase' );
t_ok( ! Commerce\buyer_access_valid( $row, str_repeat( 'a', 64 ), $now + Commerce\BUYER_STATUS_LIFETIME + 1 ), 'access expires' );

t_group( 'Buyer state wording' );
t_eq( 'pending', Commerce\buyer_status_state( $row, null, null, array(), array(), $now ), 'unpaid order is pending' );
$row->status = 'payment_pending';
t_eq( 'verification', Commerce\buyer_status_state( $row, null, null, array( 'unknown' ), array(), $now ), 'uncertain payment is not approved' );
$row->status = 'failed';
t_eq( 'rejected', Commerce\buyer_status_state( $row, null, null, array( 'declined' ), array(), $now ), 'declined payment is rejected' );
$row->status = 'checkout_active';
$row->expires_at = $now - 1;
t_eq( 'expired', Commerce\buyer_status_state( $row, null, null, array(), array(), $now ), 'expired reservation is not payable' );
$row->status = 'paid';
t_eq( 'refund_pending', Commerce\buyer_status_state( $row, null, null, array(), array( 'requested' ), $now ), 'refund request is not complete' );
t_eq( 'review', Commerce\buyer_status_state( $row, null, null, array(), array( 'confirmed' ), $now ), 'unreconciled refund is not verified' );
$cancelled = new class { public function is_cancelled() { return true; } };
t_eq( 'cancelled', Commerce\buyer_status_state( $row, null, $cancelled, array(), array(), $now ), 'cancelled event suppresses admission state' );
