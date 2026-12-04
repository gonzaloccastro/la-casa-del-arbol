<?php
/** Original procedural QA artwork and synthetic editorial data. Runtime uploads only. */
require_once ABSPATH . 'wp-admin/includes/image.php';

function qa_browser_art( $name, $width, $height, $variant ) {
	$im = imagecreatetruecolor( $width, $height );
	$palettes = array( array( 35, 59, 83 ), array( 121, 49, 70 ), array( 32, 89, 78 ), array( 92, 62, 118 ) );
	$bg = imagecolorallocate( $im, ...$palettes[ $variant % 4 ] );
	$paper = imagecolorallocate( $im, 249, 235, 205 );
	$accent = imagecolorallocate( $im, 239, 169, 65 );
	imagefill( $im, 0, 0, $bg );
	// Abstract stage lights, records and musical strings; no borrowed artwork or fonts.
	imagefilledellipse( $im, (int) ( $width * .6 ), (int) ( $height * .4 ), (int) ( $width * .65 ), (int) ( $width * .65 ), $accent );
	imagefilledellipse( $im, (int) ( $width * .6 ), (int) ( $height * .4 ), (int) ( $width * .39 ), (int) ( $width * .39 ), $bg );
	imagesetthickness( $im, 5 );
	for ( $i = 0; $i < 6; $i++ ) {
		imageline( $im, 0, (int) ( $height * .55 ) + $i * 24, $width, (int) ( $height * .78 ) + $i * 24, $paper );
	}
	imagestring( $im, 5, 24, 24, 'LA CASA / CULTURA EN VIVO', $paper );
	imagestring( $im, 5, 24, $height - 42, 'QA TEMPORAL / ' . strtoupper( $name ), $paper );
	ob_start(); imagepng( $im ); $bytes = ob_get_clean(); imagedestroy( $im );
	$upload = wp_upload_bits( 'qa-' . $name . '.png', null, $bytes );
	qa_payment_check( ! $upload['error'], 'temporary original artwork ' . $name );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/png', 'post_title' => 'QA temporal — ' . $name, 'post_status' => 'inherit' ), $upload['file'], 0, true );
	qa_payment_check( ! is_wp_error( $id ) && $id > 0, 'artwork attachment ' . $name );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
	return $id;
}

$month = ( new DateTimeImmutable( 'first day of next month', new DateTimeZone( 'America/Argentina/Buenos_Aires' ) ) )->format( 'Y-m' );
$rows = array(
	array( 'Trío del Patio', 'Música en vivo', 3, '21:00', 'Una noche de jazz, canciones propias e improvisación compartida.', 800, 1000, 'paid' ),
	array( 'Cine bajo las ramas', 'Cine', 7, '19:30', 'Cortometrajes independientes y una charla abierta con realizadores del barrio.', 900, 900, 'free' ),
	array( 'Canciones para quedarse un rato más: encuentro de cantautoras, poesía y relatos del barrio al caer la noche', 'Música en vivo', 12, '20:45', 'Tres voces, una guitarra y nuevas historias para escuchar de cerca.', 800, 1200, 'gorra' ),
	array( 'Manos al papel', 'Talleres', 18, '16:00', 'Taller de collage para principiantes. Incluye materiales y una ronda para compartir lo creado.', 1000, 750, 'free' ),
	array( 'La sobremesa', 'Teatro', 22, '20:00', 'Una comedia íntima sobre los encuentros, los recuerdos y aquello que queda por decir.', 800, 1000, 'gorra' ),
	array( 'Feria de pequeñas editoriales', 'Ferias', 26, '15:30', 'Libros, fanzines e ilustración local durante una tarde de encuentro entre lectores y editores.', 900, 900, 'free' ),
);
$terms = array(); $visual_events = array();
foreach ( $rows as $index => $row ) {
	list( $title, $category, $day, $hour, $excerpt, $width, $height, $entry ) = $row;
	if ( ! isset( $terms[ $category ] ) ) {
		$term = wp_insert_term( $category, \CasaEventos\Core\TAXONOMY );
		qa_payment_check( ! is_wp_error( $term ), 'cultural category ' . $category );
		$terms[ $category ] = (int) $term['term_id'];
	}
	$poster = qa_browser_art( 'evento-' . ( $index + 1 ), $width, $height, $index );
	$result = qa_payment_result( \CasaEventos\Core\save_event( 0, array(
		'title' => $title, 'excerpt' => $excerpt,
		'content' => '<p>' . $excerpt . '</p><p>Te esperamos en La Casa del Árbol para compartir una propuesta cultural cercana y abierta al barrio. La sala abre media hora antes del comienzo.</p><p>Programación sintética para revisión visual; este encuentro no se realiza.</p>',
		'start' => sprintf( '%s-%02dT%s', $month, $day, $hour ), 'access_mode' => 'whatsapp',
		'entry_kind' => $entry, 'entry_label' => 'paid' === $entry ? 'Con reserva previa' : '',
		'category_ids' => array( $terms[ $category ] ), 'poster_id' => $poster,
		'listed' => true, 'featured' => $index < 4,
	), 'publish' ), 'cultural event ' . $title );
	\CasaEventos\Commerce\release( $result['id'] );
	$visual_events[] = array( 'id' => $result['id'], 'url' => get_permalink( $result['id'] ), 'title' => $title );
}
// Preserve commerce identity, schedule, category, stock and frozen order snapshots.
// Only the existing buyer event's editorial poster/description are populated.
qa_payment_result( \CasaEventos\Core\save_event( $fixture['event_id'], array(
	'poster_id' => get_post_thumbnail_id( $visual_events[0]['id'] ),
	'content' => '<p>Una noche de canciones y encuentros en La Casa del Árbol.</p><p>Fixture de compra: importes sintéticos, pedido pendiente y pago deshabilitado.</p>',
) ), 'buyer editorial content preserves commerce fixture' );
\CasaEventos\Commerce\release( $fixture['event_id'] );
$hero_images = array();
foreach ( array( 'agenda', 'saberes', 'reservas', 'alquila', 'lacasa' ) as $index => $name ) {
	$hero_images[ $name ] = wp_get_attachment_url( qa_browser_art( 'hero-' . $name, 1600, 1000, $index ) );
}
qa_payment_check( 6 === count( \CasaEventos\Core\Queries::month_events( $month ) ) && 4 === count( \CasaEventos\Core\Queries::featured_events() ), 'six listed cultural events and four featured' );
return compact( 'month', 'visual_events', 'hero_images' );
