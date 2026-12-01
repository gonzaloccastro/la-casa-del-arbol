<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<!doctype html><html lang="es"><body style="font-family:Arial,sans-serif;line-height:1.5;color:#26231f">
<main style="max-width:600px;margin:auto;padding:24px">
	<p><?php echo esc_html( $site_name ); ?></p>
	<h1><?php echo esc_html( $title ); ?></h1>
	<p>Pedido #<?php echo esc_html( $order->get_order_number() ); ?> · <?php echo esc_html( (string) ( $snapshot['title'] ?? '' ) ); ?></p>
	<p><?php echo esc_html( (string) ( $snapshot['start_local'] ?? '' ) ); ?><?php if ( ! empty( $snapshot['venue'] ) ) : ?> · <?php echo esc_html( $snapshot['venue'] ); ?><?php endif; ?></p>
	<p><?php echo esc_html( $message ); ?></p>
	<p>Contacto: <a href="<?php echo esc_url( 'mailto:' . $contact ); ?>"><?php echo esc_html( $contact ); ?></a>. Indicá el número de pedido. No envíes datos de tu tarjeta.</p>
</main></body></html>
