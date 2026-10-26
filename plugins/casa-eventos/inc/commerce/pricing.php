<?php
/** Ticket service charge and allocation, in integer ARS cents. */
namespace CasaEventos\Commerce;

if ( ! defined( 'ABSPATH' ) ) { exit; }

const SERVICE_CHARGE_OPTION = 'lcda_ticket_service_charge_percent';

function service_charge_percent() {
	$value = get_option( SERVICE_CHARGE_OPTION, '15.00' );
	return is_string( $value ) && preg_match( '/^(?:100(?:\.00?)?|[0-9]{1,2}(?:\.[0-9]{1,2})?)$/D', $value ) ? $value : '15.00';
}

function sanitize_service_charge_percent( $value ) {
	if ( ! current_user_can( 'manage_options' ) || ! is_scalar( $value ) ) { return service_charge_percent(); }
	$value = trim( (string) $value );
	if ( ! preg_match( '/^(?:100(?:\.00?)?|[0-9]{1,2}(?:\.[0-9]{1,2})?)$/D', $value ) ) { return service_charge_percent(); }
	return number_format( (float) $value, 2, '.', '' );
}

function register_service_charge_setting() {
	register_setting( 'casa_eventos', SERVICE_CHARGE_OPTION, array(
		'type' => 'string', 'sanitize_callback' => __NAMESPACE__ . '\\sanitize_service_charge_percent',
		'default' => '15.00', 'show_in_rest' => false,
	) );
}
add_action( 'admin_init', __NAMESPACE__ . '\\register_service_charge_setting' );

function percent_basis_points( $percent ) {
	if ( ! is_string( $percent ) || ! preg_match( '/^(?:100(?:\.00?)?|[0-9]{1,2}(?:\.[0-9]{1,2})?)$/D', $percent ) ) { return null; }
	$parts = explode( '.', $percent, 2 );
	return (int) $parts[0] * 100 + (int) str_pad( $parts[1] ?? '', 2, '0' );
}

function ars_minor( $amount ) {
	if ( ! is_string( $amount ) || ! preg_match( '/^\d+(?:\.\d{1,2})?$/D', $amount ) ) { return null; }
	$parts = explode( '.', $amount, 2 );
	if ( strlen( $parts[0] ) > 10 ) { return null; }
	return (int) $parts[0] * 100 + (int) str_pad( $parts[1] ?? '', 2, '0' );
}

function ars_amount( $minor ) { return sprintf( '%d.%02d', intdiv( $minor, 100 ), $minor % 100 ); }

/** Allocate rounded fee cents in ticket order; all unit shares sum to the order fee. */
function service_fee_share( $cumulative_base, $unit_base, $basis_points ) {
	return intdiv( ( $cumulative_base + $unit_base ) * $basis_points + 5000, 10000 )
		- intdiv( $cumulative_base * $basis_points + 5000, 10000 );
}

function pricing_from_snapshot( $snapshot, $lines ) {
	if ( ! is_array( $snapshot ) ) { return error( 'pricing', 'El precio reservado requiere conciliacion.' ); }
	$percent = $snapshot['_pricing']['service_charge_percent'] ?? null;
	$basis_points = percent_basis_points( $percent );
	if ( null === $basis_points || ! is_array( $lines ) || ! $lines ) { return error( 'pricing', 'El precio reservado requiere conciliacion.' ); }
	$base = 0;
	foreach ( $lines as $type_id => $quantity ) {
		$line = $snapshot[ $type_id ] ?? null;
		$unit = is_array( $line ) ? ars_minor( $line['price'] ?? null ) : null;
		if ( null === $unit || ! is_int( $quantity ) || $quantity < 1 || ( $line['currency'] ?? '' ) !== 'ARS' ) {
			return error( 'pricing', 'El precio reservado requiere conciliacion.' );
		}
		$base += $unit * $quantity;
	}
	$fee = intdiv( $base * $basis_points + 5000, 10000 );
	$artist = intdiv( $base * 70 + 50, 100 );
	return array( 'base' => $base, 'percent' => $percent, 'fee' => $fee,
		'total' => $base + $fee, 'artist' => $artist, 'venue' => $base - $artist );
}
