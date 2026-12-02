<?php
/** Verify pinned archives before extraction; copy checkout plugin with per-file hashes. */
if ( PHP_SAPI !== 'cli' || ! in_array( $argv[1] ?? '', array( 'verify', 'extract' ), true ) ) { exit( 2 ); }

function qa_fail( $message ) { throw new RuntimeException( $message ); }
/** Read only the four known binary catalogs; never extract paths or execute PHP from the language pack. */
function qa_language_archive( $path, $spec, $destination = null ) {
	if ( ! is_file( $path ) || ! hash_equals( $spec['sha256'], hash_file( 'sha256', $path ) ) ) { qa_fail( 'Missing or modified archive: ' . $spec['archive'] ); }
	$zip = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) { qa_fail( 'Cannot open language archive.' ); }
	try {
		foreach ( array( 'es_AR.mo', 'admin-es_AR.mo', 'admin-network-es_AR.mo', 'continents-cities-es_AR.mo' ) as $name ) {
			$stat = $zip->statName( $name );
			if ( ! $stat || $stat['size'] > 2000000 ) { qa_fail( 'Missing or oversized language catalog.' ); }
			$content = $zip->getFromName( $name );
			if ( false === $content || strlen( $content ) !== $stat['size'] || ! str_contains( $content, 'Language: es_AR' ) ) { qa_fail( 'Invalid es_AR catalog.' ); }
			if ( null !== $destination && false === file_put_contents( $destination . '/' . $name, $content, LOCK_EX ) ) { qa_fail( 'Cannot write language catalog.' ); }
		}
		if ( ! hash_equals( $spec['sha256'], hash_file( 'sha256', $path ) ) ) { qa_fail( 'Language archive changed during verification.' ); }
	} finally { $zip->close(); }
}
function qa_archive( $path, $spec, $extract_to = null ) {
	if ( ! is_file( $path ) || ! hash_equals( $spec['sha256'], hash_file( 'sha256', $path ) ) ) { qa_fail( 'Missing or modified archive: ' . $spec['archive'] ); }
	$zip = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) { qa_fail( 'Cannot open archive.' ); }
	try {
		$seen = array(); $total = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$stat = $zip->statIndex( $i ); $name = $stat['name']; $trimmed = rtrim( $name, '/' );
			if ( ! str_starts_with( $name, $spec['root'] . '/' ) || preg_match( '~(^|/)\.\.?(/|$)|[\\\\:\x00-\x1f]|//~', $name )
				|| str_ends_with( $trimmed, '.' ) || str_ends_with( $trimmed, ' ' ) || isset( $seen[ strtolower( $trimmed ) ] ) ) { qa_fail( 'Unsafe or duplicate archive path.' ); }
			$seen[ strtolower( $trimmed ) ] = true;
			$zip->getExternalAttributesIndex( $i, $opsys, $attributes );
			if ( 0120000 === ( ( (int) $attributes >> 16 ) & 0170000 ) ) { qa_fail( 'Archive contains a symbolic link.' ); }
			$total += $stat['size'];
			if ( $total > 250000000 ) { qa_fail( 'Archive exceeds extraction budget.' ); }
		}
		$required = 'astra' === $spec['root'] ? array( 'style.css', 'functions.php', 'header.php', 'footer.php' ) : ( 'wordpress' === $spec['root']
			? array( 'wp-load.php', 'wp-settings.php', 'wp-admin/includes/upgrade.php', 'wp-includes/version.php' )
			: array( 'woocommerce.php', 'readme.txt', 'includes/class-woocommerce.php', 'includes/class-wc-order.php' ) );
		foreach ( $required as $relative ) { if ( ! isset( $seen[ strtolower( $spec['root'] . '/' . $relative ) ] ) ) { qa_fail( 'Missing expected archive file: ' . $relative ); } }
		$meta_name = $spec['root'] . ( 'astra' === $spec['root'] ? '/style.css' : ( 'wordpress' === $spec['root'] ? '/wp-includes/version.php' : '/woocommerce.php' ) );
		$metadata = $zip->getFromName( $meta_name );
		$pattern = 'wordpress' === $spec['root'] ? '/\$wp_version\s*=\s*\'([^\']+)\'/' : '/^\s*\*\s*Version:\s*([^\s]+)\s*$/m';
		if ( 'astra' === $spec['root'] ) { $pattern = '/^Version:\s*([^\s]+)\s*$/m'; }
		if ( ! is_string( $metadata ) || ! preg_match( $pattern, $metadata, $match ) || $match[1] !== $spec['version'] ) { qa_fail( 'Archive executable version mismatch.' ); }
		if ( 'woocommerce' === $spec['root'] ) {
			$readme = $zip->getFromName( 'woocommerce/readme.txt' );
			if ( ! is_string( $readme ) || ! preg_match( '/^Stable tag:\s*([^\s]+)\s*$/mi', $readme, $tag )
				|| $tag[1] !== $spec['bundled_stable_tag'] ) { qa_fail( 'WooCommerce bundled Stable tag mismatch.' ); }
		}
		// Stream each member. This catches corrupt or truncated compressed data.
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i ); if ( str_ends_with( $name, '/' ) ) { continue; }
			$stream = $zip->getStream( $name ); if ( ! $stream ) { qa_fail( 'Corrupt archive member.' ); }
			$read = 0; while ( ! feof( $stream ) ) { $chunk = fread( $stream, 65536 ); if ( false === $chunk ) { qa_fail( 'Corrupt archive stream.' ); } $read += strlen( $chunk ); }
			fclose( $stream );
			if ( $read !== $zip->statIndex( $i )['size'] ) { qa_fail( 'Archive member size mismatch.' ); }
		}
		if ( null !== $extract_to ) {
			if ( ! hash_equals( $spec['sha256'], hash_file( 'sha256', $path ) ) ) { qa_fail( 'Archive changed before extraction.' ); }
			if ( ! $zip->extractTo( $extract_to ) ) { qa_fail( 'Archive extraction failed.' ); }
			if ( ! hash_equals( $spec['sha256'], hash_file( 'sha256', $path ) ) ) { qa_fail( 'Archive changed during extraction.' ); }
		}
	} finally { $zip->close(); }
	return $spec['version'];
}

try {
	if ( ! extension_loaded( 'zip' ) ) { qa_fail( 'PHP zip extension missing.' ); }
	$manifest = json_decode( file_get_contents( __DIR__ . '/artifacts.json' ), true, 512, JSON_THROW_ON_ERROR );
	$browser = 'browser' === ( $argv[2] ?? '' );
	if ( $browser ) { $manifest += json_decode( file_get_contents( __DIR__ . '/browser-artifacts.json' ), true, 512, JSON_THROW_ON_ERROR ); }
	$artifacts = getenv( 'LCDA_QA_ARTIFACT_DIR' );
	if ( ! is_dir( $artifacts ) ) { qa_fail( 'Artifact directory unavailable.' ); }
	$mode = $argv[1]; $root = getenv( 'LCDA_QA_ROOT' );
	if ( 'extract' === $mode && ( ! $root || ! is_dir( $root ) || trim( (string) @file_get_contents( $root . '/owner.id' ) ) !== getenv( 'LCDA_TEST_ID' ) ) ) { qa_fail( 'Execution root identity mismatch.' ); }
	foreach ( $manifest as $name => $spec ) {
		if ( 'wordpress-es_AR' === $name ) {
			if ( $spec['version'] !== $manifest['wordpress']['version'] ) { qa_fail( 'Language pack WordPress version mismatch.' ); }
			$target = 'extract' === $mode ? $root . '/site/wordpress/wp-content/languages' : null;
			if ( $target && ! is_dir( $target ) && ! mkdir( $target, 0700, true ) ) { qa_fail( 'Cannot create language directory.' ); }
			qa_language_archive( $artifacts . '/' . $spec['archive'], $spec, $target );
			echo "VERIFIED $name $spec[version] $spec[sha256]\n";
			continue;
		}
		$target = 'extract' === $mode ? $root . ( 'wordpress' === $name ? '/site' : ( 'astra' === $name ? '/site/wordpress/wp-content/themes' : '/site/wordpress/wp-content/plugins' ) ) : null;
		if ( $target && ! is_dir( $target ) && ! mkdir( $target, 0700, true ) ) { qa_fail( 'Cannot create extraction directory.' ); }
		qa_archive( $artifacts . '/' . $spec['archive'], $spec, $target );
		echo "VERIFIED $name $spec[version] $spec[sha256]\n";
	}
	if ( 'extract' === $mode ) {
		$site = $root . '/site/wordpress';
		$copies = array( 'plugins/casa-eventos' );
		if ( $browser ) { $copies[] = 'themes/la-casa-del-arbol'; }
		foreach ( $copies as $copy ) {
			$source = dirname( __DIR__, 3 ) . '/' . $copy;
			$destination = $site . '/wp-content/' . $copy;
			if ( is_dir( $destination ) || ! mkdir( $destination, 0700, true ) ) { qa_fail( 'Copy destination exists or cannot be created.' ); }
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $source, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
			$count = 0;
			foreach ( $iterator as $file ) {
				if ( $file->isLink() ) { qa_fail( 'Copy source contains a link.' ); }
				$relative = substr( $file->getPathname(), strlen( $source ) + 1 ); $to = $destination . '/' . $relative;
				if ( $file->isDir() ) { if ( ! is_dir( $to ) && ! mkdir( $to, 0700, true ) ) { qa_fail( 'Cannot create copy directory.' ); } }
				elseif ( $file->isFile() ) { if ( ! copy( $file->getPathname(), $to ) || ! hash_equals( hash_file( 'sha256', $file->getPathname() ), hash_file( 'sha256', $to ) ) ) { qa_fail( 'Copy hash mismatch.' ); } $count++; }
				else { qa_fail( 'Unexpected copy source entry.' ); }
			}
			echo "VERIFIED $copy copy $count files\n";
		}
	}
} catch ( Throwable $error ) { fwrite( STDERR, 'FAIL ' . $error->getMessage() . "\n" ); exit( 1 ); }
