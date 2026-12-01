<?php
/** Buyer cancellation notice; Woo order meta is the per-order outbox. */
namespace CasaEventos\Commerce;
use CasaEventos\Core;
if ( ! defined( 'ABSPATH' ) ) { exit; }

const CANCEL_NOTICE_HOOK = 'casa_eventos/send_cancellation_notice';
const CANCEL_NOTICE_META = '_lcda_cancel_notice_state';

function buyer_mail_finish( $order, $meta, $hook, $args, $sent ) {
	$attempts_meta = $meta . '_attempts';
	$attempts = (int) $order->get_meta( $attempts_meta ) + 1;
	$order->update_meta_data( $attempts_meta, $attempts );
	$order->update_meta_data( $meta, $sent ? 'sent' : ( $attempts >= 3 ? 'blocked' : 'pending' ) );
	$order->save();
	if ( ! $sent && $attempts < 3 ) { wp_schedule_single_event( time() + 300, $hook, $args ); }
	return $sent;
}

function queue_cancellation_notice( $order_id ) {
	if ( ! available() ) { return false; }
	$order = wc_get_order( (int) $order_id );
	if ( ! $order || 'lcda-ticket' !== $order->get_created_via() || ! method_exists( $order, 'update_meta_data' ) ) { return false; }
	$event_id = (int) $order->get_meta( '_lcda_ticket_event_id' );
	$event = Core\Event::get( $event_id );
	if ( ! $event || ! $event->is_cancelled() ) { return false; }
	$state = (string) $order->get_meta( CANCEL_NOTICE_META );
	if ( in_array( $state, array( 'sending', 'sent', 'uncertain', 'blocked' ), true ) ) { return false; }
	if ( ! $state ) { $order->update_meta_data( CANCEL_NOTICE_META, 'pending' ); $order->save(); }
	if ( ! wp_next_scheduled( CANCEL_NOTICE_HOOK, array( (int) $order_id ) ) ) {
		return false !== wp_schedule_single_event( time() + 5, CANCEL_NOTICE_HOOK, array( (int) $order_id ) );
	}
	return true;
}

function queue_event_cancellation_notices( $event_id ) {
	global $wpdb;
	if ( ! available() || (int) get_option( RESERVATION_SCHEMA_OPTION, 0 ) !== RESERVATION_SCHEMA ) { return; }
	$order_ids = $wpdb->get_col( $wpdb->prepare( "SELECT order_id FROM " . reservation_table() . " WHERE event_id = %d AND status IN ('paid','refunded') AND order_id IS NOT NULL", (int) $event_id ) );
	if ( ! is_array( $order_ids ) || $wpdb->last_error ) { return; }
	foreach ( $order_ids as $order_id ) {
		try { queue_cancellation_notice( (int) $order_id ); }
		catch ( \Throwable $exception ) { /* One mail failure cannot interrupt event cancellation. */ }
	}
}
add_action( 'casa_eventos/event_cancelled', __NAMESPACE__ . '\\queue_event_cancellation_notices', 20, 1 );

function send_cancellation_notice( $order_id ) {
	if ( ! available() ) { return false; }
	$order = wc_get_order( (int) $order_id );
	$event_id = $order ? (int) $order->get_meta( '_lcda_ticket_event_id' ) : 0;
	if ( ! $event_id ) { return false; }
	$owned_before = ! empty( $GLOBALS['lcda_config_locks'][ $event_id ] );
	$lock = acquire( $event_id );
	if ( is_wp_error( $lock ) ) { return false; }
	try {
		$order = wc_get_order( (int) $order_id );
		$event = Core\Event::get( $event_id );
		if ( ! $order || ! $event || ! $event->is_cancelled() || 'pending' !== $order->get_meta( CANCEL_NOTICE_META ) ) { return false; }
		$row = reservation_by_id( $event_id, (int) $order->get_meta( '_lcda_ticket_reservation_id' ) );
		if ( is_wp_error( $row ) || ! $row || ! in_array( $row->status, array( 'paid', 'refunded' ), true )
			|| (int) $row->order_id !== (int) $order_id || ! preg_match( '/^[a-f0-9]{64}$/D', (string) $row->payment_hash )
			|| ! $order->get_date_paid() || ! hash_equals( (string) $row->request_hash, (string) $order->get_meta( '_lcda_ticket_request_hash' ) ) ) { return false; }
		$email = sanitize_email( (string) $order->get_billing_email() );
		if ( ! is_email( $email ) ) { return false; }
		$snapshot = $order->get_meta( '_lcda_ticket_event_snapshot' );
		if ( ! is_array( $snapshot ) ) { return false; }
		$order->update_meta_data( CANCEL_NOTICE_META, 'sending' );
		$order->save();
		// A crash after wp_mail may have sent it. An uncertain outcome needs manual review.
		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$contact = buyer_contact_email();
		ob_start();
		require __DIR__ . '/../../templates/emails/event-cancelled.php';
		$html = ob_get_clean();
		$sent = wp_mail( $email, 'Evento cancelado: ' . sanitize_text_field( (string) ( $snapshot['title'] ?? '' ) ), $html,
			array( 'Content-Type: text/html; charset=UTF-8' ) );
		return buyer_mail_finish( $order, CANCEL_NOTICE_META, CANCEL_NOTICE_HOOK, array( (int) $order_id ), $sent );
	} catch ( \Throwable $exception ) {
		return false;
	} finally { if ( ! $owned_before ) { release( $event_id ); } }
}
add_action( CANCEL_NOTICE_HOOK, __NAMESPACE__ . '\\send_cancellation_notice', 10, 1 );

const INCIDENT_NOTICE_HOOK = 'casa_eventos/send_buyer_incident_notice';

function queue_buyer_incident_notice( $order_id, $kind ) {
	if ( ! available() || ! in_array( $kind, array( 'payment_rejected', 'delivery_failed' ), true ) ) { return false; }
	$order = wc_get_order( (int) $order_id );
	if ( ! $order || 'lcda-ticket' !== $order->get_created_via() || ! method_exists( $order, 'update_meta_data' ) ) { return false; }
	$meta = '_lcda_' . $kind . '_notice_state';
	$state = (string) $order->get_meta( $meta );
	if ( in_array( $state, array( 'sending', 'sent', 'uncertain', 'blocked' ), true ) ) { return false; }
	if ( ! $state ) { $order->update_meta_data( $meta, 'pending' ); $order->save(); }
	$args = array( (int) $order_id, $kind );
	if ( ! wp_next_scheduled( INCIDENT_NOTICE_HOOK, $args ) ) {
		return false !== wp_schedule_single_event( time() + 5, INCIDENT_NOTICE_HOOK, $args );
	}
	return true;
}

function send_buyer_incident_notice( $order_id, $kind ) {
	if ( ! available() || ! in_array( $kind, array( 'payment_rejected', 'delivery_failed' ), true ) ) { return false; }
	$order = wc_get_order( (int) $order_id );
	$event_id = $order ? (int) $order->get_meta( '_lcda_ticket_event_id' ) : 0;
	if ( ! $event_id ) { return false; }
	$owned_before = ! empty( $GLOBALS['lcda_config_locks'][ $event_id ] );
	$lock = acquire( $event_id );
	if ( is_wp_error( $lock ) ) { return false; }
	try {
		$order = wc_get_order( (int) $order_id );
		$meta = '_lcda_' . $kind . '_notice_state';
		if ( ! $order || 'pending' !== $order->get_meta( $meta ) ) { return false; }
		$event = Core\Event::get( $event_id );
		if ( ! $event || $event->is_cancelled() ) { return false; }
		$reservation = reservation_by_id( $event_id, (int) $order->get_meta( '_lcda_ticket_reservation_id' ) );
		if ( is_wp_error( $reservation ) || ! $reservation || (int) $reservation->order_id !== (int) $order_id ) { return false; }
		if ( 'payment_rejected' === $kind ) {
			global $wpdb;
			$last = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . payment_attempts_table() . ' WHERE order_id = %d ORDER BY id DESC LIMIT 1', $order_id ) );
			if ( $wpdb->last_error || 'declined' !== $last || ! in_array( $reservation->status, array( 'checkout_active', 'failed' ), true )
				|| $order->get_date_paid() ) { return false; }
			$title = 'Pago rechazado';
			$message = 'El pago de este pedido fue rechazado. Contactanos antes de realizar otro intento. La reserva original puede haber vencido.';
		} else {
			if ( is_wp_error( paid_ticket_source( $order_id ) ) || 'blocked' !== buyer_delivery_state( $order_id ) ) { return false; }
			$title = 'Problema con la entrega de entradas';
			$message = 'Tu pago está verificado, pero no pudimos entregar el correo con las entradas. Contactanos para recibir ayuda. No realices otro pago.';
		}
		$email = sanitize_email( (string) $order->get_billing_email() );
		$snapshot = $order->get_meta( '_lcda_ticket_event_snapshot' );
		if ( ! is_email( $email ) || ! is_array( $snapshot ) ) { return false; }
		$order->update_meta_data( $meta, 'sending' );
		$order->save();
		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$contact = buyer_contact_email();
		ob_start();
		require __DIR__ . '/../../templates/emails/buyer-incident.php';
		$html = ob_get_clean();
		$sent = wp_mail( $email, $title . ': ' . sanitize_text_field( (string) ( $snapshot['title'] ?? '' ) ), $html,
			array( 'Content-Type: text/html; charset=UTF-8' ) );
		return buyer_mail_finish( $order, $meta, INCIDENT_NOTICE_HOOK, array( (int) $order_id, $kind ), $sent );
	} catch ( \Throwable $exception ) { return false; }
	finally { if ( ! $owned_before ) { release( $event_id ); } }
}
add_action( INCIDENT_NOTICE_HOOK, __NAMESPACE__ . '\\send_buyer_incident_notice', 10, 2 );
