<?php
/** One real, offline purchase and payment-attempt lifecycle in the run-owned WordPress database. */
require dirname( __DIR__ ) . '/mysql/connection.php';
$guard = qa_mysql_connect(); $guard->close();
$site = getenv( 'LCDA_QA_ROOT' ) . '/site/wordpress';
require $site . '/wp-load.php';

function qa_payment_check( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo "PASS $message\n";
}
function qa_payment_result( $value, $message ) {
	if ( is_wp_error( $value ) ) { throw new RuntimeException( $message . ': ' . $value->get_error_code() ); }
	qa_payment_check( is_array( $value ), $message );
	return $value;
}
function qa_payment_error( $value, $code, $message ) {
	qa_payment_check( is_wp_error( $value ) && $code === $value->get_error_code(), $message );
}

try {
	global $wpdb;
	qa_payment_check( '7.1.2' === $GLOBALS['wp_version'] && defined( 'WC_VERSION' ) && '11.2.0' === WC_VERSION, 'pinned WordPress and WooCommerce loaded' );
	qa_payment_check( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL && DISABLE_WP_CRON
		&& AUTOMATIC_UPDATER_DISABLED && has_filter( 'pre_http_request' ) && has_filter( 'pre_wp_mail' )
		&& has_filter( 'pre_schedule_event' ), 'offline guards loaded' );
	qa_payment_check( ! \CasaEventos\Commerce\checkout_enabled(), 'public checkout gate remains closed' );
	$http = apply_filters( 'pre_http_request', false, array(), 'https://example.invalid/' );
	qa_payment_check( is_wp_error( $http ) && 'lcda_qa_http_blocked' === $http->get_error_code(), 'HTTP blocked before any transport' );
	if ( '1' === getenv( 'LCDA_QA_PAYMENT_FAIL' ) ) { throw new RuntimeException( 'controlled fixture failure' ); }
	qa_payment_check( (int) get_option( \CasaEventos\Commerce\RESERVATION_SCHEMA_OPTION, 0 ) === \CasaEventos\Commerce\RESERVATION_SCHEMA
		&& (int) get_option( \CasaEventos\Commerce\PAYMENT_ATTEMPT_SCHEMA_OPTION, 0 ) === \CasaEventos\Commerce\PAYMENT_ATTEMPT_SCHEMA
		&& (int) get_option( \CasaEventos\Commerce\TICKET_SCHEMA_OPTION, 0 ) === \CasaEventos\Commerce\TICKET_SCHEMA, 'real coordinator, attempt and ticket schemas installed' );
	qa_payment_check( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ), 'Woo order datastore mode available' );
	$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	echo 'HPOS mode: ' . ( $hpos ? 'enabled' : 'disabled' ) . "\n";

	$admin = get_user_by( 'login', 'qa-admin' );
	qa_payment_check( $admin && in_array( 'administrator', $admin->roles, true ), 'disposable administrator found' );
	wp_set_current_user( $admin->ID );
	qa_payment_check( current_user_can( 'manage_casa_ticket_types' ) && current_user_can( 'edit_casa_ticket_prices' )
		&& current_user_can( 'edit_casa_ticket_capacities' ), 'disposable administrator has commercial capabilities' );
	update_option( 'timezone_string', 'America/Argentina/Buenos_Aires' );
	qa_payment_check( 'ARS' === get_woocommerce_currency() && 2 === (int) wc_get_price_decimals()
		&& ! wc_tax_enabled(), 'ARS, two decimals and taxes disabled' );
	update_option( \CasaEventos\Commerce\SERVICE_CHARGE_OPTION, '15.00', false );
	qa_payment_check( '15.00' === \CasaEventos\Commerce\service_charge_percent(), '15 percent service charge configured' );

	$category = wp_insert_term( 'QA Payment Event', \CasaEventos\Core\TAXONOMY );
	qa_payment_check( ! is_wp_error( $category ) && ! empty( $category['term_id'] ), 'real event category created' );
	$start = ( new DateTimeImmutable( 'now', new DateTimeZone( 'America/Argentina/Buenos_Aires' ) ) )
		->modify( '+14 days' )->format( 'Y-m-d\TH:i' );
	$event_result = qa_payment_result( \CasaEventos\Core\save_event( 0, array(
		'title' => 'Disposable payment QA event', 'start' => $start, 'access_mode' => 'tickets',
		'entry_kind' => 'paid', 'status' => 'active', 'capacity' => 20,
		'category_ids' => array( (int) $category['term_id'] ), 'listed' => false,
	), 'publish' ), 'real published event saved' );
	$event_id = $event_result['id'];
	$event = \CasaEventos\Core\Event::get( $event_id );
	qa_payment_check( $event && preg_match( '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D', $event->uuid() )
		&& $event->is_published() && $event->is_actionable() && 'tickets' === $event->access_mode()
		&& $event->is_before_sales_close(), 'event identity, state, access and sales window valid' );
	qa_payment_check( ! $event->tickets_on_sale(), 'public ticket sales remain disabled' );

	$configuration = qa_payment_result( \CasaEventos\Commerce\configuration( $event_id ), 'commercial configuration loaded' );
	$type_result = qa_payment_result( \CasaEventos\Commerce\save_type( $event_id, 0, array(
		'name' => 'General', 'price' => '100.00', 'capacity' => '10', 'active' => '1',
		'cutoff' => '', 'maximum' => '10',
	), $configuration['state'], wp_generate_uuid4() ), 'real ticket type saved through Woo CRUD' );
	$type_id = $type_result['type_id'];
	$parent = \CasaEventos\Commerce\parent_product( $event_id );
	$type = wc_get_product( $type_id );
	qa_payment_check( $parent instanceof WC_Product_Variable && $type instanceof WC_Product_Variation
		&& (int) $type->get_parent_id() === (int) $parent->get_id()
		&& (int) $parent->get_meta( '_lcda_ticket_event' ) === $event_id
		&& $parent->get_meta( '_lcda_ticket_event_uuid' ) === $event->uuid()
		&& 'hidden' === $parent->get_catalog_visibility(), 'real hidden parent and owned Woo variation persisted' );
	qa_payment_check( '1' === (string) $type->get_meta( '_lcda_ticket_active' )
		&& '1' === (string) $type->get_meta( '_lcda_ticket_request_complete' )
		&& 'ARS' === $type->get_meta( '_lcda_ticket_currency' )
		&& '100.00' === $type->get_regular_price( 'edit' )
		&& 10 === (int) $type->get_stock_quantity( 'edit' ), 'active variation price, currency and stock frozen' );
	$stock_before = (int) $type->get_stock_quantity( 'edit' );

	$request_key = wp_generate_uuid4();
	$secret = bin2hex( random_bytes( 32 ) );
	$attempt_key = wp_generate_uuid4();
	$reservation = qa_payment_result( \CasaEventos\Commerce\start_guest_checkout(
		$event_id, array( $type_id => 2 ), $request_key, $secret ), 'guest reservation admitted' );
	$reservation_id = $reservation['id'];
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	qa_payment_check( $row && ! is_wp_error( $row ) && 'checkout_active' === $row->status
		&& hash_equals( $row->request_hash, hash( 'sha256', $request_key ) )
		&& hash_equals( $row->session_hash, \CasaEventos\Commerce\checkout_session_hash( $secret ) )
		&& (int) $row->expires_at > time() && ! $row->order_id, 'one owner-bound active reservation persisted' );
	$count_reservations = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\reservation_table() . ' WHERE event_id = %d', $event_id ) );
	qa_payment_check( 1 === $count_reservations, 'exactly one reservation exists' );
	$snapshot = json_decode( $row->snapshot, true );
	$lines = json_decode( $row->quantities, true );
	qa_payment_check( isset( $snapshot[ $type_id ], $snapshot['_pricing'], $snapshot['_event'] )
		&& 2 === $lines[ $type_id ] && '100.00' === $snapshot[ $type_id ]['price']
		&& 'ARS' === $snapshot[ $type_id ]['currency']
		&& '15.00' === $snapshot['_pricing']['service_charge_percent']
		&& $event->uuid() === $snapshot['_event']['uuid'], 'frozen reservation snapshot has event, lines and service policy' );
	$pricing = qa_payment_result( \CasaEventos\Commerce\pricing_from_snapshot( $snapshot, $lines ), 'production snapshot pricing calculated' );
	qa_payment_check( 20000 === $pricing['base'] && 3000 === $pricing['fee'] && 23000 === $pricing['total'],
		'production price is ARS 200.00 plus ARS 30.00 fee' );

	$buyer = array( 'first_name' => 'QA', 'last_name' => 'Buyer', 'email' => 'buyer@example.invalid',
		'phone' => '+54 11 5555 0101', 'newsletter' => '0' );
	$submitted = qa_payment_result( \CasaEventos\Commerce\submit_guest_checkout(
		$event_id, $reservation_id, $request_key, $secret, $buyer ), 'real guest Woo order submitted' );
	$order_id = $submitted['order_id'];
	$order = wc_get_order( $order_id );
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	qa_payment_check( $order instanceof WC_Order && (int) $order->get_customer_id() === 0
		&& 'pending' === $order->get_status() && 'lcda-ticket' === $order->get_created_via()
		&& (int) $row->order_id === $order_id && 'checkout_active' === $row->status
		&& ! $order->get_date_paid(), 'one linked pending unpaid guest order persisted' );
	qa_payment_check( 1 === count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) ), 'exactly one Woo order exists' );
	qa_payment_check( \CasaEventos\Commerce\checkout_order_matches( $order, $row,
		(string) $order->get_meta( '_lcda_ticket_buyer_hash' ) ), 'real order matches frozen reservation' );
	$items = array_values( $order->get_items( 'line_item' ) );
	$fees = array_values( $order->get_items( 'fee' ) );
	qa_payment_check( 1 === count( $items ) && 2 === (int) $items[0]->get_quantity()
		&& $type_id === (int) $items[0]->get_variation_id()
		&& 20000 === \CasaEventos\Commerce\ars_minor( (string) $items[0]->get_total() ), 'Woo line has two tickets and ARS 200.00 subtotal' );
	qa_payment_check( 1 === count( $fees ) && 3000 === \CasaEventos\Commerce\ars_minor( (string) $fees[0]->get_total() )
		&& 'lcda-ticket-service-charge' === $fees[0]->get_meta( '_lcda_component' ), 'Woo service fee is ARS 30.00' );
	qa_payment_check( 'ARS' === $order->get_currency()
		&& $pricing['total'] === \CasaEventos\Commerce\ars_minor( (string) $order->get_total() ),
		'Woo order total is ARS 230.00 from production pricing' );

	$attempt = qa_payment_result( \CasaEventos\Commerce\prepare_payment_attempt(
		$event_id, $reservation_id, $request_key, $secret, $attempt_key ), 'real payment attempt prepared' );
	$reference = $attempt['merchant_reference'];
	$stored = \CasaEventos\Commerce\payment_attempt_row( $attempt_key );
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	qa_payment_check( 'prepared' === $attempt['status'] && ! $attempt['replayed']
		&& $stored && ! is_wp_error( $stored ) && 'prepared' === $stored->status
		&& (int) $stored->active_slot === 1 && '' === $stored->dispatch_auth_hash
		&& 'payment_pending' === $row->status && hash_equals( $row->attempt_hash, hash( 'sha256', $attempt_key ) ),
		'prepared attempt and payment_pending reservation are durable' );
	qa_payment_check( preg_match( '/^LCDA-[A-F0-9]{32}$/D', $reference )
		&& $reference === $stored->merchant_reference && $attempt['order_id'] === $order_id
		&& $attempt['attempt_key'] === $attempt_key && (int) $stored->event_id === $event_id
		&& (int) $stored->reservation_id === $reservation_id
		&& (int) $stored->order_id === $order_id && $attempt['amount_minor'] === $pricing['total']
		&& (int) $stored->amount_minor === $pricing['total'] && 'ARS' === $stored->currency,
		'merchant reference, order, currency and integer amount match persisted identity' );
	$attempt_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\payment_attempts_table()
		. ' WHERE reservation_id = %d', $reservation_id ) );
	qa_payment_check( 1 === $attempt_count, 'one attempt persisted' );
	$replay = qa_payment_result( \CasaEventos\Commerce\prepare_payment_attempt(
		$event_id, $reservation_id, $request_key, $secret, $attempt_key ), 'same-key attempt replayed' );
	qa_payment_check( $replay['replayed'] && $replay['id'] === $attempt['id']
		&& $replay['merchant_reference'] === $reference && $replay['amount_minor'] === $attempt['amount_minor'],
		'same-key replay preserves financial identity' );
	qa_payment_error( \CasaEventos\Commerce\prepare_payment_attempt(
		$event_id, $reservation_id, $request_key, $secret, wp_generate_uuid4() ),
		'casa_tickets_payment_pending', 'different-key attempt blocked' );

	$claim = qa_payment_result( \CasaEventos\Commerce\claim_payment_attempt_dispatch(
		$event_id, $reservation_id, $attempt_key ), 'real durable dispatch claimed' );
	$dispatch_secret = $claim['dispatch_secret'];
	$stored = \CasaEventos\Commerce\payment_attempt_row( $attempt_key );
	qa_payment_check( 'unknown' === $claim['status'] && 'unknown' === $stored->status
		&& $claim['id'] === $attempt['id'] && $claim['merchant_reference'] === $reference
		&& $claim['amount_minor'] === $pricing['total']
		&& preg_match( '/^[a-f0-9]{64}$/D', $dispatch_secret )
		&& hash_equals( $stored->dispatch_auth_hash, hash( 'sha256', $dispatch_secret ) ),
		'claim persisted unknown state and hashed single-use authorization' );
	qa_payment_error( \CasaEventos\Commerce\claim_payment_attempt_dispatch(
		$event_id, $reservation_id, $attempt_key ), 'casa_tickets_payment_pending', 'subsequent dispatch claim blocked' );
	$consumable = $claim; unset( $consumable['dispatch_secret'] );
	qa_payment_check( false === \CasaEventos\Commerce\consume_payment_dispatch( $consumable, str_repeat( '0', 64 ) ),
		'wrong authorization cannot consume' );
	qa_payment_check( true === \CasaEventos\Commerce\consume_payment_dispatch( $consumable, $dispatch_secret ),
		'valid authorization consumed once' );
	qa_payment_check( false === \CasaEventos\Commerce\consume_payment_dispatch( $consumable, $dispatch_secret ),
		'authorization replay rejected' );
	$stored = \CasaEventos\Commerce\payment_attempt_row( $attempt_key );
	qa_payment_check( 'unknown' === $stored->status && '' === $stored->dispatch_auth_hash
		&& $reference === $stored->merchant_reference && $pricing['total'] === (int) $stored->amount_minor,
		'consumed attempt retains unknown state and immutable financial identity' );
	qa_payment_check( 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\payment_attempts_table()
		. ' WHERE reservation_id = %d', $reservation_id ) ), 'no second attempt created' );

	$order = wc_get_order( $order_id );
	$type = wc_get_product( $type_id );
	$row = \CasaEventos\Commerce\reservation_by_id( $event_id, $reservation_id );
	$tickets = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \CasaEventos\Commerce\tickets_table()
		. ' WHERE order_id = %d', $order_id ) );
	qa_payment_check( 'pending' === $order->get_status() && ! $order->get_date_paid()
		&& 'payment_pending' === $row->status && $stock_before === (int) $type->get_stock_quantity( 'edit' )
		&& 0 === $tickets, 'no settlement, stock reduction or ticket issuance' );
	$held = \CasaEventos\Commerce\reservation_held( array( $row ), time() + 3600 );
	qa_payment_check( ! is_wp_error( $held ) && 2 === $held['global'] && 2 === $held['types'][ $type_id ],
		'unresolved attempt retains two units after checkout expiry' );
	qa_payment_check( ! \CasaEventos\Commerce\checkout_enabled() && ! $event->tickets_on_sale()
		&& ! $order->needs_payment(), 'public checkout and order payment remain closed' );
	echo "Observed ARS 200.00 base + ARS 30.00 fee = ARS 230.00; amount_minor 23000; reference $reference\n";
	echo "WordPress/WooCommerce real payment fixture suite passed.\n";
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL payment fixture: ' . $error->getMessage() . "\n" ); exit( 1 ); }
