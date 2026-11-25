<?php
/** Cross-platform, offline static checks for the repository. */

if ( PHP_SAPI !== 'cli' || $argc !== 2 || $argv[1] !== 'static' ) {
	fwrite( STDERR, "Usage: php qa.php static\n" );
	exit( 2 );
}

$root = __DIR__;
$php = getenv( 'PHP' ) ?: PHP_BINARY;
$node = getenv( 'NODE' ) ?: 'node';
$failed = array();
$passed = array();

/** Execute without a shell, preserving spaces in Windows paths and exit codes. */
function qa_run( array $command, $cwd ) {
	$process = @proc_open( $command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $cwd );
	if ( ! is_resource( $process ) ) {
		return array( 127, 'Could not start: ' . $command[0] );
	}
	fclose( $pipes[0] );
	$output = stream_get_contents( $pipes[1] );
	$error = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	return array( proc_close( $process ), trim( $output . "\n" . $error ), $output );
}

function qa_step( $name, $ok, $detail = '' ) {
	global $failed, $passed;
	if ( $ok ) {
		$passed[] = $name;
	} else {
		$failed[] = $name;
	}
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $detail !== '' ? ': ' . $detail : '' ) . "\n";
}

foreach ( array( 'PHP' => array( $php, '-v' ), 'Node' => array( $node, '--version' ), 'Git' => array( 'git', '--version' ) ) as $name => $command ) {
	list( $code, $output ) = qa_run( $command, $root );
	if ( $code !== 0 ) {
		qa_step( $name . ' available', false, $output );
		exit( 1 );
	}
}

$required = array(
	'plugins/casa-eventos/tests/run.php',
	'plugins/casa-eventos/tests/bootstrap.php',
	'plugins/casa-eventos/tests/check-architecture.php',
	'themes/la-casa-del-arbol/tests/test-event-whatsapp.php',
	'plugins/casa-eventos/tests/event-panel.test.cjs',
	'plugins/casa-eventos/tests/operational.test.cjs',
	'plugins/casa-eventos/tests/ticket-selector.test.cjs',
	'plugins/casa-eventos/tests/payment-dispatch-race.test.cjs',
);
$scripts = array(
	'plugins/casa-eventos/tests/payment-dispatch-race.test.cjs',
	'plugins/casa-eventos/assets/admin/event-panel.js',
	'plugins/casa-eventos/assets/admin/operational.js',
	'plugins/casa-eventos/assets/public/ticket-selector.js',
	'themes/la-casa-del-arbol/assets/js/hero-carousel.js',
	'themes/la-casa-del-arbol/assets/js/mobile-menu.js',
);
$missing = array();
foreach ( array_merge( $required, $scripts ) as $path ) {
	if ( ! is_file( $root . '/' . $path ) ) {
		$missing[] = $path;
	}
}
$phpTests = glob( $root . '/plugins/casa-eventos/tests/test-*.php' );
if ( ! $phpTests ) {
	$missing[] = 'plugins/casa-eventos/tests/test-*.php';
}
if ( $missing ) {
	qa_step( 'required files', false, implode( ', ', $missing ) );
	exit( 1 );
}

list( $code, $message, $paths ) = qa_run( array( 'git', 'ls-files', '-z', '--', '*.php' ), $root );
if ( $code !== 0 ) {
	qa_step( 'tracked PHP discovery', false, $message );
	exit( 1 );
}
$files = array_values( array_filter( explode( "\0", $paths ), static function ( $path ) { return $path !== ''; } ) );
if ( ! in_array( 'qa.php', $files, true ) ) {
	$files[] = 'qa.php'; // Include this runner before its first commit.
}
sort( $files );
$lintErrors = array();
foreach ( $files as $path ) {
	if ( ! is_file( $root . '/' . $path ) ) {
		$lintErrors[] = $path . ': tracked file missing';
		continue;
	}
	list( $code, $output ) = qa_run( array( $php, '-l', $root . '/' . $path ), $root );
	if ( $code !== 0 ) {
		$lintErrors[] = $path . ': ' . $output;
	}
}
qa_step( 'PHP lint', ! $lintErrors, count( $files ) . ' files' . ( $lintErrors ? "\n" . implode( "\n", $lintErrors ) : '' ) );

$syntaxErrors = array();
foreach ( $scripts as $path ) {
	list( $code, $output ) = qa_run( array( $node, '--check', $root . '/' . $path ), $root );
	if ( $code !== 0 ) {
		$syntaxErrors[] = $path . ': ' . $output;
	}
}
qa_step( 'JavaScript syntax', ! $syntaxErrors, count( $scripts ) . ' files' . ( $syntaxErrors ? "\n" . implode( "\n", $syntaxErrors ) : '' ) );

// The race fixture uses the unflagged node:sqlite DatabaseSync API and child processes.
$nodeRaceProbe = <<<'JS'
const [major, minor] = process.versions.node.split('.').map(Number);
if (major < 22 || (major === 22 && minor < 13)) {
  console.error('Payment dispatch race requires Node.js 22.13 or newer.');
  process.exit(2);
}
try {
  const { DatabaseSync } = require('node:sqlite');
  const { spawn } = require('node:child_process');
  if (typeof DatabaseSync !== 'function' || typeof spawn !== 'function') throw new Error('missing API');
  const db = new DatabaseSync(':memory:');
  db.exec('CREATE TABLE probe (value INTEGER)');
  if (db.prepare('INSERT INTO probe VALUES (?)').run(1).changes !== 1
    || db.prepare('SELECT value FROM probe').get().value !== 1) throw new Error('SQLite unavailable');
  db.close();
} catch (error) {
  console.error('Payment dispatch race requires working node:sqlite DatabaseSync.');
  process.exit(2);
}
JS;
list( $raceProbeCode, $raceProbeOutput ) = qa_run( array( $node, '-e', $nodeRaceProbe ), $root );
qa_step( 'Payment dispatch race runtime', $raceProbeCode === 0,
	'exit ' . $raceProbeCode . ( $raceProbeOutput !== '' ? "\n" . $raceProbeOutput : '' ) );

$checks = array(
	'PHP tests' => array( $php, $root . '/plugins/casa-eventos/tests/run.php' ),
	'Architecture' => array( $php, $root . '/plugins/casa-eventos/tests/check-architecture.php' ),
	'Theme PHP test' => array( $php, $root . '/themes/la-casa-del-arbol/tests/test-event-whatsapp.php' ),
	'Admin panel JS test' => array( $node, $root . '/plugins/casa-eventos/tests/event-panel.test.cjs' ),
	'Operational JS test' => array( $node, $root . '/plugins/casa-eventos/tests/operational.test.cjs' ),
	'Ticket selector JS test' => array( $node, $root . '/plugins/casa-eventos/tests/ticket-selector.test.cjs' ),
	'Payment dispatch race test' => array( $node, $root . '/plugins/casa-eventos/tests/payment-dispatch-race.test.cjs' ),
);
foreach ( $checks as $name => $command ) {
	list( $code, $output ) = qa_run( $command, $root );
	qa_step( $name, $code === 0, 'exit ' . $code . ( $output !== '' ? "\n" . $output : '' ) );
}

echo 'QA static: ' . count( $passed ) . ' passed, ' . count( $failed ) . ' failed' . "\n";
exit( $failed ? 1 : 0 );
