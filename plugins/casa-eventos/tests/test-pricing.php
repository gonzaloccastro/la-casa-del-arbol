<?php
/** T10 monetary and permission rules without a WordPress/Woo runtime. */
use CasaEventos\Commerce;

require_once dirname( __DIR__ ) . '/inc/commerce/bootstrap.php';

t_group( 'T10/service charge' );
$old_options = $GLOBALS['t_options'];
$old_caps = $GLOBALS['t_caps'];
t_eq( '15.00', Commerce\service_charge_percent(), 'default percentage' );
$GLOBALS['t_caps']['manage_options'] = false;
t_eq( '15.00', Commerce\sanitize_service_charge_percent( '0' ), 'Programador cannot change percentage' );
$GLOBALS['t_caps']['manage_options'] = true;
t_eq( '12.50', Commerce\sanitize_service_charge_percent( '12.5' ), 'administrator can configure percentage' );
t_eq( '15.00', Commerce\sanitize_service_charge_percent( '101' ), 'out-of-range percentage rejected' );

$single = array( 10 => array( 'price' => '10000.00', 'currency' => 'ARS' ),
	'_pricing' => array( 'service_charge_percent' => '15.00' ) );
$result = Commerce\pricing_from_snapshot( $single, array( 10 => 1 ) );
t_eq( array( 'base' => 1000000, 'percent' => '15.00', 'fee' => 150000,
	'total' => 1150000, 'artist' => 700000, 'venue' => 300000 ), $result, 'single ticket and 70/30 allocation' );
$multiple = array( 10 => array( 'price' => '100.01', 'currency' => 'ARS' ),
	20 => array( 'price' => '50.02', 'currency' => 'ARS' ), '_pricing' => array( 'service_charge_percent' => '15.00' ) );
$result = Commerce\pricing_from_snapshot( $multiple, array( 10 => 2, 20 => 3 ) );
t_eq( 35008, $result['base'], 'multiple ticket types and quantities' );
t_eq( 5251, $result['fee'], 'fee rounded once on aggregate base' );
t_eq( $result['base'] + $result['fee'], $result['total'], 'total reconciles' );
t_eq( $result['base'], $result['artist'] + $result['venue'], 'allocation reconciles' );
$free = Commerce\pricing_from_snapshot( array( 1 => array( 'price' => '0.00', 'currency' => 'ARS' ),
	'_pricing' => array( 'service_charge_percent' => '15.00' ) ), array( 1 => 4 ) );
t_eq( 0, $free['fee'], 'free tickets have zero charge' );
$round = Commerce\pricing_from_snapshot( array( 1 => array( 'price' => '0.03', 'currency' => 'ARS' ),
	'_pricing' => array( 'service_charge_percent' => '15.00' ) ), array( 1 => 1 ) );
t_eq( 0, $round['fee'], 'half-up cent rounding below threshold' );
$round = Commerce\pricing_from_snapshot( array( 1 => array( 'price' => '0.04', 'currency' => 'ARS' ),
	'_pricing' => array( 'service_charge_percent' => '15.00' ) ), array( 1 => 1 ) );
t_eq( 1, $round['fee'], 'half-up cent rounding above threshold' );
$GLOBALS['t_options'][ Commerce\SERVICE_CHARGE_OPTION ] = '20.00';
t_eq( '20.00', Commerce\service_charge_percent(), 'new setting applies prospectively' );
t_eq( 150000, Commerce\pricing_from_snapshot( $single, array( 10 => 1 ) )['fee'], 'historical snapshot stays at 15 percent' );
$shares = array(); $cumulative = 0;
foreach ( array( 1, 1, 1, 1, 1, 1, 1 ) as $unit ) {
	$shares[] = Commerce\service_fee_share( $cumulative, $unit, 1500 );
	$cumulative += $unit;
}
t_eq( 1, array_sum( $shares ), 'partial unit fee shares sum to rounded full fee' );
t_eq( 1, $shares[3], 'deterministic share follows ticket order' );
t_ok( is_wp_error( Commerce\pricing_from_snapshot( array( 1 => array( 'price' => '1.00', 'currency' => 'USD' ),
	'_pricing' => array( 'service_charge_percent' => '15.00' ) ), array( 1 => 1 ) ) ), 'USD cannot be converted silently' );
$GLOBALS['t_options'] = $old_options;
$GLOBALS['t_caps'] = $old_caps;
