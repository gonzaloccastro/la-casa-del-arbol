<?php
/** Private, bounded XLSX export for one event. */
namespace CasaEventos\Commerce;

if ( ! defined( 'ABSPATH' ) ) { exit; }

const EXPORT_BATCH_SIZE = 100;

function export_authorized( $event_id ) {
	return $event_id > 0 && 'casa_evento' === get_post_type( $event_id )
		&& current_user_can( 'manage_options' ) && current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_post', $event_id );
}

function export_headers() {
	return array( 'Pedido', 'Fecha de compra', 'Nombre', 'Apellido', 'Email', 'Teléfono', 'Tipo de entrada', 'Compradas', 'Habilitadas', 'Identificadores vigentes', 'Estado del pedido', 'Admisión', 'Incidencia', 'Ingresos marcados', 'Observaciones' );
}

/** Excel treats even text cells beginning with these characters as possible formulas in some import paths. */
function export_safe_text( $value ) {
	$value = (string) $value;
	$value = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value );
	return preg_match( '/^\s*[=+\-@]/u', $value ) ? "'" . $value : $value;
}

function export_xml_text( $value ) {
	return htmlspecialchars( export_safe_text( $value ), ENT_XML1 | ENT_QUOTES, 'UTF-8' );
}

function export_cell( $column, $row, $value, $numeric = false ) {
	$address = $column . $row;
	if ( $numeric && is_numeric( $value ) && is_finite( (float) $value ) ) {
		return '<c r="' . $address . '"><v>' . htmlspecialchars( (string) $value, ENT_XML1, 'UTF-8' ) . '</v></c>';
	}
	return '<c r="' . $address . '" t="inlineStr"><is><t xml:space="preserve">' . export_xml_text( $value ) . '</t></is></c>';
}

function export_row_xml( $row_number, array $values ) {
	$xml = '<row r="' . $row_number . '">';
	foreach ( $values as $index => $value ) {
		$column = chr( 65 + $index );
		$xml .= export_cell( $column, $row_number, $value, in_array( $index, array( 0, 7, 8 ), true ) );
	}
	return $xml . '</row>';
}

/** Identifiers are tied to the Woo line ID, not just to a variation. */
function export_ticket_codes( $order_id, $event_id ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		'SELECT id,order_item_id,unit_number,ticket_code,status,reservation_id,ticket_type_id FROM ' . tickets_table() . ' WHERE order_id = %d AND event_id = %d ORDER BY order_item_id,unit_number,id',
		$order_id, $event_id
	), ARRAY_A );
	$codes = array();
	foreach ( (array) $rows as $record ) {
		$item_id = (int) $record['order_item_id'];
		$unit = (int) $record['unit_number'];
		if ( $item_id <= 0 || $unit <= 0 || isset( $codes[ $item_id ][ $unit ] ) ) { continue; }
		$codes[ $item_id ][ $unit ] = $record;
	}
	return $wpdb->last_error ? false : $codes;
}

/** Only confirmed T6 units can explain revoked ticket rows. */
function export_refunded_units( $order_id, $event_id, $reservation_id ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT event_id,reservation_id,line_quantities,ticket_ids FROM " . refunds_table() . " WHERE order_id = %d AND status = 'confirmed'", $order_id
	) );
	if ( $wpdb->last_error || ! is_array( $rows ) ) { return false; }
	$totals = array();
	$ids = array();
	foreach ( $rows as $row ) {
		$lines = json_decode( (string) $row->line_quantities, true );
		$tickets = json_decode( (string) $row->ticket_ids, true );
		if ( (int) $row->event_id !== (int) $event_id || (int) $row->reservation_id !== (int) $reservation_id
			|| ! is_array( $lines ) || ! $lines || ! is_array( $tickets ) || ! $tickets ) { return false; }
		$line_count = 0;
		foreach ( $lines as $type_id => $quantity ) {
			$id = integer_value( $type_id, 1 );
			$qty = integer_value( $quantity, 1 );
			if ( null === $id || null === $qty ) { return false; }
			$line_count += $qty;
			$totals[ $id ] = ( $totals[ $id ] ?? 0 ) + $qty;
		}
		if ( $line_count !== count( $tickets ) ) { return false; }
		foreach ( $tickets as $ticket_id ) {
			$id = integer_value( $ticket_id, 1 );
			if ( null === $id || isset( $ids[ $id ] ) ) { return false; }
			$ids[ $id ] = true;
		}
	}
	return array( 'totals' => $totals, 'ids' => $ids );
}

function export_order_rows( $order, $event_id ) {
	if ( ! $order || 'lcda-ticket' !== $order->get_created_via() || (int) $order->get_meta( '_lcda_ticket_event_id' ) !== $event_id ) { return array(); }
	$event = \CasaEventos\Core\Event::get( (int) $event_id );
	$cancelled = ! $event || $event->is_cancelled();
	$source = paid_ticket_source( $order->get_id() );
	$verified = ! is_wp_error( $source ) && (int) $source['event_id'] === (int) $event_id;
	$reconciled = $verified && refund_woo_reconciled( $order, $source['row'] );
	$refunds = $reconciled ? export_refunded_units( $order->get_id(), $event_id, $source['row']->id ) : false;
	$codes = export_ticket_codes( $order->get_id(), $event_id );
	if ( false === $codes ) { throw new \RuntimeException( 'ticket_query' ); }
	$date = $order->get_date_created();
	$created = $date ? $date->date_i18n( 'Y-m-d H:i:s' ) : '';
	$rows = array();
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		if ( ! $item->get_meta( '_lcda_ticket_type_uuid' ) ) { continue; }
		$quantity = (int) $item->get_quantity();
		if ( $quantity <= 0 ) { continue; }
		$line_codes = $codes[ $item->get_id() ] ?? array();
		$issued = array();
		$revoked = 0;
		$invalid = false;
		foreach ( $line_codes as $unit => $record ) {
			if ( $unit > $quantity || ! $verified || (int) $record['reservation_id'] !== (int) $source['row']->id
				|| (int) $record['ticket_type_id'] !== (int) $item->get_variation_id() ) { $invalid = true; continue; }
			$refunded = is_array( $refunds ) && isset( $refunds['ids'][ (int) $record['id'] ] );
			if ( 'issued' === $record['status'] && ! $refunded && preg_match( '/^[a-f0-9]{64}$/D', (string) $record['ticket_code'] ) ) {
				$issued[] = $record['ticket_code'];
			} elseif ( 'revoked' === $record['status'] && $refunded ) { ++$revoked; }
			elseif ( 'cancelled' !== $record['status'] ) { $invalid = true; }
		}
		$complete = count( $line_codes ) === $quantity && ! $invalid;
		$refund_match = is_array( $refunds ) && ( $refunds['totals'][ (int) $item->get_variation_id() ] ?? 0 ) === $revoked;
		$eligible = ! $cancelled && $verified && $reconciled && $complete && $refund_match ? count( $issued ) : 0;
		$reason = '';
		if ( $cancelled ) { $reason = 'Evento cancelado; ' . ( 'refunded' === $order->get_status() ? 'pedido reembolsado' : 'revisar reembolso' ); }
		elseif ( 'refunded' === $order->get_status() ) { $reason = 'Pedido reembolsado'; }
		elseif ( ! $verified ) { $reason = 'Pago o reserva sin verificación'; }
		elseif ( ! $reconciled || false === $refunds ) { $reason = 'Reembolso requiere conciliación'; }
		elseif ( ! $complete || ! $refund_match ) { $reason = 'Entradas requieren conciliación'; }
		elseif ( $revoked ) { $reason = 'Reembolso parcial: ' . $revoked . ' invalidada(s)'; }
		elseif ( ! $eligible ) { $reason = 'Sin entradas vigentes'; }
		$rows[] = array( $order->get_id(), $created, $order->get_billing_first_name(), $order->get_billing_last_name(),
			$order->get_billing_email(), $order->get_billing_phone(), $item->get_name(), $quantity, $eligible,
			$eligible ? implode( ', ', $issued ) : '', wc_get_order_status_name( $order->get_status() ),
			$eligible ? 'SÍ' : 'NO', $reason, '', '' );
	}
	return $rows;
}

function export_write_file( $event_id, $destination ) {
	if ( ! export_authorized( $event_id ) ) { return error( 'export_forbidden', 'No tenés permiso para exportar compradores de este evento.' ); }
	if ( ! available() || ! class_exists( '\\ZipArchive' ) || (int) get_option( TICKET_SCHEMA_OPTION, 0 ) !== TICKET_SCHEMA ) {
		return error( 'export_unavailable', 'La exportación no está disponible.' );
	}
	$sheet = tempnam( get_temp_dir(), 'lcda-sheet-' );
	if ( ! $sheet ) { return error( 'export_file', 'No se pudo crear el archivo temporal.' ); }
	$handle = fopen( $sheet, 'wb' );
	if ( ! $handle ) { @unlink( $sheet ); return error( 'export_file', 'No se pudo crear el archivo temporal.' ); }
	$success = false;
	try {
		fwrite( $handle, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols><col min="1" max="2" width="18" customWidth="1"/><col min="3" max="4" width="19" customWidth="1"/><col min="5" max="7" width="26" customWidth="1"/><col min="8" max="9" width="13" customWidth="1"/><col min="10" max="10" width="48" customWidth="1"/><col min="11" max="11" width="21" customWidth="1"/><col min="12" max="12" width="12" customWidth="1"/><col min="13" max="13" width="35" customWidth="1"/><col min="14" max="15" width="23" customWidth="1"/></cols><sheetData>' );
		fwrite( $handle, export_row_xml( 1, export_headers() ) );
		$row_number = 2;
		$page = 1;
		$statuses = array_keys( wc_get_order_statuses() );
		while ( true ) {
			$ids = wc_get_orders( array( 'type' => 'shop_order', 'status' => $statuses, 'limit' => EXPORT_BATCH_SIZE,
				'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC', 'return' => 'ids',
				'meta_query' => array( array( 'key' => '_lcda_ticket_event_id', 'value' => (string) $event_id, 'compare' => '=' ) ) ) );
			if ( ! is_array( $ids ) ) { throw new \RuntimeException( 'order_query' ); }
			foreach ( $ids as $id ) {
				$id = (int) $id;
				foreach ( export_order_rows( wc_get_order( $id ), $event_id ) as $row ) {
					if ( $row_number > 1048576 ) { throw new \RuntimeException( 'row_limit' ); }
					fwrite( $handle, export_row_xml( $row_number++, $row ) );
				}
			}
			if ( count( $ids ) < EXPORT_BATCH_SIZE ) { break; }
			++$page;
		}
		fwrite( $handle, '</sheetData><autoFilter ref="A1:O' . max( 1, $row_number - 1 ) . '"/><pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.25" footer="0.25"/><pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>' );
		fclose( $handle );
		$handle = null;
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $destination, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) { throw new \RuntimeException( 'zip' ); }
		$zip->addFromString( '[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>' );
		$zip->addFromString( '_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
		$zip->addFromString( 'xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Compradores" sheetId="1" r:id="rId1"/></sheets></workbook>' );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>' );
		if ( ! $zip->addFile( $sheet, 'xl/worksheets/sheet1.xml' ) ) { throw new \RuntimeException( 'sheet' ); }
		$success = $zip->close();
	} catch ( \Throwable $exception ) {
		$success = false;
	} finally {
		if ( $handle ) { fclose( $handle ); }
		@unlink( $sheet );
	}
	if ( ! $success ) { @unlink( $destination ); return error( 'export_file', 'No se pudo generar el XLSX.' ); }
	return true;
}
