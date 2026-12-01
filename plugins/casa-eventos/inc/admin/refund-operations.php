<?php
/** Manual full-refund preparation. Financial completion belongs exclusively to T6 verification. */
namespace CasaEventos\Admin;

use CasaEventos\Commerce as C;
use CasaEventos\Core;

if ( ! defined( 'ABSPATH' ) ) { exit; }

const REFUND_OPS_PAGE = 'casa-eventos-refunds';
const REFUND_OPS_SCHEMA = 1;
const REFUND_OPS_OPTION = 'lcda_refund_ops_schema';
const REFUND_OPS_SIZE = 25;

function refund_ops_table() { global $wpdb; return $wpdb->prefix . 'casa_refund_operations'; }
function refund_ops_history_table() { global $wpdb; return $wpdb->prefix . 'casa_refund_operations_history'; }

function refund_ops_install() {
	global $wpdb;
	if ( ! function_exists( 'dbDelta' ) ) { require_once ABSPATH . 'wp-admin/includes/upgrade.php'; }
	$cases = refund_ops_table(); $history = refund_ops_history_table(); $collate = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE $cases (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		order_id bigint(20) unsigned NOT NULL,
		event_id bigint(20) unsigned NOT NULL,
		reservation_id bigint(20) unsigned NOT NULL,
		request_key char(36) NOT NULL,
		actor_id bigint(20) unsigned NOT NULL,
		created_gmt datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY order_id (order_id),
		UNIQUE KEY request_key (request_key)
	) $collate;" );
	dbDelta( "CREATE TABLE $history (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		operation_id bigint(20) unsigned NOT NULL,
		state varchar(20) NOT NULL,
		reference_hash char(64) NOT NULL,
		entry_hash char(64) NOT NULL,
		actor_id bigint(20) unsigned NOT NULL,
		created_gmt datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY operation_entry (operation_id,entry_hash),
		KEY operation_history (operation_id,id)
	) $collate;" );
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cases ) ) !== $cases
		|| $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $history ) ) !== $history ) { return false; }
	update_option( REFUND_OPS_OPTION, REFUND_OPS_SCHEMA, false );
	return true;
}
function refund_ops_maybe_install() {
	if ( (int) get_option( REFUND_OPS_OPTION, 0 ) !== REFUND_OPS_SCHEMA ) { refund_ops_install(); }
}
add_action( 'init', __NAMESPACE__ . '\\refund_ops_maybe_install', 6 );

function refund_ops_authorized( $event_id ) { return C\refund_authorized( $event_id ); }
function refund_ops_url( $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => REFUND_OPS_PAGE ), $args ), admin_url( 'admin.php' ) );
}
function refund_ops_menu() {
	add_submenu_page( 'edit.php?post_type=casa_evento', 'Reembolsos', 'Reembolsos', 'manage_options', REFUND_OPS_PAGE, __NAMESPACE__ . '\\refund_ops_render' );
}
add_action( 'admin_menu', __NAMESPACE__ . '\\refund_ops_menu' );

function refund_ops_case( $order_id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . refund_ops_table() . ' WHERE order_id = %d', $order_id ) );
	return $wpdb->last_error ? C\error( 'refund_ops_ledger', 'No se puede consultar el caso.' ) : $row;
}

/** Every action checks the current Woo/reservation/ticket relationship. */
function refund_ops_source( $order_id, $require_cancelled = true ) {
	global $wpdb;
	$source = C\refund_order_source( $order_id );
	if ( is_wp_error( $source ) ) { return $source; }
	$event = Core\Event::get( $source['event_id'] );
	if ( ! $event || ( $require_cancelled && ! $event->is_cancelled() ) ) { return C\error( 'refund_ops_event', 'El evento no está cancelado.' ); }
	$tickets = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . C\tickets_table()
		. ' WHERE event_id = %d AND reservation_id = %d AND order_id = %d ORDER BY id',
		$source['event_id'], (int) $source['row']->id, $order_id ) );
	if ( $wpdb->last_error || ! $tickets ) { return C\error( 'refund_ops_tickets', 'Las entradas requieren revisión.' ); }
	$selection = C\refund_selection( $source, $tickets );
	if ( is_wp_error( $selection ) ) { return $selection; }
	if ( C\ars_minor( $selection['amount'] ) <= 0
		|| C\ars_minor( $selection['amount'] ) !== C\ars_minor( (string) $source['order']->get_total() ) ) {
		return C\error( 'refund_ops_amount', 'El importe total requiere revisión.' );
	}
	$source['tickets'] = array_map( 'intval', $tickets );
	$source['amount'] = $selection['amount'];
	return $source;
}

/** Unique case row is the durable idempotency key, including after an interrupted T6 call. */
function refund_ops_prepare( $order_id ) {
	global $wpdb;
	if ( ! C\available() ) { return C\error( 'refund_schema', 'WooCommerce no está disponible.' ); }
	$order_id = C\integer_value( $order_id, 1 );
	if ( null === $order_id ) { return C\error( 'refund_ops_order', 'Pedido inválido.' ); }
	$order = wc_get_order( $order_id );
	$event_id = $order ? (int) $order->get_meta( '_lcda_ticket_event_id' ) : 0;
	if ( ! refund_ops_authorized( $event_id ) ) { return C\error( 'refund_forbidden', 'No tenés permiso para operar este reembolso.' ); }
	if ( (int) get_option( REFUND_OPS_OPTION, 0 ) !== REFUND_OPS_SCHEMA
		|| (int) get_option( C\REFUND_SCHEMA_OPTION, 0 ) !== C\REFUND_SCHEMA ) { return C\error( 'refund_schema', 'El registro de reembolsos no está disponible.' ); }
	$lock = C\acquire( $event_id );
	if ( is_wp_error( $lock ) ) { return $lock; }
	try {
		C\refresh_locked_reads( $event_id );
		$case = refund_ops_case( $order_id );
		if ( is_wp_error( $case ) ) { return $case; }
		$source = refund_ops_source( $order_id, ! $case );
		if ( is_wp_error( $source ) ) { return $source; }
		if ( ! $case ) {
			$other = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . C\refunds_table() . ' WHERE order_id = %d', $order_id ) );
			if ( $wpdb->last_error || $other ) { return C\error( 'refund_ops_conflict', 'Hay otro reembolso; requiere revisión manual.' ); }
			$inserted = $wpdb->insert( refund_ops_table(), array( 'order_id' => $order_id,
				'event_id' => $event_id, 'reservation_id' => (int) $source['row']->id,
				'request_key' => wp_generate_uuid4(), 'actor_id' => get_current_user_id(),
				'created_gmt' => gmdate( 'Y-m-d H:i:s' ) ) );
			if ( 1 !== $inserted ) { return C\error( 'refund_ops_uncertain', 'El caso requiere revisión.' ); }
			$case = refund_ops_case( $order_id );
		}
		if ( is_wp_error( $case ) || ! $case || (int) $case->event_id !== $event_id
			|| (int) $case->reservation_id !== (int) $source['row']->id ) {
			return C\error( 'refund_ops_relation', 'El caso no coincide con la compra.' );
		}
	} catch ( \Throwable $exception ) { return C\error( 'refund_ops_uncertain', 'El caso requiere revisión.' ); }
	finally { C\release( $event_id ); }
	// T6 owns its event lock and all financial-state writes. This call never contacts the provider.
	return C\request_ticket_refund( $order_id, $source['tickets'], (string) $case->request_key );
}

/** Reference text is discarded; only a keyed fingerprint remains. */
function refund_ops_record( $order_id, $state, $reference ) {
	global $wpdb;
	if ( ! C\available() ) { return C\error( 'refund_schema', 'WooCommerce no está disponible.' ); }
	$order_id = C\integer_value( $order_id, 1 );
	if ( null === $order_id ) { return C\error( 'refund_ops_order', 'Pedido inválido.' ); }
	$order = wc_get_order( $order_id );
	$event_id = $order ? (int) $order->get_meta( '_lcda_ticket_event_id' ) : 0;
	if ( ! refund_ops_authorized( $event_id ) ) { return C\error( 'refund_forbidden', 'No tenés permiso para operar este reembolso.' ); }
	if ( ! in_array( $state, array( 'external_requested', 'pending', 'failed', 'unknown' ), true )
		|| ! is_string( $reference ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:\/-]{5,79}$/D', $reference ) ) {
		return C\error( 'refund_ops_input', 'Estado o referencia inválida. Usá sólo el identificador del caso externo.' );
	}
	$lock = C\acquire( $event_id );
	if ( is_wp_error( $lock ) ) { return $lock; }
	try {
		C\refresh_locked_reads( $event_id );
		$source = refund_ops_source( $order_id, false );
		if ( is_wp_error( $source ) ) { return $source; }
		$case = refund_ops_case( $order_id );
		if ( is_wp_error( $case ) || ! $case || (int) $case->event_id !== $event_id
			|| (int) $case->reservation_id !== (int) $source['row']->id ) {
			return C\error( 'refund_ops_case', 'Prepará primero el caso y revisá su relación.' );
		}
		$ledger = C\refund_request_row( $order_id, hash( 'sha256', (string) $case->request_key ) );
		if ( is_wp_error( $ledger ) || ! $ledger || 'requested' !== $ledger->status ) {
			return C\error( 'refund_ops_state', 'El ledger no admite otra actualización operativa.' );
		}
		$reference_hash = hash_hmac( 'sha256', $reference, wp_salt( 'auth' ) );
		$entry_hash = hash( 'sha256', $state . ':' . $reference_hash );
		$latest = refund_ops_latest( (int) $case->id );
		if ( is_wp_error( $latest ) ) { return $latest; }
		if ( $latest ) {
			if ( $latest->state === $state && hash_equals( (string) $latest->reference_hash, $reference_hash ) ) {
				return array( 'replayed' => true );
			}
			$next = array( 'external_requested' => array( 'pending', 'failed', 'unknown' ),
				'pending' => array( 'failed', 'unknown' ), 'failed' => array(), 'unknown' => array() );
			if ( ! in_array( $state, $next[ $latest->state ] ?? array(), true ) ) {
				return C\error( 'refund_ops_conflict', 'El estado anterior requiere revisión manual.' );
			}
		}
		$inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . refund_ops_history_table()
			. ' (operation_id,state,reference_hash,entry_hash,actor_id,created_gmt) VALUES (%d,%s,%s,%s,%d,%s)',
			(int) $case->id, $state, $reference_hash, $entry_hash,
			get_current_user_id(), gmdate( 'Y-m-d H:i:s' ) ) );
		return 1 === $inserted ? array( 'replayed' => false ) : C\error( 'refund_ops_uncertain', 'No se pudo guardar el seguimiento.' );
	} catch ( \Throwable $exception ) { return C\error( 'refund_ops_uncertain', 'El seguimiento requiere revisión.' ); }
	finally { C\release( $event_id ); }
}

function refund_ops_action( $raw, $method ) {
	if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'manage_woocommerce' ) ) { return C\error( 'refund_forbidden', 'Sin permiso.' ); }
	if ( 'POST' !== $method ) { return C\error( 'refund_ops_method', 'Método no permitido.' ); }
	$order_id = payment_operations_id( $raw['order_id'] ?? null );
	$nonce = $raw['_wpnonce'] ?? null;
	if ( ! $order_id || ! is_string( $nonce ) || ! wp_verify_nonce( $nonce, 'lcda_refund_ops_' . $order_id ) ) {
		return C\error( 'refund_ops_nonce', 'Solicitud vencida o inválida.' );
	}
	$action = $raw['operation'] ?? '';
	if ( 'prepare' === $action ) { return refund_ops_prepare( $order_id ); }
	if ( 'record' === $action ) {
		return refund_ops_record( $order_id, $raw['state'] ?? null, $raw['reference'] ?? null );
	}
	return C\error( 'refund_ops_action', 'Acción inválida.' );
}
function refund_ops_handle_post() {
	$result = refund_ops_action( wp_unslash( $_POST ), $_SERVER['REQUEST_METHOD'] ?? '' );
	if ( is_wp_error( $result ) && 'casa_tickets_refund_forbidden' === $result->get_error_code() ) {
		wp_die( esc_html__( 'Sin permiso para operar reembolsos.', 'casa-eventos' ), '', array( 'response' => 403 ) );
	}
	$id = payment_operations_id( wp_unslash( $_POST['order_id'] ?? null ) );
	$code = is_wp_error( $result ) ? $result->get_error_code() : 'saved';
	wp_safe_redirect( refund_ops_url( array( 'order_id' => $id, 'result' => $code ) ) );
	exit;
}
add_action( 'admin_post_lcda_refund_ops', __NAMESPACE__ . '\\refund_ops_handle_post' );

function refund_ops_latest( $case_id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT state,reference_hash,actor_id,created_gmt FROM '
		. refund_ops_history_table() . ' WHERE operation_id = %d ORDER BY id DESC LIMIT 1', $case_id ) );
	return $wpdb->last_error ? C\error( 'refund_ops_ledger', 'No se puede consultar el seguimiento.' ) : $row;
}
function refund_ops_state( $order_id, $case ) {
	if ( ! $case ) { return 'Requiere preparar caso'; }
	$ledger = C\refund_request_row( $order_id, hash( 'sha256', (string) $case->request_key ) );
	if ( is_wp_error( $ledger ) ) { return 'Incierto: revisar ledger'; }
	if ( ! $ledger ) { return 'Preparación incompleta: revisión manual'; }
	if ( 'confirmed' === $ledger->status ) { return 'Reembolso verificado y registrado'; }
	if ( 'verified' === $ledger->status ) { return 'Verificado; cierre local pendiente'; }
	if ( 'unknown' === $ledger->status ) { return 'Incierto: revisión manual'; }
	if ( 'requested' !== $ledger->status ) { return 'Incierto: revisar ledger'; }
	$latest = refund_ops_latest( (int) $case->id );
	if ( is_wp_error( $latest ) ) { return 'Incierto: revisar ledger'; }
	if ( $latest ) {
		$labels = array( 'external_requested' => 'Solicitado externamente', 'pending' => 'Pendiente de verificación',
			'failed' => 'Falló: revisión manual', 'unknown' => 'Incierto: revisión manual' );
		return $labels[ $latest->state ] ?? 'Incierto: revisión manual';
	}
	return 'Preparado; solicitud externa pendiente';
}

function refund_ops_render() {
	if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'Sin permiso para ver reembolsos.', 'casa-eventos' ), '', array( 'response' => 403 ) );
	}
	echo '<div class="wrap"><h1>Reembolsos de eventos cancelados</h1>';
	echo '<p>El reembolso total se ejecuta fuera de este sitio por un operador financiero autorizado. Esta pantalla prepara casos y registra seguimiento; una referencia ingresada aquí nunca confirma que el dinero volvió. La finalización requiere evidencia autenticada por el mecanismo T6, actualmente sin verificador de proveedor configurado.</p>';
	if ( ! C\available() ) { echo '<div class="notice notice-error"><p>WooCommerce no está disponible.</p></div></div>'; return; }
	if ( (int) get_option( REFUND_OPS_OPTION, 0 ) !== REFUND_OPS_SCHEMA || (int) get_option( C\REFUND_SCHEMA_OPTION, 0 ) !== C\REFUND_SCHEMA ) {
		echo '<div class="notice notice-error"><p>El registro de reembolsos no está disponible.</p></div></div>'; return;
	}
	$result = is_string( $_GET['result'] ?? null ) ? sanitize_key( wp_unslash( $_GET['result'] ) ) : '';
	$messages = array( 'saved' => 'Cambio guardado. El reembolso financiero sigue sin confirmar salvo que el estado indique verificación T6.',
		'casa_tickets_refund_ops_nonce' => 'Solicitud vencida o inválida. Actualizá la página e intentá de nuevo.',
		'casa_tickets_refund_ops_event' => 'El evento ya no está cancelado; revisá el caso manualmente.',
		'casa_tickets_refund_ops_conflict' => 'Existe un reembolso o estado incompatible; revisá el historial antes de continuar.',
		'casa_tickets_refund_ops_state' => 'El ledger ya no admite esta actualización; revisá el estado financiero.',
		'casa_tickets_refund_ops_input' => 'Estado o identificador externo inválido.',
		'casa_tickets_refund_pending' => 'Ya existe una solicitud de reembolso sin resolver.',
		'casa_tickets_refund_complete' => 'La compra ya figura como reembolsada.',
		'casa_tickets_busy' => 'Otro proceso está operando el evento; actualizá el caso.' );
	if ( $result ) { echo '<div class="notice notice-info"><p>' . esc_html( $messages[ $result ] ?? 'No se guardó el cambio. Revisá el caso y el ledger financiero antes de reintentar.' ) . '</p></div>'; }
	$id = payment_operations_id( wp_unslash( $_GET['order_id'] ?? null ) );
	if ( $id ) { refund_ops_render_detail( $id ); } else { refund_ops_render_list(); }
	echo '</div>';
}

function refund_ops_render_list() {
	global $wpdb;
	$page = min( 100000, max( 1, payment_operations_id( wp_unslash( $_GET['paged'] ?? '1' ) ) ) );
	$events = get_posts( array( 'post_type' => Core\POST_TYPE, 'post_status' => 'any', 'posts_per_page' => -1,
		'fields' => 'ids', 'meta_query' => Core\Queries::admin_view_meta_query( 'cancelled' ) ) );
	$events = array_map( 'intval', $events );
	$placeholders = implode( ',', array_fill( 0, count( $events ), '%d' ) );
	$from = C\reservation_table() . ' r';
	$cancelled = $events ? "r.event_id IN ($placeholders)" : '0=1';
	$where = "($cancelled OR EXISTS (SELECT 1 FROM " . refund_ops_table() . " o WHERE o.order_id = r.order_id)) AND r.status IN ('paid','refunded') AND r.order_id > 0";
	$count_sql = "SELECT COUNT(*) FROM $from WHERE $where";
	$count = $wpdb->get_var( $events ? $wpdb->prepare( $count_sql, ...$events ) : $count_sql );
	if ( $wpdb->last_error ) { echo '<p>No se puede consultar el registro de reservas.</p>'; return; }
	$pages = max( 1, (int) ceil( (int) $count / REFUND_OPS_SIZE ) ); $page = min( $page, $pages );
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.id,r.event_id,r.order_id,r.status FROM $from
		WHERE $where ORDER BY r.id DESC LIMIT %d OFFSET %d",
		...array_merge( $events, array( REFUND_OPS_SIZE, ( $page - 1 ) * REFUND_OPS_SIZE ) ) ) );
	if ( $wpdb->last_error ) { echo '<p>No se puede consultar el registro de reservas.</p>'; return; }
	echo '<p>' . esc_html( (string) $count ) . ' reservas para revisión de reembolso</p>';
	echo '<table class="widefat striped"><thead><tr><th>Evento</th><th>Reserva</th><th>Pedido</th><th>Importe pagado</th><th>Entradas</th><th>Estado</th></tr></thead><tbody>';
	foreach ( $rows as $row ) {
		$order = wc_get_order( (int) $row->order_id ); $case = refund_ops_case( (int) $row->order_id );
		$tickets = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . C\tickets_table()
			. ' WHERE reservation_id = %d AND order_id = %d AND event_id = %d',
			(int) $row->id, (int) $row->order_id, (int) $row->event_id ) );
		$ticket_error = (bool) $wpdb->last_error;
		$related = ! $ticket_error && $order && 'lcda-ticket' === $order->get_created_via()
			&& (int) $order->get_meta( '_lcda_ticket_event_id' ) === (int) $row->event_id
			&& (int) $order->get_meta( '_lcda_ticket_reservation_id' ) === (int) $row->id
			&& ( ! $case || is_wp_error( $case ) || (int) $case->reservation_id === (int) $row->id );
		$state = is_wp_error( $case ) ? 'Incierto: revisar ledger'
			: ( ! $related ? 'Relación inconsistente: revisión manual' : refund_ops_state( (int) $row->order_id, $case ) );
		echo '<tr><td>' . esc_html( get_the_title( (int) $row->event_id ) ) . ' (#' . esc_html( (string) $row->event_id ) . ')</td>';
		echo '<td>#' . esc_html( (string) $row->id ) . '</td><td><a href="' . esc_url( refund_ops_url( array( 'order_id' => (int) $row->order_id ) ) ) . '">#' . esc_html( (string) $row->order_id ) . '</a></td>';
		echo '<td>' . esc_html( $order ? $order->get_total() . ' ' . $order->get_currency() : 'Pedido no disponible' ) . '</td><td>' . esc_html( $ticket_error ? 'No disponibles' : (string) $tickets ) . '</td><td>' . esc_html( $state ) . '</td></tr>';
	}
	if ( ! $rows ) { echo '<tr><td colspan="6">No hay casos.</td></tr>'; }
	echo '</tbody></table>';
	if ( $pages > 1 ) {
		echo '<p>Página ' . esc_html( (string) $page ) . ' de ' . esc_html( (string) $pages ) . ' ';
		if ( $page > 1 ) { echo '<a href="' . esc_url( refund_ops_url( array( 'paged' => $page - 1 ) ) ) . '">Anterior</a> '; }
		if ( $page < $pages ) { echo '<a href="' . esc_url( refund_ops_url( array( 'paged' => $page + 1 ) ) ) . '">Siguiente</a>'; }
		echo '</p>';
	}
}

function refund_ops_render_detail( $order_id ) {
	global $wpdb;
	echo '<p><a href="' . esc_url( refund_ops_url() ) . '">← Volver a reembolsos</a></p>';
	$order = wc_get_order( $order_id ); $event_id = $order ? (int) $order->get_meta( '_lcda_ticket_event_id' ) : 0;
	if ( ! refund_ops_authorized( $event_id ) ) { echo '<p>Pedido no disponible.</p>'; return; }
	$case = refund_ops_case( $order_id );
	$source = refund_ops_source( $order_id, ! $case || is_wp_error( $case ) );
	$reservation_id = $order ? (int) $order->get_meta( '_lcda_ticket_reservation_id' ) : 0;
	$attempts = $wpdb->get_results( $wpdb->prepare( 'SELECT id,status FROM ' . C\payment_attempts_table()
		. ' WHERE order_id = %d AND reservation_id = %d AND event_id = %d ORDER BY id', $order_id, $reservation_id, $event_id ) );
	$attempt_error = (bool) $wpdb->last_error;
	$tickets = $wpdb->get_results( $wpdb->prepare( 'SELECT id,status,ticket_type_id FROM ' . C\tickets_table()
		. ' WHERE order_id = %d AND reservation_id = %d AND event_id = %d ORDER BY id', $order_id, $reservation_id, $event_id ) );
	$ticket_error = (bool) $wpdb->last_error;
	echo '<h2>Pedido #' . esc_html( (string) $order_id ) . '</h2><table class="widefat striped"><tbody>';
	$fields = array( 'Evento' => get_the_title( $event_id ) . ' (#' . $event_id . ')', 'Reserva' => '#' . $reservation_id,
		'Pedido Woo' => '#' . $order_id, 'Estado Woo' => $order->get_status(),
		'Importe pagado' => $order->get_total() . ' ' . $order->get_currency(),
		'Intentos' => $attempt_error ? 'No disponibles' : implode( ', ', array_map( static fn( $a ) => '#' . $a->id . ' (' . $a->status . ')', (array) $attempts ) ),
		'Entradas' => $ticket_error ? 'No disponibles' : implode( ', ', array_map( static fn( $t ) => '#' . $t->id . ' (' . $t->status . ', tipo #' . $t->ticket_type_id . ')', (array) $tickets ) ),
		'Estado del reembolso' => is_wp_error( $case ) ? 'Incierto: revisar ledger' : refund_ops_state( $order_id, $case ) );
	foreach ( $fields as $label => $value ) { echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>'; }
	echo '</tbody></table><p><a href="' . esc_url( $order->get_edit_order_url() ) . '">Abrir pedido WooCommerce</a></p>';
	$ledger = $case && ! is_wp_error( $case ) ? C\refund_request_row( $order_id, hash( 'sha256', (string) $case->request_key ) ) : null;
	if ( is_wp_error( $source ) && ( is_wp_error( $ledger ) || ! $ledger || 'confirmed' !== $ledger->status ) ) {
		echo '<div class="notice notice-warning"><p>Revisión manual: ' . esc_html( $source->get_error_message() ) . '</p></div>';
	}
	if ( ! is_wp_error( $source ) && ! $case ) { refund_ops_form( $order_id, 'prepare', 'Preparar reembolso total' ); return; }
	if ( ! $case || is_wp_error( $case ) ) { return; }
	if ( ! is_wp_error( $source ) && ! $ledger ) { refund_ops_form( $order_id, 'prepare', 'Reintentar preparación'); }
	if ( ! is_wp_error( $source ) && ! is_wp_error( $ledger ) && $ledger && 'requested' === $ledger->status ) {
		echo '<h3>Seguimiento externo</h3><p>Registrá sólo el ID de caso del operador externo. Se guarda únicamente su huella; nunca pegues credenciales, tarjetas, tokens ni respuestas del proveedor.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="lcda_refund_ops"><input type="hidden" name="operation" value="record"><input type="hidden" name="order_id" value="' . esc_attr( (string) $order_id ) . '">';
		wp_nonce_field( 'lcda_refund_ops_' . $order_id );
		echo '<label>Estado <select name="state"><option value="external_requested">Solicitado externamente</option><option value="pending">Pendiente</option><option value="failed">Falló</option><option value="unknown">Incierto</option></select></label> ';
		echo '<label>ID de caso externo <input name="reference" type="text" maxlength="80" required pattern="[A-Za-z0-9][A-Za-z0-9._:/-]{5,79}"></label> <button class="button">Guardar seguimiento</button></form>';
	}
	$history = $wpdb->get_results( $wpdb->prepare( 'SELECT state,reference_hash,actor_id,created_gmt FROM '
		. refund_ops_history_table() . ' WHERE operation_id = %d ORDER BY id DESC LIMIT 50', (int) $case->id ) );
	if ( $history ) {
		echo '<h3>Historial operativo</h3><table class="widefat striped"><thead><tr><th>UTC</th><th>Estado</th><th>Huella</th><th>Usuario</th></tr></thead><tbody>';
		foreach ( $history as $entry ) { echo '<tr><td>' . esc_html( $entry->created_gmt ) . '</td><td>' . esc_html( $entry->state ) . '</td><td>' . esc_html( substr( $entry->reference_hash, 0, 12 ) . '…' ) . '</td><td>#' . esc_html( (string) $entry->actor_id ) . '</td></tr>'; }
		echo '</tbody></table>';
	}
}
function refund_ops_form( $order_id, $operation, $label ) {
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="lcda_refund_ops"><input type="hidden" name="operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="order_id" value="' . esc_attr( (string) $order_id ) . '">';
	wp_nonce_field( 'lcda_refund_ops_' . $order_id );
	echo '<p><button class="button button-primary">' . esc_html( $label ) . '</button></p></form>';
}
