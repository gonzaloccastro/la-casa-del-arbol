<?php
/** Fresh-process persisted-state assertions. Loaded by a Job-contained QA worker. */
function qa_payment_race_verify( array $expected ) {
	global $wpdb;
	if ( '1' === getenv( 'LCDA_QA_RACE_VERIFY_FAIL' ) ) {
		throw new RuntimeException( 'controlled final-state verifier failure' );
	}
	$event_id = (int) $expected['event_id'];
	$reservation_id = (int) $expected['reservation_id'];
	$order_id = (int) $expected['order_id'];
	$type_id = (int) $expected['type_id'];
	$attempt = \CasaEventos\Commerce\payment_attempt_row( $expected['attempt_key'] );
	if ( is_wp_error( $attempt ) || ! $attempt || $expected['status'] !== $attempt->status
		|| $expected['auth_hash'] !== $attempt->dispatch_auth_hash || 1 !== (int) $attempt->active_slot ) {
		throw new RuntimeException( 'attempt state or authorization mismatch' );
	}
	foreach ( $expected['identity'] as $field => $value ) {
		if ( (string) $value !== (string) $attempt->$field ) { throw new RuntimeException( 'attempt identity mismatch' ); }
	}
	$attempt_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\payment_attempts_table()
		. ' WHERE reservation_id = %d', $reservation_id ) );
	if ( 1 !== $attempt_count ) { throw new RuntimeException( 'duplicate payment attempt' ); }
	$reservation = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	if ( is_wp_error( $reservation ) || ! $reservation || 'payment_pending' !== $reservation->status
		|| $order_id !== (int) $reservation->order_id
		|| ! hash_equals( (string) $reservation->attempt_hash, hash( 'sha256', $expected['attempt_key'] ) ) ) {
		throw new RuntimeException( 'reservation relationship or state mismatch' );
	}
	$held = \CasaEventos\Commerce\reservation_held( array( $reservation ), time() + 3600 );
	if ( is_wp_error( $held ) || 2 !== ( $held['global'] ?? null ) || 2 !== ( $held['types'][ $type_id ] ?? null ) ) {
		throw new RuntimeException( 'reservation capacity not retained' );
	}
	$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	if ( $hpos !== ( 'Hpos' === $expected['storage'] ) ) { throw new RuntimeException( 'Woo storage mode mismatch' ); }
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || 'pending' !== $order->get_status() || $order->get_date_paid()
		|| '' !== (string) $order->get_transaction_id()
		|| $event_id !== (int) $order->get_meta( '_lcda_ticket_event_id' )
		|| $reservation_id !== (int) $order->get_meta( '_lcda_ticket_reservation_id' )
		|| ! \CasaEventos\Commerce\checkout_order_matches( $order, $reservation,
			(string) $order->get_meta( '_lcda_ticket_buyer_hash' ) ) ) {
		throw new RuntimeException( 'Woo order completion or relationship mismatch' );
	}
	$orders = wc_get_orders( array( 'limit' => -1, 'return' => 'objects' ) );
	$linked = array_filter( $orders, static function ( $candidate ) use ( $reservation_id ) {
		return $reservation_id === (int) $candidate->get_meta( '_lcda_ticket_reservation_id' );
	} );
	if ( (int) $expected['order_count'] !== count( $orders ) || 1 !== count( $linked )
		|| $order_id !== (int) reset( $linked )->get_id() ) { throw new RuntimeException( 'duplicate Woo order' ); }
	$type = wc_get_product( $type_id );
	if ( ! $type instanceof WC_Product_Variation
		|| (int) $expected['stock_before'] !== (int) $type->get_stock_quantity( 'edit' ) ) {
		throw new RuntimeException( 'Woo variation stock changed' );
	}
	$tickets = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\tickets_table()
		. ' WHERE order_id = %d', $order_id ) );
	if ( 0 !== $tickets ) { throw new RuntimeException( 'tickets issued without settlement' ); }
	return true;
}
