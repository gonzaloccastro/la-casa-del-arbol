<?php
/** Synthetic editorial configuration using the existing theme patterns, never a substitute design. */
qa_payment_check( 'es_AR' === get_locale(), 'Browser WordPress locale is es_AR' );
qa_payment_check( 'Sábado 05/09' === lcda_event_day( new DateTimeImmutable( '2026-09-05 12:00:00', new DateTimeZone( 'America/Argentina/Buenos_Aires' ) ) )
	&& 'Septiembre' === lcda_agenda_month_label( '2026-09', '2026-09' ), 'real theme formats Spanish weekday and month through WordPress catalogs' );
$visual = require __DIR__ . '/browser-content.php';
$pages = array();
foreach ( array( 'agenda' => 'Agenda', 'home' => 'Home' ) as $slug => $title ) {
	ob_start(); require get_stylesheet_directory() . '/patterns/' . $slug . '.php'; $content = ob_get_clean();
	if ( 'home' === $slug ) {
		foreach ( $visual['hero_images'] as $name => $image ) {
			$content = str_replace( get_theme_file_uri( 'assets/images/fixtures/hero-' . $name . '.svg' ), esc_url( $image ), $content );
		}
	}
	$id = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title,
		'post_name' => $slug, 'post_content' => wp_slash( $content ), 'page_template' => 'page-templates/canvas.php' ), true );
	qa_payment_check( ! is_wp_error( $id ) && $id > 0, 'real ' . $title . ' pattern provisioned' );
	$pages[ $slug ] = $id;
}
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $pages['home'] );
update_option( 'blogname', 'La Casa del Árbol — QA' );
update_option( 'blog_public', 0 );
$locations = array();
foreach ( array( 'lcda-primary', 'lcda-footer', 'lcda-contact', 'lcda-cta' ) as $location ) {
	$menu = wp_create_nav_menu( 'QA ' . $location );
	qa_payment_check( ! is_wp_error( $menu ), 'menu ' . $location );
	$locations[ $location ] = $menu;
	$items = in_array( $location, array( 'lcda-primary', 'lcda-footer' ), true )
		? array( 'Inicio' => home_url( '/' ), 'Agenda' => get_permalink( $pages['agenda'] ) )
		: array( 'Contacto QA (sin envío)' => home_url( '/#contacto-qa' ) );
	foreach ( $items as $label => $link ) {
		$result = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => $label, 'menu-item-url' => $link,
			'menu-item-type' => 'custom', 'menu-item-status' => 'publish' ) );
		qa_payment_check( ! is_wp_error( $result ), 'synthetic navigation item' );
	}
}
set_theme_mod( 'nav_menu_locations', $locations );
flush_rewrite_rules( false );
qa_payment_check( str_starts_with( get_permalink( $fixture['event_id'] ), home_url( '/evento/' ) ), 'Event manifest uses production-intended pretty route' );
return array( 'home' => home_url( '/' ), 'agenda' => get_permalink( $pages['agenda'] ),
	'agenda_month' => $visual['month'], 'visual_events' => $visual['visual_events'],
	'one_event_agenda' => add_query_arg( array( 'mes' => $visual['month'], 'categoria' => 'cine' ), get_permalink( $pages['agenda'] ) ) );
