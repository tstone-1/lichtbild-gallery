<?php
/**
 * Proves the focused tests for the new creation and metadata paths can go red.
 *
 *     php tests/feature-mutations.php
 *
 * Each edit is required to occur exactly once, change the file's digest, fail the named test,
 * and print the predicted failing assertion. Every file is restored byte for byte.
 *
 * @package Lichtbild\Tests
 */

ini_set( 'display_errors', 'stderr' );

require_once __DIR__ . '/mutation-runner.php';

$root = dirname( __DIR__ ) . '/';

$mutations = array(
	array(
		'id' => 'FR5',
		'file' => 'assets/js/editor.js',
		'find' => "\$( this ).find( '.lichtbild-editor__tags' ).val( value );",
		'replace' => '// duplicate update omitted',
		'test' => 'editor-js-test.js',
		'expect' => 'tag edits update another occurrence',
	),
	array(
		'id' => 'FR6',
		'file' => 'assets/js/editor.js',
		'find' => "tags = \$( this ).find( '.lichtbild-editor__tags' ).val();",
		'replace' => '// unsaved tag edit ignored',
		'test' => 'editor-js-test.js',
		'expect' => 'new occurrence inherits unsaved tags',
	),
	array(
		'id' => 'FR1',
		'file' => 'includes/class-lichtbild-item.php',
		'find' => "return \$this->lightbox_source( 'full' );",
		'replace' => '// cropped source incorrectly retained',
		'test' => 'review-regressions-test.php',
		'expect' => 'cropped source falls back to the uncropped image',
	),
	array(
		'id' => 'FR2',
		'file' => 'includes/class-lichtbild-editor.php',
		'find' => "isset( \$tags[ \$record['id'] ] ) && \$tags[ \$record['id'] ] !== \$row['tags']",
		'replace' => 'false',
		'test' => 'review-regressions-test.php',
		'expect' => 'conflicting tags refuse the save before any write',
	),
	array(
		'id' => 'FR3',
		'file' => 'assets/js/lichtbild.js',
		'find' => '(?:lichtbild|atelier|tivira)',
		'replace' => '(?:lichtbild|tivira)',
		'test' => 'frontend-js-test.js',
		'expect' => 'Atelier links retain the same gallery and image',
	),
	array(
		'id' => 'FR4',
		'file' => 'assets/js/lichtbild.js',
		'find' => "( wantedKey ? slides[ i ].key === wantedKey : slides[ i ].id )",
		'replace' => 'true',
		'test' => 'frontend-js-test.js',
		'expect' => 'second occurrence keeps its caption and position, pagination=true',
	),
	array(
		'id' => 'FC5',
		'file' => 'includes/class-lichtbild-block.php',
		'find' => 'if ( ! is_array( $raw ) || ! isset( $_POST[\'images_complete\'] ) ) {',
		'replace' => 'if ( ! is_array( $raw ) ) {',
		'test' => 'block-create-test.php',
		'expect' => 'a truncated image selection creates no partial gallery',
	),
	array(
		'id'      => 'FC1',
		'file'    => 'includes/class-lichtbild-block.php',
		'find'    => "\t\t\tif ( ! wp_attachment_is_image( \$id ) ) {",
		'replace' => "\t\t\tif ( false ) {",
		'test'    => 'block-create-test.php',
		'expect'  => 'a PDF attachment refuses the whole request',
	),
	array(
		'id'      => 'FI1',
		'file'    => 'includes/class-lichtbild-assets.php',
		'find'    => "__( 'Close', 'lichtbild-gallery' )",
		'replace' => "__( 'Close', 'lichtbild' )",
		'test'    => 'i18n-test.php',
		'expect'  => 'wrong text domain',
	),
	array(
		'id'      => 'FC9',
		'file'    => 'includes/class-lichtbild-block.php',
		'find'    => "get_edit_post_link( \$post_id, 'raw' )",
		'replace' => 'get_edit_post_link( $post_id )',
		'test'    => 'block-create-test.php',
		'expect'  => 'the answer names the gallery so the editor can link to it',
	),
	array(
		'id'      => 'FC2',
		'file'    => 'includes/class-lichtbild-block.php',
		'find'    => "\t\tif ( false === \$stored ) {",
		'replace' => "\t\tif ( false ) {",
		'test'    => 'block-create-test.php',
		'expect'  => 'a record that will not store answers an error, not an id',
	),
	array(
		'id'      => 'FC3',
		'file'    => 'includes/class-lichtbild-block.php',
		'find'    => "\t\t\twp_delete_post( \$post_id, true );",
		'replace' => "\t\t\t// orphan deliberately left behind.",
		'test'    => 'block-create-test.php',
		'expect'  => 'the draft it could not record is force-deleted, not left behind',
	),
	array(
		'id'      => 'FC4',
		'file'    => 'assets/js/blocks.js',
		'find'    => "\t\t\t\t\tdisabled: busy,\n\t\t\t\t\toptions:",
		'replace' => "\t\t\t\t\tdisabled: false,\n\t\t\t\t\toptions:",
		'test'    => 'blocks-js-test.js',
		'expect'  => 'the chooser is disabled while the request is in flight',
	),
	array(
		'id'      => 'FM1',
		'file'    => 'includes/class-lichtbild-gallery.php',
		'find'    => "\t\t\t\$item->use_live_metadata( \$live );",
		'replace' => "\t\t\t\$item->use_live_metadata( false );",
		'test'    => 'live-metadata-test.php',
		'expect'  => 'a gallery with the setting on switches every one of its items on',
	),
	array(
		'id'      => 'FM2',
		'file'    => 'includes/class-lichtbild-config.php',
		'find'    => "\t\t\t'live_metadata'       => false,",
		'replace' => "\t\t\t'live_metadata'       => true,",
		'test'    => 'live-metadata-test.php',
		'expect'  => 'the setting exists and defaults to off',
	),
	array(
		'id'      => 'FM3',
		'file'    => 'includes/class-lichtbild-config.php',
		'find'    => "\t\t\tif ( is_bool( \$default ) ) {",
		'replace' => "\t\t\tif ( is_bool( \$default ) && 'live_metadata' !== \$key ) {",
		'test'    => 'live-metadata-test.php',
		'expect'  => 'a ticked checkbox switches the setting on, as a boolean',
	),
);

/**
 * Runs one focused test.
 *
 * @param string $file Test filename under tests/.
 *
 * @return array{status:int,output:string}
 */
function lichtbild_feature_test( $file ) {
	$command = str_ends_with( $file, '.js' )
		? 'node ' . escapeshellarg( __DIR__ . '/' . $file )
		: escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/' . $file );
	$lines   = array();
	$status  = 0;

	exec( $command . ' 2>&1', $lines, $status );

	return array( 'status' => $status, 'output' => implode( "\n", $lines ) );
}

$tests = array_values( array_unique( array_column( $mutations, 'test' ) ) );

foreach ( $tests as $test ) {
	$baseline = lichtbild_feature_test( $test );

	if ( 0 !== $baseline['status'] ) {
		printf( "[ERROR] baseline is red: %s\n%s\n", $test, $baseline['output'] );
		exit( 1 );
	}
}

$problems = 0;

foreach ( $mutations as $mutation ) {
	$path     = $root . $mutation['file'];
	$original = (string) file_get_contents( $path );
	$found    = substr_count( $original, $mutation['find'] );

	if ( 1 !== $found ) {
		printf( "[FAIL] %s target occurs %d times in %s\n", $mutation['id'], $found, $mutation['file'] );
		$problems++;
		continue;
	}

	$changed = str_replace( $mutation['find'], $mutation['replace'], $original );
	$result  = lichtbild_run_mutant( $path, $original, $changed, static fn() => lichtbild_feature_test( $mutation['test'] ) );

	// The named assertion itself must fail. A passing line with this label plus an
	// unrelated failure elsewhere is not evidence that this guard is covered.
	$killed   = 0 !== $result['status']
		&& 1 === preg_match( '/^\[FAIL\]\h+' . preg_quote( $mutation['expect'], '/' ) . '(?=\h|$)/m', $result['output'] );

	if ( $killed ) {
		printf( "[OK]   %s killed: %s\n", $mutation['id'], $mutation['expect'] );
		continue;
	}

	printf( "[FAIL] %s %s\n", $mutation['id'], $mutation['expect'] );
	printf( "       status=%d\n", $result['status'] );
	$problems++;
}

printf( "\nmutations: %d, problems: %d\n", count( $mutations ), $problems );
exit( $problems > 0 ? 1 : 0 );
