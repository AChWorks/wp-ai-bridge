<?php
/**
 * Independent ordinary draft duplication with native create claims (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Support\Settings;

require_once __DIR__ . '/issue134-review-helper.php';

$before = get_option( Settings::OPTION_NAME, array() );
$actor = get_current_user_id();
$grants = $before;
$grants[Settings::GROUP_SITE_READ] = 1;
$grants[Settings::GROUP_BUILDER_WRITE] = 1;
$grants[Settings::GROUP_LIVE_CONTENT] = 0;
$ids = array();
$term = 0;
$attachment = 0;
$original_theme = get_stylesheet();
$fixture_theme = 'wpai225-copy-' . wp_generate_uuid4();
$theme_root = get_theme_root() . '/' . $fixture_theme;
$tmp = '';
$category = 0;
try {
	update_option( Settings::OPTION_NAME, $grants, false );
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	wpai134_review_require( mkdir( $theme_root ), 'Disposable duplication theme failed.' );
	file_put_contents( $theme_root . '/style.css', "/*\nTheme Name: Issue225 Duplication\nVersion: 1.0\n*/\n" );
	file_put_contents( $theme_root . '/index.php', '<?php // fixture' );
	file_put_contents( $theme_root . '/special.php', '<?php /* Template Name: Alternative */' );
	wp_clean_themes_cache( false );
	switch_theme( $fixture_theme );
	$tmp = wp_tempnam( 'wpai225-image.png' );
	file_put_contents( $tmp, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1kAAAAASUVORK5CYII=', true ) );
	$attachment = media_handle_sideload( array( 'name' => 'wpai225-' . wp_generate_uuid4() . '.png', 'tmp_name' => $tmp ), 0 );
	wpai134_review_require( ! is_wp_error( $attachment ) && wp_attachment_is_image( $attachment ) && wp_get_attachment_image( $attachment, 'full' ), 'Native featured-image fixture failed.' );
	register_post_type( 'wpai225_article', array( 'public' => true, 'show_in_rest' => true, 'supports' => array( 'title', 'editor', 'excerpt', 'thumbnail' ), 'taxonomies' => array( 'category' ) ) );
	register_taxonomy( 'wpai225_private', array( 'post', 'wpai225_article' ), array( 'public' => false, 'show_in_rest' => false ) );
	$category_result = wp_insert_term( 'WPAI225 ' . wp_generate_uuid4(), 'category' );
	wpai134_review_require( ! is_wp_error( $category_result ), 'Fixture term failed.' );
	$category = (int) $category_result['term_id'];
	$private = wp_insert_term( 'Internal ' . wp_generate_uuid4(), 'wpai225_private' );
	wpai134_review_require( ! is_wp_error( $private ), 'Private fixture term failed.' );
	$term = (int) $private['term_id'];
	$body = '<!-- wp:paragraph --><p>فارسی C:\\fixture and "quoted"</p><!-- /wp:paragraph -->';
	$read = wp_get_ability( 'wp-ai-bridge/content-read' );
	$copy = wp_get_ability( 'wp-ai-bridge/content-duplicate' );
	foreach ( array( 'post', 'page', 'wpai225_article' ) as $type ) {
		$source = wp_insert_post( wp_slash( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'Duplicate source ' . wp_generate_uuid4(), 'post_content' => $body, 'post_excerpt' => 'Exact \\ excerpt', 'post_password' => 'fixture-only-not-copied' ) ), true );
		wpai134_review_require( ! is_wp_error( $source ) && $source > 0, 'Fixture source creation failed.' );
		$ids[] = $source;
		update_post_meta( $source, '_provider_customer_id', 'synthetic-provider-id' );
		update_post_meta( $source, 'wpai225_arbitrary_meta', 'not copied' );
		if ( 'page' !== $type ) {
			wp_set_object_terms( $source, array( $category ), 'category' );
			wp_set_object_terms( $source, array( $term ), 'wpai225_private' );
		}
		wpai134_review_require( set_post_thumbnail( $source, $attachment ) && (int) get_post_thumbnail_id( $source ) === (int) $attachment, 'Native featured image association failed.' );
		if ( 'page' === $type ) {
			wpai134_review_require( array_key_exists( 'special.php', wp_get_theme()->get_page_templates( get_post( $source ), 'page' ) ), 'Alternative native template not discovered.' );
			update_post_meta( $source, '_wp_page_template', 'special.php' );
		}
		$item = $read->execute( array( 'action' => 'get', 'id' => $source ) );
		wpai134_review_require( ! is_wp_error( $item ), 'Source read failed.' );
		$identity = $item['items'][0];
		$request = array( 'id' => $source, 'expected_modified_gmt' => $identity['modified_gmt'], 'expected_state_hash' => $identity['state_hash'], 'operation_id' => 'wpai225-copy-' . wp_generate_uuid4() );
		$result = $copy->execute( $request );
		wpai134_review_require( ! is_wp_error( $result ) && ! empty( $result['id'] ), 'Native duplication failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() . ' ' . $result->get_error_message() : '' ) );
		$destination = (int) $result['id'];
		$ids[] = $destination;
		$draft = get_post( $destination );
		wpai134_review_require( $destination !== $source && 'native_readback' === $result['outcome'] && 'draft' === $draft->post_status && 'publish' === get_post_status( $source ) && $body === $draft->post_content, 'Draft copy effect, content or source identity incorrect: ' . wp_json_encode( $result ) );
		wpai134_review_require( '' === $draft->post_password && '' === get_post_meta( $destination, '_provider_customer_id', true ) && '' === get_post_meta( $destination, 'wpai225_arbitrary_meta', true ) && $draft->guid !== get_post( $source )->guid, 'Password, provider metadata or source identity copied.' );
		if ( 'page' !== $type ) {
			wpai134_review_require( array( $category ) === array_map( 'intval', wp_get_object_terms( $destination, 'category', array( 'fields' => 'ids' ) ) ) && ! wp_get_object_terms( $destination, 'wpai225_private', array( 'fields' => 'ids' ) ), 'Public taxonomy not copied or private taxonomy copied.' );
		}
		wpai134_review_require( (int) $attachment === (int) get_post_thumbnail_id( $destination ) && (int) $attachment === (int) get_post_thumbnail_id( $source ), 'Featured-image reference was not independently preserved.' );
		if ( 'page' === $type ) { wpai134_review_require( 'special.php' === get_page_template_slug( $source ) && 'special.php' === get_page_template_slug( $destination ), 'Native page-template selection was not preserved.' ); }
		$recovered = $copy->execute( $request );
		wpai134_review_require( ! is_wp_error( $recovered ) && $destination === $recovered['id'] && 'historical_current_readback' === $recovered['outcome'], 'Repeated create key did not recover exact existing draft.' );
		wpai134_review_require( is_wp_error( $copy->execute( $request + array( 'title' => 'Different request' ) ) ), 'Changed input adopted existing operation key.' );
		$changed = $request;
		$changed['operation_id'] = 'wpai225-stale-' . wp_generate_uuid4();
		$changed['expected_state_hash'] = str_repeat( '0', 64 );
		wpai134_review_require( is_wp_error( $copy->execute( $changed ) ), 'Stale source duplication accepted.' );
		$grants[Settings::GROUP_BUILDER_WRITE] = 0;
		update_option( Settings::OPTION_NAME, $grants, false );
		wpai134_review_require( is_wp_error( $copy->execute( $request ) ), 'Revoked builder grant accepted.' );
		$grants[Settings::GROUP_BUILDER_WRITE] = 1;
		update_option( Settings::OPTION_NAME, $grants, false );
	}
	echo "PASS: independent native post/page/CPT drafts, exact content, public taxonomies, no private metadata/password/source identity copy, featured-image and native page-template preservation, stable create recovery and revocation.\n";
} finally {
	wp_set_current_user( $actor );
	foreach ( $ids as $id ) { if ( get_post( $id ) ) { wp_delete_post( $id, true ); } }
	if ( is_int( $attachment ) && $attachment > 0 ) { wp_delete_attachment( $attachment, true ); }
	if ( is_string( $tmp ) && is_file( $tmp ) ) { unlink( $tmp ); }
	if ( get_stylesheet() === $fixture_theme ) { switch_theme( $original_theme ); }
	foreach ( array( 'style.css', 'index.php', 'special.php' ) as $file ) { if ( is_file( $theme_root . '/' . $file ) ) { unlink( $theme_root . '/' . $file ); } }
	if ( is_dir( $theme_root ) ) { rmdir( $theme_root ); }
	wp_clean_themes_cache( false );
	if ( $category ) { wp_delete_term( $category, 'category' ); }
	if ( $term ) { wp_delete_term( $term, 'wpai225_private' ); }
	unregister_taxonomy( 'wpai225_private' );
	unregister_post_type( 'wpai225_article' );
	update_option( Settings::OPTION_NAME, $before, false );
}
