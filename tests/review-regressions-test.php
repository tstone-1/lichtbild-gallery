<?php
/** Regression checks for repeated images and cropped lightbox sources. Run: php tests/review-regressions-test.php */
ini_set( 'display_errors', 'stderr' );
define( 'ABSPATH', __DIR__ );
define( 'LICHTBILD_DIR', dirname( __DIR__ ) . '/' );
define( 'LICHTBILD_URL', 'https://example.test/plugin/' );
define( 'LICHTBILD_VERSION', 'test' );
define( 'LICHTBILD_FILE', LICHTBILD_DIR . 'lichtbild-gallery.php' );
require __DIR__ . '/wp-stubs.php';
require LICHTBILD_DIR . 'includes/class-lichtbild-metabox-editor.php';
foreach ( glob( LICHTBILD_DIR . 'includes/class-*.php' ) as $file ) {
	require_once $file;
}
$site = new Lichtbild_Test_Site();
Lichtbild_Test_Site::$instance = $site;
$site->siteurl = 'https://example.test';
$site->capabilities = true;
$site->taxonomies = array( array( 'taxonomy' => 'lichtbild_tag' ) );
$site->options = array( 'lichtbild_schema_version' => 2, 'lichtbild_slug_scheme' => 'generic' );
$site->attachments[7] = array( 'data' => array(
	'file' => 'photo.jpg', 'width' => 2000, 'height' => 1000,
	'sizes' => array(
		'thumbnail' => array( 'file' => 'square.jpg', 'width' => 150, 'height' => 150 ),
		'large' => array( 'file' => 'large.jpg', 'width' => 1000, 'height' => 500 ),
	),
) );
$site->posts[1] = array( 'post_type' => 'lichtbild_gallery', 'post_status' => 'publish' );
$site->galleries[1] = array( 'status' => 'publish', 'lichtbild' => array() );
$failures = 0;
$checks = 0;
function review_check( $name, $condition ) {
	global $checks, $failures;
	++$checks;
	if ( ! $condition ) { ++$failures; }
	fwrite( STDERR, ( $condition ? '[OK] ' : '[FAIL] ' ) . $name . "\n" );
}
$record = array( 'id' => 7, 'status' => 'active', 'caption' => 'first' );
$a = new Lichtbild_Item( 7, $record );
$b = new Lichtbild_Item( 7, array_merge( $record, array( 'caption' => 'second' ) ) );
$gallery = new Lichtbild_Gallery( 1, array( 'pagination' => true, 'per_page' => 1, 'row_height' => 350 ), array( $a, $b ) );
review_check( 'duplicate occurrences have distinct keys', $gallery->item_key( $a ) !== $gallery->item_key( $b ) );
review_check( 'page two retains its occurrence key', $gallery->item_key( $gallery->page_items( 2 )[0] ) === $gallery->item_key( $b ) );
$renderer = new Lichtbild_Renderer( new Lichtbild_Assets( new Lichtbild_Settings() ) );
if ( '--html' === ( $argv[1] ?? '' ) ) {
	$markup = $renderer->gallery( $gallery );
	review_check( 'browser fixture contains the gallery item', str_contains( $markup, 'class="lichtbild-item' ) && strlen( $markup ) === file_put_contents( $argv[2], $markup ) );
}
$html = $renderer->items( $gallery, array( $b ) );
review_check( 'rendered occurrence key is carried to the browser', false !== strpos( $html, 'data-lichtbild-key="7:1"' ) );
$crop = $a->lightbox_source( 'thumbnail' );
$normal = $a->lightbox_source( 'large' );
review_check( 'cropped source falls back to the uncropped image', str_ends_with( $crop['url'], '/photo.jpg' ) && 2000 === $crop['width'] && 1000 === $crop['height'] );
review_check( 'uncropped derivative retains full viewport geometry', str_ends_with( $normal['url'], '/large.jpg' ) && 2000 === $normal['width'] );
review_check( 'srcset stub excludes uncropped images from square selection', false === wp_get_attachment_image_srcset( 7, 'thumbnail' ) );
review_check( 'uncropped selection still has responsive candidates', false !== strpos( $normal['srcset'], '2000w' ) && false === strpos( $normal['srcset'], 'square' ) );

$editor = new Lichtbild_Editor( new Lichtbild_Settings(), new Lichtbild_Repository( 'lichtbild_gallery', 'lichtbild_album', 'lichtbild_tag', true ) );
$_POST = array(
	'lichtbild_editor_nonce' => wp_create_nonce( 'lichtbild_editor_1' ),
	'lichtbild_editor_nonce_items_complete' => 1,
	'lichtbild_editor_nonce_settings_complete' => 1,
	'lichtbild_order' => 'a,b', 'lichtbild_settings' => array(),
	'lichtbild_items' => array( 'a' => $record + array( 'tags' => 'new' ), 'b' => $record + array( 'tags' => 'new' ) ),
);
$site->writes = array();
$editor->save( 1 );
review_check( 'successful request writes the record and terms', array( 'update_post_meta', 'wp_set_object_terms' ) === array_column( $site->writes, 'fn' ) );
$saved = $site->galleries[1]['lichtbild'];
review_check( 'synchronized repeated rows are both saved', count( $saved['items'] ?? array() ) === 2 );
review_check( 'synchronized tag edit is written', ( get_the_terms( 7, 'lichtbild_tag' )[0]->name ?? '' ) === 'new' );
$_POST['lichtbild_order'] = 'b,a';
$editor->save( 1 );
review_check( 'reordering keeps the edited tags', ( get_the_terms( 7, 'lichtbild_tag' )[0]->name ?? '' ) === 'new' );
$saved = $site->galleries[1]['lichtbild'];
$_POST['lichtbild_items']['a']['tags'] = 'conflicting';
$site->writes = array();
$_POST['lichtbild_items']['a']['caption'] = 'edited';
$refused = false;
try { $editor->save( 1 ); } catch ( Lichtbild_Test_Halt $e ) { $refused = str_starts_with( $e->getMessage(), 'die:' ); }
review_check( 'conflicting tags refuse the save before any write', $refused && empty( $site->writes ) && $saved === $site->galleries[1]['lichtbild'] && ( get_the_terms( 7, 'lichtbild_tag' )[0]->name ?? '' ) === 'new' );

$_POST['lichtbild_items']['a']['tags'] = 'changed';
$_POST['lichtbild_items']['b']['tags'] = 'changed';
$site->fail_meta_writes = true;
$refused = false;
try {
	$editor->save( 1 );
} catch ( Lichtbild_Test_Halt $halt ) {
	$refused = true;
}
$site->fail_meta_writes = false;
review_check( 'failed gallery write stops before shared tags', $refused && array( 'update_post_meta' ) === array_column( $site->writes, 'fn' ) );
$site->galleries[1]['lichtbild']['source'] = 'conversion';
$_POST['lichtbild_items']['a']['caption'] = 'first';
$site->fail_term_writes = true;
$site->die_message = '';
$site->writes = array();
$refused = false;
try {
	$editor->save( 1 );
} catch ( Lichtbild_Test_Halt $halt ) {
	$refused = str_contains( $site->die_message, 'image 7' );
}
$site->fail_term_writes = false;
review_check( 'failed tags-only save identifies the attachment', $refused && array( 'wp_set_object_terms' ) === array_column( $site->writes, 'fn' ) && 'new' === ( get_the_terms( 7, 'lichtbild_tag' )[0]->name ?? '' ) );
$site->writes = array();
$editor->save( 1 );
review_check( 'tags-only save keeps conversion provenance', isset( $site->galleries[1]['lichtbild']['source'] ) && array( 'wp_set_object_terms' ) === array_column( $site->writes, 'fn' ) );

// The AJAX payload must use the same occurrence keys as the grid, including pagination.
$site->galleries[1]['lichtbild']['items'][1]['caption'] = '&lt;em&gt; and <em>real</em>';
$site->galleries[1]['lichtbild']['items'][1]['title'] = 'It&#8217;s';
$site->galleries[1]['lichtbild']['items'][1]['alt'] = 'A &amp; B';
$_REQUEST = array( 'gallery' => 1, 'nonce' => 'expired' );
$_GET = $_REQUEST;
$ajax = new Lichtbild_Ajax( new Lichtbild_Repository( 'lichtbild_gallery', 'lichtbild_album', 'lichtbild_tag', true ), $renderer );
ob_start();
try { $ajax->handle_items(); } catch ( Lichtbild_Test_Halt $e ) { /* inspect the actual response below */ }
$response = json_decode( ob_get_clean(), true );
$entries = $response['data']['items'] ?? array();
review_check( 'AJAX preserves both occurrence keys', count( $entries ) === 2 && '7:0' === $entries[0]['key'] && '7:1' === $entries[1]['key'] );
$repo = new Lichtbild_Repository( 'lichtbild_gallery', 'lichtbild_album', 'lichtbild_tag', true );
$dom  = new DOMDocument();
$dom->loadHTML( $renderer->gallery( $repo->gallery( 1 ) ), LIBXML_NOERROR );
$link = $dom->getElementsByTagName( 'a' )->item( 1 );
review_check( 'grid preserves literal and formatted caption HTML', '&lt;em&gt; and <em>real</em>' === $link?->getAttribute( 'data-lichtbild-caption' ) && $entries[1]['caption'] === $link->getAttribute( 'data-lichtbild-caption' ) );

review_check( 'AJAX plain text matches decoded grid attributes', "It\u{2019}s" === $entries[1]['title'] && $entries[1]['title'] === $link->getAttribute( 'data-lichtbild-title' ) && 'A & B' === $entries[1]['alt'] && $entries[1]['alt'] === $link->getElementsByTagName( 'img' )->item( 0 )->getAttribute( 'alt' ) );

$site->attachments[8] = $site->attachments[7];
$site->attachments[8]['data']['file'] = 'removed.jpg';
$site->posts[2] = array( 'post_type' => 'lichtbild_album', 'post_status' => 'publish' );
$members = array(
	array( 'id' => 1, 'cover_id' => 8, 'caption' => 'old' ),
	array( 'id' => 1, 'cover_id' => 7, 'caption' => 'other' ),
);
$site->albums[2] = array( 'name' => '2025', 'status' => 'publish', 'lichtbild' => Lichtbild_Repository::album_record( Lichtbild_Album_Config::defaults(), $members ) );
$site->galleries[1]['name'] = '2024';
$shortcode = new Lichtbild_Shortcode( $repo, $renderer, new Lichtbild_Settings() );
review_check( 'numeric gallery slug resolves by name', str_contains( $shortcode->gallery( array( 'slug' => '2024' ) ), 'lichtbild-wrap' ) );
$album_html = $shortcode->album( array( 'slug' => '2025' ) );
review_check( 'numeric album slug resolves by name', str_contains( $album_html, 'lichtbild-album-item' ) );
review_check( 'removed cover falls back to remaining image', 2 === substr_count( $album_html, 'photo.jpg' ) && ! str_contains( $album_html, 'removed.jpg' ) );
$album_editor = new Lichtbild_Album_Editor( new Lichtbild_Settings(), $repo );
$site->capability_overrides['edit_post:1'] = false;
ob_start();
$album_editor->render_galleries_box( (object) array( 'ID' => 2 ) );
$form = ob_get_clean();
review_check( 'held row keeps identity without editable fields', str_contains( $form, 'lichtbild_album_items[i0][id]' ) && ! str_contains( $form, 'lichtbild_album_items[i0][caption]' ) && ! str_contains( $form, 'lichtbild_album_items[i0][cover_id]' ) );
$_POST = array(
	'lichtbild_album_editor_nonce' => wp_create_nonce( 'lichtbild_album_editor_2' ),
	'lichtbild_album_editor_nonce_items_complete' => 1,
	'lichtbild_album_editor_nonce_settings_complete' => 1,
	'lichtbild_album_order' => 'i1,i0,added',
	'lichtbild_album_items' => array_fill_keys( array( 'i0', 'i1', 'added' ), array( 'id' => 1, 'caption' => 'ignored' ) ),
);
$album_editor->save( 2 );
review_check( 'denied repeated rows keep their own covers and captions in new order', array_reverse( $members ) === $site->albums[2]['lichtbild']['items'] );
$_POST['lichtbild_album_order'] = 'i1';
$site->fail_meta_writes = true;
$refused = false;
try {
	$album_editor->save( 2 );
} catch ( Lichtbild_Test_Halt $halt ) {
	$refused = true;
}
review_check( 'failed album write reports refusal', $refused && array_reverse( $members ) === $site->albums[2]['lichtbild']['items'] );
$site->fail_meta_writes = false;
$album_editor->save( 2 );
review_check( 'deleting one held row preserves the other', array( $members[0] ) === $site->albums[2]['lichtbild']['items'] );

foreach ( array( '0.8' => '0.8 s', '0.4' => '0.4 s', '0.004' => '1/250 s' ) as $seconds => $expected ) {
	$site->attachments[7]['data']['image_meta']['shutter_speed'] = $seconds;
	$fields = Lichtbild_Exif::fields( 7, array( 'shutter_speed' ) );
	review_check( 'exposure ' . $seconds, $expected === ( $fields[0]['value'] ?? null ) );
}

$site = new Lichtbild_Test_Site();
Lichtbild_Test_Site::$instance = $site;
$wpdb = new class extends Lichtbild_Test_wpdb {
	public function get_var( $sql ) {
		return str_contains( $sql, 'postmeta' ) ? null : 0;
	}
};
( new Lichtbild_Settings() )->slug_scheme();
review_check( 'failed history lookup leaves both choices open', empty( $site->options ) );
$wpdb = new Lichtbild_Test_wpdb();
foreach ( array( 'lichtbild_schema_version', 'lichtbild_slug_scheme' ) as $option ) {
	$site->options = array();
	$site->fail_options_on = array( $option );
	( new Lichtbild_Settings() )->slug_scheme();
	$site->fail_options_on = array();
	$site->options['rewrite_rules'] = array( 'stale' );
	$retry = new Lichtbild_Settings();
	review_check( 'retry fresh install after failed ' . $option, $retry->has_migrated() && 'generic' === $retry->slug_scheme() && ! isset( $site->options['rewrite_rules'] ) );
}
$site->options = array( 'lichtbild_schema_version' => 1, 'lichtbild_slug_scheme' => 'envira' );
$site->posts[1] = array( 'post_type' => 'envira' );
$wpdb = new class extends Lichtbild_Test_wpdb {
	public function get_col( $sql ) {
		$this->last_error = self::SIMULATED_ERROR;
		return array();
	}
};
$result = ( new Lichtbild_Migration( new Lichtbild_Settings() ) )->migrate();
review_check( 'failed enumeration stops before rename', ! empty( $result['errors'] ) && 'envira' === $site->posts[1]['post_type'] );
fwrite( STDERR, "checks: $checks, failing: $failures\n" );
exit( $failures ? 1 : 0 );
