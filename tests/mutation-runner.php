<?php
/**
 * Runs one test only after verifying the changed bytes. Both suites edit their own
 * sources in place, so a failed restore must stop the entire run.
 *
 * @param string   $path     Source path.
 * @param string   $original Original source bytes.
 * @param string   $changed  Mutated source bytes.
 * @param callable $test     Test command.
 * @return array Test result.
 */
function lichtbild_run_mutant( $path, $original, $changed, callable $test ) {
	if ( $changed === $original ) {
		throw new RuntimeException( 'BROKEN: no change in ' . $path );
	}

	try {
		if ( strlen( $changed ) !== file_put_contents( $path, $changed ) || file_get_contents( $path ) !== $changed ) {
			throw new RuntimeException( 'BROKEN: mutation did not land in ' . $path );
		}
		return $test();
	} finally {
		if ( strlen( $original ) !== file_put_contents( $path, $original ) || file_get_contents( $path ) !== $original ) {
			throw new RuntimeException( 'BROKEN: failed to restore ' . $path );
		}
	}
}
