<?php
/** Read-only guest purchase status, bound to the original checkout session. */
namespace CasaEventos\Commerce;
use CasaEventos\Core;
if ( ! defined( 'ABSPATH' ) ) { exit; }

const BUYER_STATUS_ACTION = 'lcda_ticket_status';
const BUYER_STATUS_LIFETIME = 30 * 86400;

function buyer_contact_email() {
	$email = sanitize_email( (string) get_option( 'woocommerce_email_from_address', '' ) );
	return is_email( $email ) ? $email : sanitize_email( (string) get_option( 'admin_email', '' ) );
}

function buyer_status_url() {
	return admin_url( 'admin-post.php' );
}

function buyer_access_valid( $row, $session_hash, $now ) {
	return $row && is_string( $session_hash ) && '' !== $session_hash
		&& is_string( $row->session_hash ) && hash_equals( $row->session_hash, $session_hash )
		&& (int) $row->created_at <= $now && $now - (int) $row->created_at <= BUYER_STATUS_LIFETIME;
}

/** Never resolve a purchase from its numerical ID alone. */
function buyer_purchase_status( $event_id, $reservation_id, $request_key, $secret, $now = null ) {
	global $wpdb;
	$now = null === $now ? time() : (int) $now;
	$event_id = integer_value( $event_id, 1 );
	$reservation_id = integer_value( $reservation_id, 1 );
	$session_hash = checkout_session_hash( $secret );
	if ( null === $event_id || null === $reservation_id || ! $session_hash
		|| ! available() || (int) get_option( RESERVATION_SCHEMA_OPTION, 0 ) !== RESERVATION_SCHEMA ) {
		return error( 'status_forbidden', 'No se puede consultar esta compra.' );
	}
	$row = reservation_owner_row( $event_id, $reservation_id, $request_key );
	if ( is_wp_error( $row ) || ! buyer_access_valid( $row, $session_hash, $now ) ) {
		return error( 'status_forbidden', 'No se puede consultar esta compra.' );
	}
	$order = $row->order_id ? wc_get_order( (int) $row->order_id ) : null;
	if ( $row->order_id && ( ! $order || (int) $order->get_id() !== (int) $row->order_id
		|| ! checkout_order_matches( $order, $row, (string) $order->get_meta( '_lcda_ticket_buyer_hash' ), null ) ) ) {
		return error( 'status_unavailable', 'La compra requiere revisión.' );
	}
	$event = Core\Event::get( $event_id );
	$snapshot = $order ? $order->get_meta( '_lcda_ticket_event_snapshot' ) : null;
	if ( ! is_array( $snapshot ) ) {
		$reservation_snapshot = json_decode( (string) $row->snapshot, true );
		$snapshot = is_array( $reservation_snapshot ) ? ( $reservation_snapshot['_event'] ?? array() ) : array();
	}
	$attempts = array();
	if ( $order && (int) get_option( PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) === PAYMENT_ATTEMPT_SCHEMA ) {
		$attempts = $wpdb->get_col( $wpdb->prepare( 'SELECT status FROM ' . payment_attempts_table() . ' WHERE order_id = %d ORDER BY id DESC', $order->get_id() ) );
		if ( ! is_array( $attempts ) || $wpdb->last_error ) { return error( 'status_unavailable', 'La compra requiere revisión.' ); }
	}
	$refunds = array();
	if ( $order && (int) get_option( REFUND_SCHEMA_OPTION, 0 ) === REFUND_SCHEMA ) {
		$refunds = $wpdb->get_col( $wpdb->prepare( 'SELECT status FROM ' . refunds_table() . ' WHERE order_id = %d ORDER BY id DESC', $order->get_id() ) );
		if ( ! is_array( $refunds ) || $wpdb->last_error ) { return error( 'status_unavailable', 'La compra requiere revisión.' ); }
	}
	$state = buyer_status_state( $row, $order, $event, $attempts, $refunds, $now );
	$refund_state = buyer_refund_state( $row, $order, $refunds );
	return array( 'state' => $state, 'event' => $snapshot, 'order_number' => $order ? $order->get_order_number() : '',
		'contact' => buyer_contact_email(), 'delivery' => $order ? buyer_delivery_state( $order->get_id() ) : '',
		'refund_state' => $refund_state );
}

function buyer_refund_state( $row, $order, $refunds ) {
	if ( in_array( 'confirmed', $refunds, true ) ) {
		if ( ! $order || ! refund_woo_reconciled( $order, $row ) ) { return 'review'; }
		return 'refunded' === $row->status ? 'refunded' : 'partially_refunded';
	}
	return array_intersect( $refunds, array( 'requested', 'unknown', 'verified' ) ) ? 'refund_pending' : '';
}

function buyer_status_state( $row, $order, $event, $attempts, $refunds, $now ) {
	if ( $event && $event->is_cancelled() ) { return 'cancelled'; }
	$refund_state = buyer_refund_state( $row, $order, $refunds );
	if ( $refund_state ) { return $refund_state; }
	if ( 'refunded' === $row->status ) { return 'review'; }
	if ( 'paid' === $row->status ) {
		return $order && ! is_wp_error( paid_ticket_source( $order->get_id() ) ) ? 'paid' : 'review';
	}
	if ( in_array( $row->status, array( 'payment_pending', 'submitting' ), true )
		|| array_intersect( $attempts, array( 'unknown', 'reconciliation_required', 'manual_resolution', 'prepared' ) ) ) { return 'verification'; }
	if ( 'failed' === $row->status || in_array( 'declined', $attempts, true ) ) { return 'rejected'; }
	if ( 'cancelled' === $row->status ) { return 'cancelled'; }
	if ( 'expired' === $row->status || ( 'checkout_active' === $row->status && (int) $row->expires_at <= $now ) ) { return 'expired'; }
	return 'pending';
}

function buyer_delivery_state( $order_id ) {
	global $wpdb;
	if ( (int) get_option( TICKET_SCHEMA_OPTION, 0 ) !== TICKET_SCHEMA ) { return 'pending'; }
	$state = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM ' . ticket_mail_table() . ' WHERE order_id = %d', $order_id ) );
	return $wpdb->last_error ? 'unknown' : ( $state ?: 'pending' );
}

function buyer_status_post() {
	if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { wp_die( 'Método no permitido.', '', array( 'response' => 405 ) ); }
	nocache_headers();
	header( 'Referrer-Policy: no-referrer' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	$event_id = absint( $_POST['event_id'] ?? 0 );
	$reservation_id = absint( $_POST['reservation_id'] ?? 0 );
	$key = isset( $_POST['request_key'] ) && is_string( $_POST['request_key'] ) ? sanitize_text_field( wp_unslash( $_POST['request_key'] ) ) : '';
	$secret = checkout_cookie_secret();
	$data = buyer_purchase_status( $event_id, $reservation_id, $key, $secret );
	if ( is_wp_error( $data ) ) { wp_die( 'No se puede consultar esta compra. Contactá a La Casa del Árbol.', '', array( 'response' => 403 ) ); }
	checkout_document_start( 'Estado de compra' );
	$labels = array( 'pending' => 'Reserva o pedido pendiente', 'verification' => 'Pago en verificación',
		'paid' => 'Pago verificado', 'rejected' => 'Pago rechazado', 'cancelled' => 'Evento cancelado',
		'refund_pending' => 'Reembolso solicitado o pendiente', 'refunded' => 'Reembolso verificado',
		'partially_refunded' => 'Reembolso parcial verificado', 'expired' => 'Reserva vencida', 'review' => 'Compra en revisión' );
	?>
	<h1>Estado de tu compra</h1>
	<p role="status" class="casa-checkout-page__notice"><?php echo esc_html( $labels[ $data['state'] ] ); ?></p>
	<?php if ( $data['order_number'] ) : ?><p>Pedido #<?php echo esc_html( $data['order_number'] ); ?></p><?php endif; ?>
	<?php if ( ! empty( $data['event']['title'] ) ) : ?><h2><?php echo esc_html( $data['event']['title'] ); ?></h2><?php endif; ?>
	<?php if ( ! empty( $data['event']['start_local'] ) ) : ?><p><?php echo esc_html( $data['event']['start_local'] ); ?></p><?php endif; ?>
	<?php if ( 'verification' === $data['state'] ) : ?><p>Estamos verificando el resultado del pago. No realices un segundo pago hasta recibir una respuesta de La Casa del Árbol.</p><?php endif; ?>
	<?php if ( 'pending' === $data['state'] ) : ?><p>Este pedido todavía no acredita un pago ni habilita el ingreso.</p><?php endif; ?>
	<?php if ( 'rejected' === $data['state'] ) : ?><p>El pago fue rechazado. Consultanos antes de intentar otra vez.</p><?php endif; ?>
	<?php if ( 'cancelled' === $data['state'] ) : ?><p>El evento fue cancelado. Las entradas ya no sirven para ingresar. Si pagaste, contactanos para consultar la gestión del reembolso; la cancelación no lo completa automáticamente.</p><?php endif; ?>
	<?php if ( 'cancelled' === $data['state'] && 'refunded' === $data['refund_state'] ) : ?><p>El reembolso total figura como verificado.</p><?php endif; ?>
	<?php if ( 'cancelled' === $data['state'] && 'partially_refunded' === $data['refund_state'] ) : ?><p>Hay un reembolso parcial verificado. Consultanos por el resto.</p><?php endif; ?>
	<?php if ( 'cancelled' === $data['state'] && 'refund_pending' === $data['refund_state'] ) : ?><p>El reembolso está solicitado o pendiente; todavía no figura como completado.</p><?php endif; ?>
	<?php if ( 'refund_pending' === $data['state'] ) : ?><p>El reembolso aún no está confirmado. Consultanos por el seguimiento.</p><?php endif; ?>
	<?php if ( 'paid' === $data['state'] && 'sent' !== $data['delivery'] ) : ?><p>Tu pago está verificado, pero el correo con tus entradas todavía no figura como entregado. Revisá spam y contactanos si no llega.</p><?php endif; ?>
	<?php if ( 'paid' === $data['state'] && 'sent' === $data['delivery'] ) : ?><p>El correo de confirmación fue enviado. Si no lo encontrás, revisá spam y contactanos.</p><?php endif; ?>
	<?php if ( in_array( $data['state'], array( 'expired', 'review', 'partially_refunded' ), true ) ) : ?><p>Consultanos antes de realizar otra operación.</p><?php endif; ?>
	<p>Contacto: <a href="<?php echo esc_url( 'mailto:' . $data['contact'] ); ?>"><?php echo esc_html( $data['contact'] ); ?></a>. Indicá el número de pedido si lo tenés. No envíes datos de tu tarjeta.</p>
	<?php checkout_document_end(); exit;
}
add_action( 'admin_post_nopriv_' . BUYER_STATUS_ACTION, __NAMESPACE__ . '\\buyer_status_post' );
add_action( 'admin_post_' . BUYER_STATUS_ACTION, __NAMESPACE__ . '\\buyer_status_post' );
