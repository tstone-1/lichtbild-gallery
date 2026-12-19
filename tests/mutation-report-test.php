<?php
/**
 * Proves an equal check count cannot hide a change of names.
 *
 * Run after php tests/make-fixture.php. B25 normally kills "item has a link".
 * Rename that row only when it fails, so the baseline keeps its original name.
 *
 * @package Lichtbild\Tests
 */

require_once __DIR__ . '/mutation-runner.php';

$path     = __DIR__ . '/render-test.php';
$original = file_get_contents( $path );
$changed  = str_replace(
	'$status, $name, $examined,',
	'$status, ( "item has a link" === $name && $result["fail"] ) ? "replacement row" : $name, $examined,',
	$original,
	$count
);

if ( 1 !== $count ) {
	throw new RuntimeException( 'Expected one report row formatter.' );
}

$result = lichtbild_run_mutant(
	$path,
	$original,
	$changed,
	static function () {
		$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/mutations.php' )
			. ' --fixture=' . escapeshellarg( __DIR__ . '/fixture-synthetic.json' ) . ' B25';
		exec( $command . ' 2>&1', $lines, $status );
		return array( $status, implode( "\n", $lines ) );
	}
);

list( $status, $output ) = $result;
if ( 1 !== $status
	|| ! preg_match( '/^B25\h+VANISHED\h+([1-9]\d*) checks reported, baseline \1\b/m', $output )
	|| ! preg_match( '/^\h+gone: item has a link$/m', $output )
	|| ! preg_match( '/^\h+new:  replacement row$/m', $output )
) {
	echo "[FAIL] expected a replacement at equal counts\n" . $output . "\n";
	exit( 1 );
}

echo "[OK] VANISHED reports both names at equal counts\n";
