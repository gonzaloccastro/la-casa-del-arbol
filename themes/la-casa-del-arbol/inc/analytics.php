<?php
/**
 * Google Tag Manager integration.
 *
 * @package LaCasaDelArbol
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Output the Google Tag Manager installation snippet.
 */
function lcda_render_analytics() {
	?>
<script async src="https://www.googletagmanager.com/gtm.js?id=GTM-55GBHCML"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
</script>
	<?php
}
add_action( 'wp_head', 'lcda_render_analytics', 1 );
