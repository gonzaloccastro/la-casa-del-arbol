<?php
/** T4-B2.1: server-side verification and retryable settlement of one persisted attempt. */
namespace CasaEventos\Commerce;
use CasaEventos\Core;
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** An adapter must authenticate its own server-to-server query and bind identity to this site. */
interface Trusted_Payment_Gateway extends Payment_Gateway {
	public function identity();
	public function query_verified( array $attempt );
}

/** No browser or callback payload is accepted as payment evidence. */
function verified_payment_evidence( $gateway, $attempt, $evidence ) {
	if ( ! $gateway instanceof Trusted_Payment_Gateway || ! is_array( $evidence ) ) { return false; }
	$identity = $gateway->identity();
	if ( ! is_array( $identity ) || ! is_string( $identity['merchant_id'] ?? null ) || '' === $identity['merchant_id']
		|| ! is_string( $identity['site_id'] ?? null ) || '' === $identity['site_id'] ) { return false; }
	foreach ( array( 'merchant_id', 'site_id' ) as $key ) {
		if ( ! is_string( $evidence[ $key ] ?? null ) || ! hash_equals( $identity[ $key ], $evidence[ $key ] ) ) { return false; }
	}
	foreach ( array( 'attempt_key', 'merchant_reference' ) as $key ) {
		if ( ! is_string( $evidence[ $key ] ?? null ) || ! hash_equals( (string) $attempt->$key, $evidence[ $key ] ) ) { return false; }
	}
	return true === ( $evidence['verified'] ?? null )
		&& (int) ( $evidence['event_id'] ?? 0 ) === (int) $attempt->event_id
		&& (int) ( $evidence['reservation_id'] ?? 0 ) === (int) $attempt->reservation_id
		&& (int) ( $evidence['order_id'] ?? 0 ) === (int) $attempt->order_id
		&& is_int( $evidence['amount_minor'] ?? null ) && $evidence['amount_minor'] === (int) $attempt->amount_minor
		&& 'ARS' === $attempt->currency && 'ARS' === ( $evidence['currency'] ?? null )
		&& in_array( $evidence['status'] ?? null, array( 'approved', 'declined', 'unknown' ), true )
		&& ( 'unknown' === $evidence['status'] || ( is_string( $evidence['transaction_id'] ?? null )
			&& '' !== $evidence['transaction_id'] && strlen( $evidence['transaction_id'] ) <= 100 ) );
}

function payment_reconciliation_incident( $attempt, $order, $code ) {
	payment_attempt_audit( $code, $attempt->id, $attempt->event_id, $attempt->order_id );
	if ( $order && method_exists( $order, 'add_order_note' ) ) {
		$order->add_order_note( 'LCDA payment reconciliation: ' . $code );
	}
}

/** Query the existing reference only. Never initiates, retries a charge, or trusts a supplied result. */
function reconcile_payment_attempt( $event_id, $attempt_key, Trusted_Payment_Gateway $gateway ) {
	global $wpdb;
	$event_id = integer_value( $event_id, 1 );
	if ( null === $event_id || ! is_string( $attempt_key )
		|| ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $attempt_key ) ) {
		return error( 'payment_request', 'El intento no es valido.' );
	}
	if ( ! available() || (int) get_option( PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) !== PAYMENT_ATTEMPT_SCHEMA ) {
		return error( 'payment_schema', 'La conciliacion no esta disponible.' );
	}
	$owned_before = ! empty( $GLOBALS['lcda_config_locks'][ $event_id ] );
	$lock = acquire( $event_id );
	if ( is_wp_error( $lock ) ) { return $lock; }
	try {
		$attempt = payment_attempt_row( $attempt_key );
		if ( is_wp_error( $attempt ) || ! $attempt || (int) $attempt->event_id !== $event_id ) {
			return error( 'payment_request', 'El intento no existe.' );
		}
		$reservation = reservation_by_id( $event_id, (int) $attempt->reservation_id );
		$order = wc_get_order( (int) $attempt->order_id );
		if ( is_wp_error( $reservation ) || ! $reservation || ! $order
			|| (int) $reservation->order_id !== (int) $attempt->order_id
			|| ! checkout_order_matches( $order, $reservation, (string) $order->get_meta( '_lcda_ticket_buyer_hash' ), null )
			|| 'ARS' !== $order->get_currency() || 2 !== (int) wc_get_price_decimals()
			|| ars_minor( (string) $order->get_total() ) !== (int) $attempt->amount_minor ) {
			return error( 'payment_mismatch', 'El intento, pedido o importe requiere revision.' );
		}
		if ( ! in_array( $attempt->status, array( 'unknown', 'reconciliation_required', 'approved', 'declined', 'manual_resolution' ), true ) ) {
			return error( 'payment_pending', 'El intento aun no fue enviado.' );
		}
		if ( 'manual_resolution' === $attempt->status ) { return error( 'payment_manual', 'El intento requiere resolucion manual.' ); }
		$evidence = $gateway->query_verified( payment_attempt_result( $attempt, true ) );
		if ( ! verified_payment_evidence( $gateway, $attempt, $evidence ) ) {
			payment_reconciliation_incident( $attempt, $order, 'invalid_evidence' );
			return error( 'payment_evidence', 'La evidencia del procesador no coincide.' );
		}
		if ( ! hash_equals( (string) $reservation->attempt_hash, hash( 'sha256', $attempt_key ) ) ) {
			if ( 'approved' === $evidence['status'] ) {
				payment_reconciliation_incident( $attempt, $order, 'late_approval' );
				$incident = $wpdb->query( $wpdb->prepare( 'UPDATE ' . payment_attempts_table() . " SET status = 'manual_resolution', updated_gmt = %s WHERE id = %d AND status IN ('unknown','reconciliation_required','declined') AND IS_USED_LOCK(%s) = CONNECTION_ID()",
					gmdate( 'Y-m-d H:i:s' ), (int) $attempt->id, lock_name( $event_id ) ) );
				if ( 1 !== $incident ) { return error( 'payment_uncertain', 'La incidencia requiere reintento.' ); }
			}
			return error( 'payment_manual', 'El intento anterior requiere resolucion manual.' );
		}
		if ( 'unknown' === $evidence['status'] ) {
			if ( 'unknown' === $attempt->status ) { mark_payment_attempt_reconciliation_required( $event_id, $attempt_key ); }
			return error( 'payment_uncertain', 'El procesador aun no confirma el resultado.' );
		}
		if ( 'approved' === $evidence['status'] && 'declined' === $attempt->status ) {
			payment_reconciliation_incident( $attempt, $order, 'late_approval' );
			$incident = $wpdb->query( $wpdb->prepare( 'UPDATE ' . payment_attempts_table() . " SET status = 'manual_resolution', updated_gmt = %s WHERE id = %d AND status = 'declined' AND IS_USED_LOCK(%s) = CONNECTION_ID()",
				gmdate( 'Y-m-d H:i:s' ), (int) $attempt->id, lock_name( $event_id ) ) );
			if ( 1 !== $incident ) { return error( 'payment_uncertain', 'La incidencia requiere reintento.' ); }
			return error( 'payment_manual', 'El pago tardio requiere resolucion manual.' );
		}
		if ( 'declined' === $evidence['status'] && 'approved' === $attempt->status ) {
			payment_reconciliation_incident( $attempt, $order, 'conflicting_result' );
			return error( 'payment_manual', 'El resultado contradictorio requiere revision.' );
		}
		if ( ! in_array( $reservation->status, array( 'payment_pending', 'paid' ), true ) ) {
			payment_reconciliation_incident( $attempt, $order, 'late_approval' );
			$incident = $wpdb->query( $wpdb->prepare( 'UPDATE ' . payment_attempts_table() . " SET status = 'manual_resolution', updated_gmt = %s WHERE id = %d AND status IN ('unknown','reconciliation_required') AND IS_USED_LOCK(%s) = CONNECTION_ID()",
				gmdate( 'Y-m-d H:i:s' ), (int) $attempt->id, lock_name( $event_id ) ) );
			if ( 1 !== $incident ) { return error( 'payment_uncertain', 'La incidencia requiere reintento.' ); }
			return error( 'payment_manual', 'La reserva liberada requiere resolucion manual.' );
		}
		$evidence_key = hash( 'sha256', wp_json_encode( array( $evidence['merchant_id'], $evidence['site_id'], $attempt->merchant_reference, $evidence['transaction_id'] ) ) );
		if ( 'approved' === $evidence['status'] ) {
			$event = Core\Event::get( $event_id );
			$cancelled = ! $event || $event->is_cancelled();
			$already_paid = (bool) $order->get_date_paid();
			if ( $already_paid ? ( ! in_array( $order->get_status(), array( 'processing', 'completed' ), true )
				|| ! hash_equals( (string) $order->get_transaction_id(), $evidence['transaction_id'] ) )
				: ! in_array( $order->get_status(), array( 'pending', 'on-hold' ), true ) ) {
				return error( 'payment_manual', 'El estado del pedido requiere revision.' );
			}
			$result = record_payment_outcome_for_hash( $event_id, $reservation->id, $reservation->request_hash, $attempt_key, 'paid', $evidence_key );
			if ( is_wp_error( $result ) ) { return $result; }
			if ( ! $already_paid ) { $order->payment_complete( $evidence['transaction_id'] ); }
			if ( ! $order->get_date_paid() || ! in_array( $order->get_status(), array( 'processing', 'completed' ), true )
				|| ! hash_equals( (string) $order->get_transaction_id(), $evidence['transaction_id'] ) ) {
				return error( 'payment_uncertain', 'El pedido pagado requiere conciliacion.' );
			}
			$tickets = issue_paid_reservation_tickets( $event_id, $reservation->id, $order->get_id(), hash( 'sha256', $evidence_key ) );
			if ( is_wp_error( $tickets ) ) { return $tickets; }
			if ( $cancelled && ! $already_paid ) {
				payment_reconciliation_incident( $attempt, $order, 'paid_cancelled_event_manual_refund_review' );
			}
		} else {
			if ( 'paid' === $reservation->status ) { return error( 'payment_manual', 'Un rechazo no puede revertir un pago.' ); }
			$result = record_payment_outcome_for_hash( $event_id, $reservation->id, $reservation->request_hash, $attempt_key, 'failed', $evidence_key );
			if ( is_wp_error( $result ) ) { return $result; }
		}
		if ( ! in_array( $attempt->status, array( 'approved', 'declined' ), true ) ) {
			$target = 'approved' === $evidence['status'] ? 'approved' : 'declined';
			$slot = 'approved' === $target ? '1' : 'NULL';
			$updated = $wpdb->query( $wpdb->prepare( 'UPDATE ' . payment_attempts_table() . " SET status = %s, active_slot = $slot, updated_gmt = %s WHERE id = %d AND status IN ('unknown','reconciliation_required') AND IS_USED_LOCK(%s) = CONNECTION_ID()",
				$target, gmdate( 'Y-m-d H:i:s' ), (int) $attempt->id, lock_name( $event_id ) ) );
			if ( 1 !== $updated ) { return error( 'payment_uncertain', 'El intento requiere conciliacion.' ); }
		}
		if ( 'declined' === $evidence['status'] ) {
			try { queue_buyer_incident_notice( $order->get_id(), 'payment_rejected' ); }
			catch ( \Throwable $exception ) { /* Buyer mail cannot alter financial reconciliation. */ }
		}
		return array( 'status' => $evidence['status'], 'replayed' => ! empty( $result['replayed'] ),
			'order_id' => (int) $attempt->order_id, 'admission' => ! ( 'approved' === $evidence['status'] && ! empty( $cancelled ) ) );
	} catch ( \Throwable $exception ) { return error( 'payment_uncertain', 'La conciliacion requiere reintento.' ); }
	finally { if ( ! $owned_before ) { release( $event_id ); } }
}
