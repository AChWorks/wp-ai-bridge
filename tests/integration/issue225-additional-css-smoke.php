<?php
/**
 * Exact native CSS identity, validation, revisions and reset (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Support\Settings;

require_once __DIR__ . '/issue134-review-helper.php';

$before = get_option( Settings::OPTION_NAME, array() );
$grants = $before;
$grants[ Settings::GROUP_SITE_READ ]   = 1;
$grants[ Settings::GROUP_SITE_CONFIG ] = 1;
$theme   = 'wpai225-' . wp_generate_uuid4();
$child   = $theme . '-child';
$root    = get_theme_root();
$css     = '.wpai225 { color: #abc; }';
$source  = '$color: #abc;';
$ids     = array();
try {
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( mkdir( $root . '/' . $theme ) && mkdir( $root . '/' . $child ), 'Disposable theme directories unavailable.' );
	file_put_contents( $root . '/' . $theme . '/style.css', "/*\nTheme Name: Issue225 Classic\nVersion: 1.0\n*/\n" );
	file_put_contents( $root . '/' . $theme . '/index.php', '<?php // fixture' );
	file_put_contents( $root . '/' . $child . '/style.css', "/*\nTheme Name: Issue225 Child\nTemplate: $theme\nVersion: 1.0\n*/\n" );
	wp_clean_themes_cache( false );

	$read   = wp_get_ability( 'wp-ai-bridge/additional-css-read' );
	$update = wp_get_ability( 'wp-ai-bridge/additional-css-update' );
	$active = $read->execute( array() );
	wpai134_review_require( ! is_wp_error( $active ) && get_stylesheet() === $active['stylesheet'] && wp_is_block_theme() === $active['block_theme'], 'Active theme discovery did not match Core.' );

	$parent_before = $read->execute( array( 'stylesheet' => $theme ) );
	$child_before  = $read->execute( array( 'stylesheet' => $child ) );
	wpai134_review_require( ! is_wp_error( $parent_before ) && ! is_wp_error( $child_before ) && $theme === $child_before['parent_stylesheet'] && ! $parent_before['block_theme'], 'Native classic/child identity not found.' );
	$parent_result = $update->execute( array( 'stylesheet' => $theme, 'action' => 'replace', 'css' => $css, 'expected_state_hash' => $parent_before['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $parent_result ) && $parent_result['stored_matches_requested'] && wp_get_custom_css( $theme ) === $css, 'Native parent CSS persistence failed.' );
	$ids[] = $parent_result['post_id'];
	$child_result = $update->execute( array( 'stylesheet' => $child, 'action' => 'replace', 'css' => '.child { color: red; }', 'preprocessed' => $source, 'expected_state_hash' => $child_before['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $child_result ) && $child_result['preprocessed_matches_requested'] && $child_result['post_id'] !== $parent_result['post_id'], 'Native child CSS/preprocessed source failed.' );
	$ids[] = $child_result['post_id'];
	$read_source = $read->execute( array( 'stylesheet' => $child, 'field' => 'preprocessed' ) );
	wpai134_review_require( ! is_wp_error( $read_source ) && $source === $read_source['content'], 'Preprocessed source readback failed.' );

	$stale = $update->execute( array( 'stylesheet' => $child, 'action' => 'reset', 'expected_state_hash' => $child_before['state_hash'] ) );
	wpai134_review_require( is_wp_error( $stale ) && 'additional_css_stale' === $stale->get_error_code(), 'Stale CSS reset was accepted.' );
	$invalid = $update->execute( array( 'stylesheet' => $child, 'action' => 'replace', 'css' => '</style><script>1</script>', 'expected_state_hash' => $child_result['state_hash'] ) );
	wpai134_review_require( is_wp_error( $invalid ) && 'illegal_markup' === $invalid->get_error_code(), 'Core-equivalent markup validation failed.' );
	$omitted = $update->execute( array( 'stylesheet' => $child, 'action' => 'replace', 'css' => $css, 'expected_state_hash' => $child_result['state_hash'] ) );
	wpai134_review_require( is_wp_error( $omitted ) && 'additional_css_preprocessed_required' === $omitted->get_error_code(), 'Existing preprocessed source could be erased implicitly.' );
	$reset = $update->execute( array( 'stylesheet' => $child, 'action' => 'reset', 'expected_state_hash' => $child_result['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $reset ) && $reset['post_id'] === $child_result['post_id'] && '' === wp_get_custom_css( $child ) && $css === wp_get_custom_css( $theme ), 'Reset did not preserve native identity or affected parent CSS.' );
	wpai134_review_require( count( wp_get_post_revisions( $child_result['post_id'] ) ) > 0, 'Native CSS revision hooks did not retain a revision.' );

	$grants[ Settings::GROUP_SITE_CONFIG ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( is_wp_error( $update->execute( array( 'stylesheet' => $theme, 'action' => 'reset', 'expected_state_hash' => $parent_result['state_hash'] ) ) ) && $css === wp_get_custom_css( $theme ), 'Revoked CSS write grant was ignored.' );
	echo "PASS: active theme detection, classic/child exact native CSS, preprocessed source, markup validation, stale state, revisions, reset isolation, current permission.\n";
} finally {
	foreach ( $ids as $id ) { wp_delete_post( $id, true ); }
	foreach ( array( $root . '/' . $child . '/style.css', $root . '/' . $theme . '/style.css', $root . '/' . $theme . '/index.php' ) as $file ) {
		if ( is_file( $file ) ) { unlink( $file ); }
	}
	foreach ( array( $child, $theme ) as $slug ) {
		if ( is_dir( $root . '/' . $slug ) ) { rmdir( $root . '/' . $slug ); }
	}
	wp_clean_themes_cache( false );
	update_option( Settings::OPTION_NAME, $before, false );
}
