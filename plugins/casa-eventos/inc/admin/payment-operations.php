<?php
/** Internal payment operations. Ledger reads only; verification uses the recovery lease. */
namespace CasaEventos\Admin;

use CasaEventos\Commerce as C;
use CasaEventos\Core;

if ( ! defined( 'ABSPATH' ) ) { exit; }

const PAYMENT_OPERATIONS_PAGE = 'casa-eventos-payments';
const PAYMENT_OPERATIONS_CAP = 'manage_options';
const PAYMENT_OPERATIONS_SIZE = 25;

function payment_operations_url( $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => PAYMENT_OPERATIONS_PAGE ), $args ), admin_url( 'admin.php' ) );
}

function payment_operations_menu() {
	add_submenu_page( 'edit.php?post_type=casa_evento', 'Operaciones de pago', 'Operaciones de pago',
		PAYMENT_OPERATIONS_CAP, PAYMENT_OPERATIONS_PAGE, __NAMESPACE__ . '\\payment_operations_render' );
}
add_action( 'admin_menu', __NAMESPACE__ . '\\payment_operations_menu' );

/** Reject malformed input rather than silently selecting another record. */
function payment_operations_id( $raw ) {
	return is_string( $raw ) && preg_match( '/^[1-9][0-9]*$/D', $raw )
		&& strlen( $raw ) <= strlen( (string) PHP_INT_MAX )
		&& ( strlen( $raw ) < strlen( (string) PHP_INT_MAX ) || strcmp( $raw, (string) PHP_INT_MAX ) <= 0 )
		? (int) $raw : 0;
}

function payment_operations_filters( $raw ) {
	$attempts = array( 'all', 'prepared', 'unknown', 'reconciliation_required', 'approved', 'declined', 'manual_resolution' );
	$recovery = array( 'all', 'none', 'pending', 'running', 'settled', 'manual_intervention' );
	$status = is_string( $raw['status'] ?? null ) ? sanitize_text_field( wp_unslash( $raw['status'] ) ) : 'all';
	$job = is_string( $raw['recovery'] ?? null ) ? sanitize_text_field( wp_unslash( $raw['recovery'] ) ) : 'all';
	$page = payment_operations_id( $raw['paged'] ?? '1' );
	return array( in_array( $status, $attempts, true ) ? $status : 'all',
		in_array( $job, $recovery, true ) ? $job : 'all', min( 100000, max( 1, $page ) ) );
}

/** Fixed columns and a bounded SQL page. Woo orders are loaded separately via CRUD. */
function payment_operations_list( $status, $recovery, $page ) {
	global $wpdb;
	$where = array( '1=1' );
	$params = array();
	if ( 'all' !== $status ) { $where[] = 'a.status = %s'; $params[] = $status; }
	if ( 'none' === $recovery ) { $where[] = 'r.attempt_id IS NULL'; }
	elseif ( 'all' !== $recovery ) { $where[] = 'r.status = %s'; $params[] = $recovery; }
	$from = C\payment_attempts_table() . ' a LEFT JOIN ' . C\payment_recovery_table() . ' r ON r.attempt_id = a.id';
	$condition = implode( ' AND ', $where );
	$count_sql = "SELECT COUNT(*) FROM $from WHERE $condition";
	$count = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, ...$params ) : $count_sql );
	if ( $wpdb->last_error ) { return null; }
	$page = min( $page, max( 1, (int) ceil( $count / PAYMENT_OPERATIONS_SIZE ) ) );
	$sql = "SELECT a.id,a.event_id,a.reservation_id,a.order_id,a.merchant_reference,a.amount_minor,a.currency,a.status,a.created_gmt,
		r.status AS recovery_status,r.attempts AS recovery_attempts,r.due_at,r.lease_until,r.last_code
		FROM $from WHERE $condition ORDER BY a.id DESC LIMIT %d OFFSET %d";
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...array_merge( $params, array( PAYMENT_OPERATIONS_SIZE, ( $page - 1 ) * PAYMENT_OPERATIONS_SIZE ) ) ) );
	return $wpdb->last_error ? null : array( $rows, $count );
}

function payment_operations_detail( $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT a.id,a.event_id,a.reservation_id,a.order_id,a.merchant_reference,a.amount_minor,a.currency,a.status,a.created_gmt,a.updated_gmt,
		r.status AS recovery_status,r.attempts AS recovery_attempts,r.due_at,r.lease_until,r.last_code
		FROM ' . C\payment_attempts_table() . ' a LEFT JOIN ' . C\payment_recovery_table()
		. ' r ON r.attempt_id = a.id WHERE a.id = %d LIMIT 1', $id ) );
	return $wpdb->last_error ? null : $row;
}

function payment_operations_relation( $row ) {
	global $wpdb;
	$reservation = $wpdb->get_row( $wpdb->prepare( 'SELECT id,event_id,order_id,status,expires_at FROM '
		. C\reservation_table() . ' WHERE id = %d AND event_id = %d LIMIT 1', (int) $row->reservation_id, (int) $row->event_id ) );
	$tickets = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . C\tickets_table()
		. " WHERE reservation_id = %d AND order_id = %d AND status IN ('issued','cancelled')", (int) $row->reservation_id, (int) $row->order_id ) );
	$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $row->order_id ) : false;
	return array( $wpdb->last_error ? null : $reservation, $wpdb->last_error ? 0 : $tickets, $order );
}

function payment_operations_eligible( $row, $now ) {
	return in_array( $row->status, array( 'unknown', 'reconciliation_required' ), true )
		&& ( null === $row->recovery_status || in_array( $row->recovery_status, array( 'pending', 'running' ), true ) )
		&& (int) ( $row->recovery_attempts ?? 0 ) < C\PAYMENT_RECOVERY_MAX_ATTEMPTS
		&& (int) ( $row->due_at ?? 0 ) <= $now && (int) ( $row->lease_until ?? 0 ) <= $now;
}

function payment_operations_manual_action( $request, $method ) {
	if ( ! current_user_can( PAYMENT_OPERATIONS_CAP ) ) { return 'forbidden'; }
	if ( 'POST' !== $method ) { return 'method'; }
	$id = payment_operations_id( $request['attempt_id'] ?? null );
	$nonce = $request['_wpnonce'] ?? null;
	if ( ! $id || ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'lcda_verify_payment_' . $id ) ) { return 'nonce'; }
	return C\verify_payment_attempt_manually( $id );
}

function payment_operations_handle_post() {
	$result = payment_operations_manual_action( wp_unslash( $_POST ), $_SERVER['REQUEST_METHOD'] ?? '' );
	if ( 'forbidden' === $result ) { wp_die( esc_html__( 'No tenés permiso para verificar pagos.', 'casa-eventos' ), '', array( 'response' => 403 ) ); }
	$id = payment_operations_id( wp_unslash( $_POST['attempt_id'] ?? null ) );
	wp_safe_redirect( payment_operations_url( array( 'attempt_id' => $id, 'result' => $result ) ) );
	exit;
}
add_action( 'admin_post_lcda_verify_payment', __NAMESPACE__ . '\\payment_operations_handle_post' );

function payment_operations_text( $value ) { return esc_html( (string) $value ); }

function payment_operations_amount( $row ) {
	$minor = str_pad( (string) max( 0, (int) $row->amount_minor ), 3, '0', STR_PAD_LEFT );
	$major = substr( $minor, 0, -2 );
	return preg_replace( '/\B(?=(\d{3})+(?!\d))/', '.', $major ) . ',' . substr( $minor, -2 ) . ' ' . (string) $row->currency;
}

function payment_operations_state( $row ) {
	$event = Core\Event::get( (int) $row->event_id );
	if ( $event && $event->is_cancelled() ) {
		if ( 'approved' === $row->status ) { return 'Evento cancelado; pago aprobado, revisar reembolso'; }
		if ( in_array( $row->status, array( 'unknown', 'reconciliation_required', 'manual_resolution' ), true ) ) {
			return 'Evento cancelado; resultado financiero sin resolver';
		}
	}
	if ( 'manual_resolution' === $row->status || 'manual_intervention' === $row->recovery_status ) { return 'Intervención manual requerida'; }
	if ( 'unknown' === $row->status || 'reconciliation_required' === $row->status ) { return 'Resultado incierto; cupo retenido'; }
	return 'approved' === $row->status ? 'Pago aprobado' : ( 'declined' === $row->status ? 'Pago rechazado' : 'Preparado' );
}

function payment_operations_capacity( $reservation, $related ) {
	if ( ! $related ) { return 'Relación inconsistente; revisar'; }
	if ( 'payment_pending' === $reservation->status ) { return 'Cupo retenido por pago pendiente'; }
	if ( 'paid' === $reservation->status ) { return 'Cupo confirmado'; }
	return 'Reserva ' . (string) $reservation->status . '; verificar disponibilidad';
}

function payment_operations_code( $code ) {
	$known = array( 'approved', 'declined', 'unknown', 'payment_uncertain', 'payment_evidence',
		'payment_mismatch', 'payment_manual', 'payment_schema', 'payment_ledger', 'busy', 'exception',
		'exhausted', 'unconfigured' );
	if ( in_array( $code, $known, true ) ) { return $code; }
	if ( is_string( $code ) && str_starts_with( $code, 'provider_')
		&& in_array( substr( $code, 9 ), C\PAYWAY_LOOKUP_ERROR_CODES, true ) ) { return $code; }
	return $code ? 'Código no reconocido' : '—';
}

function payment_operations_render() {
	if ( ! current_user_can( PAYMENT_OPERATIONS_CAP ) ) { wp_die( esc_html__( 'No tenés permiso para ver pagos.', 'casa-eventos' ), '', array( 'response' => 403 ) ); }
	echo '<div class="wrap"><h1>Operaciones de pago</h1>';
	if ( (int) get_option( C\PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) !== C\PAYMENT_ATTEMPT_SCHEMA
		|| (int) get_option( C\PAYMENT_RECOVERY_OPTION, 0 ) !== C\PAYMENT_RECOVERY_SCHEMA ) {
		echo '<div class="notice notice-error"><p>El registro de pagos no está disponible.</p></div></div>'; return;
	}
	$result = is_string( $_GET['result'] ?? null ) ? sanitize_key( wp_unslash( $_GET['result'] ) ) : '';
	$messages = array( 'settled' => 'Verificación completada; revisá el estado del intento, pedido y entradas.',
		'pending' => 'La verificación quedó pendiente. Revisá el intento, la reserva y el próximo reintento; no liberes cupo sin evidencia final.',
		'manual_intervention' => 'Se requiere intervención manual. El cupo permanece retenido.',
		'busy' => 'Otro proceso está verificando este intento o el próximo reintento aún no vence.',
		'ineligible' => 'El intento ya no admite verificación manual.', 'unconfigured' => 'Payway no está configurado para la consulta.',
		'unavailable' => 'La verificación no está disponible.', 'nonce' => 'Solicitud vencida o inválida.', 'method' => 'Método no permitido.' );
	if ( isset( $messages[ $result ] ) ) { echo '<div class="notice notice-info"><p>' . payment_operations_text( $messages[ $result ] ) . '</p></div>'; }
	$id = payment_operations_id( wp_unslash( $_GET['attempt_id'] ?? null ) );
	if ( $id ) { payment_operations_render_detail( $id ); }
	else { payment_operations_render_list(); }
	echo '</div>';
}

function payment_operations_render_detail( $id ) {
	$row = payment_operations_detail( $id );
	echo '<p><a href="' . esc_url( payment_operations_url() ) . '">← Volver al listado</a></p>';
	if ( ! $row ) { echo '<p>No se encontró el intento.</p>'; return; }
	list( $reservation, $tickets, $order ) = payment_operations_relation( $row );
	$related = $reservation && (int) $reservation->order_id === (int) $row->order_id;
	$event = Core\Event::get( (int) $row->event_id );
	if ( $event && $event->is_cancelled() ) {
		echo '<div class="notice notice-warning"><p>Evento cancelado: ninguna entrada habilita el ingreso. El reembolso total es el default comercial V1. Verificá el resultado financiero y cualquier reembolso externo antes de registrarlo. Comunicá la cancelación al comprador con el estado real de su pago; no prometas un reembolso aún no confirmado.</p></div>';
	}
	echo '<h2>Intento #' . payment_operations_text( $row->id ) . '</h2><table class="widefat striped"><tbody>';
	$fields = array( 'Estado del intento' => $row->status, 'Estado operativo' => payment_operations_state( $row ),
		'Recuperación' => $row->recovery_status ?: 'Sin registro', 'Reintentos' => (int) $row->recovery_attempts,
		'Próximo reintento (UTC)' => $row->due_at ? gmdate( 'Y-m-d H:i:s', (int) $row->due_at ) : '—',
		'Último código operativo' => payment_operations_code( $row->last_code ), 'Importe' => payment_operations_amount( $row ),
		'Referencia comercial' => $row->merchant_reference, 'Evento' => $row->event_id,
		'Reserva' => $row->reservation_id, 'Estado de reserva / cupo' => payment_operations_capacity( $reservation, $related ),
		'Pedido' => $row->order_id, 'Estado del pedido' => $order ? $order->get_status() : 'No disponible',
		'Total del pedido' => $order ? $order->get_total() . ' ' . $order->get_currency() : 'No disponible',
		'Entradas sin reembolso verificado' => $tickets, 'Creado (UTC)' => $row->created_gmt, 'Actualizado (UTC)' => $row->updated_gmt );
	foreach ( $fields as $label => $value ) { echo '<tr><th scope="row">' . payment_operations_text( $label ) . '</th><td>' . payment_operations_text( $value ) . '</td></tr>'; }
	echo '</tbody></table>';
	if ( $order && method_exists( $order, 'get_edit_order_url' ) ) {
		echo '<p><a href="' . esc_url( $order->get_edit_order_url() ) . '">Abrir pedido en WooCommerce</a></p>';
	}
	if ( payment_operations_eligible( $row, time() ) ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="lcda_verify_payment"><input type="hidden" name="attempt_id" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( 'lcda_verify_payment_' . $id );
		echo '<p><button type="submit" class="button button-primary">Consultar resultado en Payway</button></p></form>';
	}
}

function payment_operations_render_list() {
	list( $status, $recovery, $page ) = payment_operations_filters( wp_unslash( $_GET ) );
	$data = payment_operations_list( $status, $recovery, $page );
	if ( null === $data ) { echo '<div class="notice notice-error"><p>No se pudo consultar el registro de pagos.</p></div>'; return; }
	list( $rows, $count ) = $data;
	$page = min( $page, max( 1, (int) ceil( $count / PAYMENT_OPERATIONS_SIZE ) ) );
	echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( PAYMENT_OPERATIONS_PAGE ) . '">';
	echo '<label>Pago <select name="status">';
	foreach ( array( 'all', 'prepared', 'unknown', 'reconciliation_required', 'approved', 'declined', 'manual_resolution' ) as $value ) {
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $status, $value, false ) . '>' . payment_operations_text( $value ) . '</option>';
	}
	echo '</select></label> <label>Recuperación <select name="recovery">';
	foreach ( array( 'all', 'none', 'pending', 'running', 'settled', 'manual_intervention' ) as $value ) {
		echo '<option value="' . esc_attr( $value ) . '"' . selected( $recovery, $value, false ) . '>' . payment_operations_text( $value ) . '</option>';
	}
	echo '</select></label> <button class="button">Filtrar</button></form>';
	echo '<p>' . payment_operations_text( $count ) . ' intentos</p><table class="widefat striped"><thead><tr>';
	foreach ( array( 'Intento', 'Estado', 'Recuperación', 'Próximo reintento (UTC)', 'Pedido', 'Reserva', 'Importe', 'Referencia' ) as $label ) { echo '<th scope="col">' . payment_operations_text( $label ) . '</th>'; }
	echo '</tr></thead><tbody>';
	foreach ( $rows as $row ) {
		echo '<tr><td><a href="' . esc_url( payment_operations_url( array( 'attempt_id' => (int) $row->id ) ) ) . '">#' . payment_operations_text( $row->id ) . '</a></td>';
		foreach ( array( payment_operations_state( $row ), $row->recovery_status ?: '—',
			$row->due_at ? gmdate( 'Y-m-d H:i:s', (int) $row->due_at ) : '—', $row->order_id,
			$row->reservation_id, payment_operations_amount( $row ), $row->merchant_reference ) as $value ) {
			echo '<td>' . payment_operations_text( $value ) . '</td>';
		}
		echo '</tr>';
	}
	if ( ! $rows ) { echo '<tr><td colspan="8">No hay intentos para estos filtros.</td></tr>'; }
	echo '</tbody></table>';
	$pages = (int) ceil( $count / PAYMENT_OPERATIONS_SIZE );
	if ( $pages > 1 ) {
		echo '<p class="tablenav-pages">';
		foreach ( array( max( 1, $page - 1 ) => 'Anterior', min( $pages, $page + 1 ) => 'Siguiente' ) as $target => $label ) {
			if ( $target !== $page ) { echo '<a class="button" href="' . esc_url( payment_operations_url( array( 'status' => $status, 'recovery' => $recovery, 'paged' => $target ) ) ) . '">' . payment_operations_text( $label ) . '</a> '; }
		}
		echo payment_operations_text( 'Página ' . $page . ' de ' . $pages ) . '</p>';
	}
}
