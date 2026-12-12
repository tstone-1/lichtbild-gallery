<?php
/** Synthetic site only. Run through wordpress-test.py, one process per phase. */
if ( ABSPATH !== getenv( 'LICHTBILD_TEST_SITE' ) . '/' || ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() || 'gallery' !== DB_NAME || 'http://127.0.0.1' !== home_url() ) {
	throw new RuntimeException( 'Requires a disposable site.' );
}

$check = static function ( $ok, $what ) {
	if ( ! $ok ) {
		throw new RuntimeException( $what );
	}
};
$phase     = $args[0];
$migration = new Lichtbild_Migration( new Lichtbild_Settings() );
$id        = (int) get_option( 'test_gallery' );
$image     = (int) get_option( 'test_image' );
$schema    = (int) get_option( 'lichtbild_schema_version' );
$legacy    = get_option( 'test_original' );

switch ( $phase ) {
	case 'failed':
		$check( 0 === $schema && 'generic' === get_option( 'lichtbild_slug_scheme' ), 'Schema failure did not land' );
		update_option( 'permalink_structure', '/%postname%/' );
		update_option( 'rewrite_rules', array( 'stale' => 'index.php' ) );
		break;
	case 'retry':
		global $wp_rewrite;
		$rules = $wp_rewrite->wp_rewrite_rules();
		$check( 2 === $schema && ! isset( $rules['stale'] ) && str_contains( implode( ' ', $rules ), 'lichtbild_gallery=' ), 'Stale rewrite rules' );
		// Model an existing Envira installation on the next bootstrap.
		$image = wp_insert_attachment( array( 'post_title' => 'Test', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ) );
		$id    = wp_insert_post( array( 'post_title' => 'Test gallery', 'post_type' => 'envira', 'post_status' => 'publish' ) );
		$check( $id > 0 && $image > 0, 'Fixture insert' );
		$legacy = array( 'gallery' => array( $image => array( 'caption' => 'original', 'status' => 'active' ) ) );
		update_post_meta( $id, '_eg_gallery_data', $legacy );
		update_option( 'test_original', $legacy );
		update_option( 'test_gallery', $id );
		update_option( 'test_image', $image );
		delete_option( 'lichtbild_schema_version' );
		delete_option( 'lichtbild_slug_scheme' );
		break;
	case 'interrupt':
		$check( 0 === $schema && 'envira' === get_post_type( $id ), 'Legacy precondition' );
		// Refuse only the final schema change after the rows have moved.
		add_filter( 'pre_update_option_lichtbild_schema_version', static fn( $new, $old ) => 2 === (int) $new ? $old : $new, 10, 2 );
		$result = $migration->migrate();
		$check( 1 === $result['galleries'] && ! empty( $result['errors'] ), 'Final schema write was not refused' );
		break;
	case 'recover':
		$check( 1 === $schema && 'lichtbild_gallery' === get_post_type( $id ), 'Partial migration declared complete' );
		$result = $migration->rollback();
		$check( empty( $result['errors'] ) && 1 === $result['galleries'], 'Stranded gallery rollback' );
		$result = $migration->migrate();
		$check( empty( $result['errors'] ) && 1 === $result['galleries'], 'Migration retry' );
		break;
	case 'save':
		$check( 2 === $schema && post_type_exists( 'lichtbild_gallery' ), 'Registration after migration' );
		$record = get_post_meta( $id, '_lichtbild_gallery', true );
		$check( 'original' === $record['items'][0]['caption'], 'Conversion' );
		$_POST = array(
			'lichtbild_editor_nonce' => wp_create_nonce( 'lichtbild_editor_' . $id ),
			'lichtbild_editor_nonce_items_complete' => 1,
			'lichtbild_editor_nonce_settings_complete' => 1,
			'lichtbild_order' => 'a',
			'lichtbild_settings' => array(),
			'lichtbild_items' => array( 'a' => array( 'id' => $image, 'caption' => 'edited', 'tags' => 'shared' ) ),
		);
		add_filter( 'wp_die_handler', static fn() => static function ( $message ) {
			throw new RuntimeException( $message );
		}, PHP_INT_MAX );
		$save = static function ( $expected ) use ( $id, $check ) {
			$message = '';
			try {
				wp_update_post( array( 'ID' => $id ) );
			} catch ( RuntimeException $error ) {
				$message = $error->getMessage();
			}
			$check( $expected ? str_contains( $message, $expected ) : '' === $message, 'Unexpected save result ' . $message );
		};
		$reject = static fn( $value, $post, $key ) => '_lichtbild_gallery' === $key ? false : $value;
		add_filter( 'update_post_metadata', $reject, 10, 3 );
		$save( 'gallery could not be saved' );
		remove_filter( 'update_post_metadata', $reject );
		$check( $record === get_post_meta( $id, '_lichtbild_gallery', true ) && ! term_exists( 'shared', 'lichtbild_tag' ), 'Failed save changed data' );
		$reject_term = static fn() => new WP_Error( 'refused' );
		add_filter( 'pre_insert_term', $reject_term );
		$save( "image $image" );
		remove_filter( 'pre_insert_term', $reject_term );
		$check( 'edited' === get_post_meta( $id, '_lichtbild_gallery', true )['items'][0]['caption'] && ! term_exists( 'shared', 'lichtbild_tag' ), 'Partial save' );
		$save( '' );
		break;
	case 'rollback':
		$check( has_term( 'shared', 'lichtbild_tag', $image ), 'Tags-only retry' );
		$result = $migration->rollback();
		$check( empty( $result['errors'] ) && 1 === $result['galleries'] && 1 === $result['terms'], 'Rollback' );
		break;
	case 'repeat':
		$check( 1 === $schema && 'envira' === get_post_type( $id ) && $legacy === get_post_meta( $id, '_eg_gallery_data', true ), 'Original lost' );
		$result = $migration->migrate();
		$check( empty( $result['errors'] ) && 1 === $result['kept'], 'Edited record overwritten' );
		break;
	case 'verify':
		$check( 2 === $schema && 'lichtbild_gallery' === get_post_type( $id ) && has_term( 'shared', 'lichtbild_tag', $image ), 'Restored gallery and tag' );
		$check( 'edited' === get_post_meta( $id, '_lichtbild_gallery', true )['items'][0]['caption'], 'Lost edit' );
		break;
	default:
		throw new RuntimeException( 'Unknown phase' );
}
file_put_contents( ABSPATH . 'completed', $phase );
