<?php
/**
 * Native Site Editor effects, fallback and authority (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Support\Settings;

require_once __DIR__ . '/issue134-review-helper.php';

$actor = get_current_user_id();
$before = get_option( Settings::OPTION_NAME, array() );
$grants = $before;
foreach ( array( Settings::GROUP_SITE_READ, Settings::GROUP_BUILDER_WRITE, Settings::GROUP_LIVE_CONTENT, Settings::GROUP_SITE_CONFIG, Settings::GROUP_USERS_DESTRUCTIVE ) as $grant ) {
	$grants[$grant] = 1;
}
$original = get_stylesheet();
$theme = 'wpai225-design-' . wp_generate_uuid4();
$root = get_theme_root() . '/' . $theme;
$ids = array();
$initial = '<!-- wp:paragraph --><p>Native header before</p><!-- /wp:paragraph -->';
$changed = '<!-- wp:paragraph --><p>Native header after</p><!-- /wp:paragraph -->';
function wpai225_design_check( $result, $message ) {
	wpai134_review_require( ! is_wp_error( $result ), $message . ( is_wp_error( $result ) ? ': ' . $result->get_error_code() . ' ' . $result->get_error_message() : '' ) );
	return $result;
}
try {
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( mkdir( $root ) && mkdir( $root . '/templates' ) && mkdir( $root . '/parts' ), 'Could not create fixture theme.' );
	file_put_contents( $root . '/style.css', "/*\nTheme Name: Issue225 Native Design\nVersion: 1.0\n*/\n" );
	file_put_contents( $root . '/templates/index.html', '<!-- wp:template-part {"slug":"header"} /-->' );
	file_put_contents( $root . '/parts/header.html', $initial );
	file_put_contents( $root . '/theme.json', wp_json_encode( array( 'version' => 3, 'styles' => array( 'color' => array( 'text' => '#111111' ) ), 'templateParts' => array( array( 'name' => 'header', 'title' => 'Header', 'area' => 'header' ) ) ) ) );
	wp_clean_themes_cache( false );
	switch_theme( $theme );
	WP_Theme_JSON_Resolver::clean_cached_data();
	wpai134_review_require( get_stylesheet() === $theme && wp_is_block_theme(), 'Fixture block theme was not active.' );
	$read = wp_get_ability( 'wp-ai-bridge/design-templates-read' );
	$write = wp_get_ability( 'wp-ai-bridge/design-templates-upsert' );
	$delete = wp_get_ability( 'wp-ai-bridge/design-templates-delete' );
	$styles = wp_get_ability( 'wp-ai-bridge/global-styles-read' );
	$style_write = wp_get_ability( 'wp-ai-bridge/global-styles-update' );
	$target = array( 'kind' => 'template_part', 'id' => $theme . '//header' );
	$get = $target + array( 'action' => 'get' );
	$old = wpai225_design_check( $read->execute( $get ), 'Native header read' );
	wpai134_review_require( 'theme' === $old['source'] && $initial === $old['content'], 'Fallback header read differs.' );
	$mut = $target + array( 'action' => 'update', 'expected_state_hash' => $old['state_hash'], 'content' => $changed );
	$grants[Settings::GROUP_LIVE_CONTENT] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( is_wp_error( $write->execute( $mut ) ), 'Write without live grant accepted.' );
	$grants[Settings::GROUP_LIVE_CONTENT] = 1;
	update_option( Settings::OPTION_NAME, $grants, false );
	$saved = wpai225_design_check( $write->execute( $mut ), 'Customize native header' );
	$ids[] = $saved['wp_id'];
	wpai134_review_require( 'native_readback' === $saved['outcome'] && $changed === get_post_field( 'post_content', $saved['wp_id'], 'raw' ), 'Header customization was not persisted.' );
	$markup = '<!-- wp:template-part {"slug":"header","theme":"' . $theme . '"} /-->';
	wpai134_review_require( false !== strpos( do_blocks( $markup ), 'Native header after' ), 'Linked header did not render the native customization.' );
	$fallback = wpai225_design_check( $read->execute( $get + array( 'view' => 'fallback' ) ), 'Original header read' );
	wpai134_review_require( $initial === $fallback['content'], 'Theme source changed.' );
	wpai134_review_require( is_wp_error( $write->execute( $mut ) ), 'Stale header edit accepted.' );
	$next = wpai225_design_check( $write->execute( array_replace( $mut, array( 'expected_state_hash' => $saved['state_hash'], 'content' => $changed . $initial ) ) ), 'Second header edit' );
	wpai134_review_require( count( wp_get_post_revisions( $saved['wp_id'] ) ) > 0, 'Native template revisions were not retained.' );
	// Every requested metadata field needs a native readback, not just content.
	foreach ( array( 'title' => 'Updated title', 'description' => 'Updated description', 'area' => 'footer' ) as $field => $value ) {
		$next = wpai225_design_check( $write->execute( $target + array( 'action' => 'update', 'expected_state_hash' => $next['state_hash'], $field => $value ) ), 'Metadata-only update ' . $field );
		wpai134_review_require( 'native_readback' === $next['outcome'] && true === $next['fields_match_requested'][$field] && $changed . $initial === get_post_field( 'post_content', $saved['wp_id'], 'raw' ), 'Metadata-only confirmation or preservation failed: ' . $field );
	}
	$alter = static function ( $prepared ) { $prepared->post_title = 'Native filter title'; return $prepared; };
	add_filter( 'rest_pre_insert_wp_template_part', $alter );
	try {
		$next = wpai225_design_check( $write->execute( $target + array( 'action' => 'update', 'expected_state_hash' => $next['state_hash'], 'title' => 'Requested title' ) ), 'Native filtered title' );
		wpai134_review_require( 'native_readback_differs' === $next['outcome'] && false === $next['fields_match_requested']['title'] && 'Native filter title' === get_post_field( 'post_title', $saved['wp_id'], 'raw' ), 'Native filtered metadata effect was falsely confirmed.' );
	} finally { remove_filter( 'rest_pre_insert_wp_template_part', $alter ); }
	$reset = wpai225_design_check( $delete->execute( $target + array( 'action' => 'reset', 'expected_state_hash' => $next['state_hash'] ) ), 'Reset header' );
	wpai134_review_require( 'native_readback' === $reset['outcome'] && ! get_post( $saved['wp_id'] ) && false !== strpos( do_blocks( $markup ), 'Native header before' ), 'Header reset did not reveal native fallback.' );

	$new_target = array( 'kind' => 'template', 'id' => $theme . '//wpai225-custom' );
	$new = wpai225_design_check( $write->execute( $new_target + array( 'action' => 'create', 'title' => 'Custom template', 'content' => $initial ) ), 'Create native template' );
	$ids[] = $new['wp_id'];
	wpai134_review_require( 'native_readback' === $new['outcome'] && $initial === get_post_field( 'post_content', $new['wp_id'], 'raw' ), 'Native custom template missing.' );
	wpai134_review_require( is_wp_error( $write->execute( $new_target + array( 'action' => 'create', 'content' => $changed ) ) ), 'Duplicate native template create accepted.' );
	$gone = wpai225_design_check( $delete->execute( $new_target + array( 'action' => 'delete', 'expected_state_hash' => $new['state_hash'] ) ), 'Delete native template' );
	wpai134_review_require( 'native_readback' === $gone['outcome'] && ! get_post( $new['wp_id'] ) && ! get_block_template( $new_target['id'], 'wp_template' ), 'Custom-only template was not removed.' );

	$style_before = wpai225_design_check( $styles->execute( array( 'view' => 'stored' ) ), 'Read absent user styles' );
	wpai134_review_require( ! $style_before['exists'], 'Read unexpectedly created user styles.' );
	$styles_request = array( 'stylesheet' => $theme, 'action' => 'update', 'expected_state_hash' => $style_before['state_hash'], 'styles' => array( 'color' => array( 'text' => '#123456' ), 'css' => '.wpai225 { color: red; }' ) );
	// Core may create the user record before rejecting the subsequent REST write.
	$reject = static function ( $response, $handler, $request ) {
		if ( 'POST' === $request->get_method() && preg_match( '#^/wp/v2/global-styles/[0-9]+$#', $request->get_route() ) ) {
			return new WP_Error( 'fixture_rejection', 'Injected native rejection', array( 'status' => 400 ) );
		}
		return $response;
	};
	add_filter( 'rest_request_before_callbacks', $reject, 10, 3 );
	try { $partial = $style_write->execute( $styles_request ); } finally { remove_filter( 'rest_request_before_callbacks', $reject, 10 ); }
	$observed = wpai225_design_check( $styles->execute( array( 'view' => 'stored' ) ), 'Inspect partial native creation' );
	wpai134_review_require( is_wp_error( $partial ) && 'site_design_partial_effect' === $partial->get_error_code() && $observed['exists'], 'First-record failure was reported without its creation effect.' );
	$recovery = $partial->get_error_data();
	$ids[] = $observed['wp_id'];
	wpai134_review_require( 'partial_or_unknown' === $recovery['outcome'] && $observed['wp_id'] === $recovery['wp_id'] && $observed['state_hash'] === $recovery['state_hash'] && 'fixture_rejection' === $recovery['native_error_code'], 'Partial result omitted exact recovery identity.' );
	wpai134_review_require( is_wp_error( $style_write->execute( $styles_request ) ), 'Original absent-state hash was accepted after partial creation.' );
	$styles_request['expected_state_hash'] = $observed['state_hash'];
	$style_saved = wpai225_design_check( $style_write->execute( $styles_request ), 'Write native global styles' );
	wpai134_review_require( $style_saved['wp_id'] === $observed['wp_id'], 'Recovery created a duplicate Global Styles record.' );
	$ids[] = $style_saved['wp_id'];
	WP_Theme_JSON_Resolver::clean_cached_data();
	wpai134_review_require( $style_saved['sections_match_requested'] && '#123456' === wp_get_global_styles( array( 'color', 'text' ) ), 'Effective global style did not change.' );
	wpai134_review_require( is_wp_error( $style_write->execute( $styles_request ) ), 'Stale style write accepted.' );
	$settings_saved = wpai225_design_check( $style_write->execute( array( 'stylesheet' => $theme, 'action' => 'update', 'expected_state_hash' => $style_saved['state_hash'], 'settings' => array( 'color' => array( 'custom' => false ) ) ) ), 'Update separate native settings' );
	wpai134_review_require( $settings_saved['sections_match_requested'], 'Unspecified styles were lost.' );
	$style_reset = wpai225_design_check( $style_write->execute( array( 'stylesheet' => $theme, 'action' => 'reset', 'expected_state_hash' => $settings_saved['state_hash'] ) ), 'Reset global styles' );
	WP_Theme_JSON_Resolver::clean_cached_data();
	wpai134_review_require( $style_reset['sections_match_requested'] && '#111111' === wp_get_global_styles( array( 'color', 'text' ) ), 'Reset did not restore theme defaults.' );
	wpai134_review_require( count( wp_get_post_revisions( $style_saved['wp_id'] ) ) > 0, 'Native global style revisions missing.' );
	echo "PASS: native shared header customization/render/reset, metadata readback and native filtering, custom template create/delete, live grant and stale identity, Global Styles partial creation recovery, section preservation/effective reset/revisions.\n";
} finally {
	wp_set_current_user( $actor );
	foreach ( $ids as $id ) { if ( $id && get_post( $id ) ) { wp_delete_post( $id, true ); } }
	$record = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
	if ( get_stylesheet() === $theme && ! empty( $record['ID'] ) ) { wp_delete_post( $record['ID'], true ); }
	switch_theme( $original );
	WP_Theme_JSON_Resolver::clean_cached_data();
	foreach ( array( '/parts/header.html', '/templates/index.html', '/theme.json', '/style.css' ) as $file ) { if ( is_file( $root . $file ) ) { unlink( $root . $file ); } }
	foreach ( array( '/parts', '/templates', '' ) as $dir ) { if ( is_dir( $root . $dir ) ) { rmdir( $root . $dir ); } }
	wp_clean_themes_cache( false );
	update_option( Settings::OPTION_NAME, $before, false );
}
