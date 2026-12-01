<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<!doctype html><html lang="es"><body style="font-family:Arial,sans-serif;line-height:1.5;color:#26231f">
<main style="max-width:600px;margin:auto;padding:24px">
	<p><?php echo esc_html( $site_name ); ?></p>
	<h1>Evento cancelado</h1>
	<p>El evento <?php echo esc_html( (string) ( $snapshot['title'] ?? '' ) ); ?> fue cancelado.</p>
	<p>Pedido #<?php echo esc_html( $order->get_order_number() ); ?> · <?php echo esc_html( (string) ( $snapshot['start_local'] ?? '' ) ); ?></p>
	<p>Las entradas ya no sirven para ingresar. La cancelación no realiza un reembolso automático. Contactanos para consultar su gestión.</p>
	<p>Contacto: <a href="<?php echo esc_url( 'mailto:' . $contact ); ?>"><?php echo esc_html( $contact ); ?></a>. Indicá el número de pedido y no envíes datos de tu tarjeta.</p>
</main></body></html>
