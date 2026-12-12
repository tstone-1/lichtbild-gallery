<?php
/** Build an actual Media Library item and two embeds on the disposable site. */
if ( ! defined( 'WP_CLI' ) || ABSPATH !== getenv( 'LICHTBILD_TEST_SITE' ) . '/' ) {
	throw new RuntimeException( 'Requires a disposable site.' );
}
$id     = (int) get_option( 'test_gallery' );
$image  = (int) get_option( 'test_image' );
$upload = wp_upload_bits( 'tiles.png', null, file_get_contents( dirname( __DIR__ ) . '/.wordpress-org/icon-256x256.png' ) );
if ( $upload['error'] ) {
	throw new RuntimeException( $upload['error'] );
}
update_attached_file( $image, $upload['file'] );
wp_update_attachment_metadata( $image, wp_generate_attachment_metadata( $image, $upload['file'] ) );
$record = get_post_meta( $id, '_lichtbild_gallery', true );
// A single page takes the grid path on clicks and the AJAX path on reload.
$record['settings']['pagination'] = true;
$record['settings']['per_page']   = 1;
$record['items'][0]['title']   = 'It&#8217;s a test';
$record['items'][0]['alt']     = 'Black &amp; white';
$record['items'][0]['caption'] = '&lt;em&gt; and <em>real</em>';
update_post_meta( $id, '_lichtbild_gallery', $record );
update_option( 'permalink_structure', '' );
$post = wp_insert_post(
	array(
		'post_title'   => 'Two galleries',
		'post_status'  => 'publish',
		'post_content' => "[lichtbild-gallery id=\"$id\"]\n\n<!-- wp:lichtbild/gallery {\"id\":$id} /-->",
	),
	true
);
if ( is_wp_error( $post ) ) {
	throw new RuntimeException( $post->get_error_message() );
}
file_put_contents( ABSPATH . 'fixture.json', wp_json_encode( compact( 'id', 'image', 'post' ) ) );
