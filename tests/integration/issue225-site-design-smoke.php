<?php
/**
 * Native Site Editor origin inspection and current permission (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Support\Settings;

require_once __DIR__ . '/issue134-review-helper.php';

$actor  = get_current_user_id();
$before = get_option( Settings::OPTION_NAME, array() );
$grants = $before;
$grants[ Settings::GROUP_SITE_READ ] = 1;

function wpai225_design_complete( $ability, $input ) {
	$result = $ability->execute( $input );
	wpai134_review_require( ! is_wp_error( $result ), 'Design read failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
	$bytes = $result['content'];
	$sha = $result['content_sha256'];
	while ( ! $result['complete'] ) {
		$input['offset'] = $result['next_offset'];
		$input['expected_sha256'] = $sha;
		$result = $ability->execute( $input );
		wpai134_review_require( ! is_wp_error( $result ) && $result['next_offset'] > $input['offset'], 'Design continuation did not advance.' );
		$bytes .= $result['content'];
	}
	wpai134_review_require( hash( 'sha256', $bytes ) === $sha, 'Reconstructed design bytes did not match their identity.' );
	return $bytes;
}

try {
	update_option( Settings::OPTION_NAME, $grants, false );
	$templates = wp_get_ability( 'wp-ai-bridge/design-templates-read' );
	$styles    = wp_get_ability( 'wp-ai-bridge/global-styles-read' );
	foreach ( array( 'template' => 'wp_template', 'template_part' => 'wp_template_part' ) as $kind => $type ) {
		$native = get_block_templates( array(), $type );
		$first  = $templates->execute( array( 'kind' => $kind, 'action' => 'list', 'limit' => 1 ) );
		wpai134_review_require( ! is_wp_error( $first ) && count( $native ) === $first['total'], 'Native template inventory count differs.' );
		$seen = array();
		while ( true ) {
			foreach ( $first['items'] as $item ) {
				$seen[] = $item['id'];
			}
			if ( $first['complete'] ) {
				break;
			}
			$first = $templates->execute( array( 'kind' => $kind, 'action' => 'list', 'limit' => 1, 'after_id' => $first['next_after'] ) );
			wpai134_review_require( ! is_wp_error( $first ), 'Native template inventory continuation failed.' );
		}
		wpai134_review_require( count( array_unique( $seen ) ) === count( $native ), 'Native template inventory lost or duplicated identities.' );
		foreach ( $native as $template ) {
			$input = array( 'kind' => $kind, 'action' => 'get', 'id' => $template->id );
			wpai134_review_require( wpai225_design_complete( $templates, $input ) === get_block_template( $template->id, $type )->content, 'Native template markup mismatch.' );
			$input['expected_sha256'] = str_repeat( '0', 64 );
			wpai134_review_require( is_wp_error( $templates->execute( $input ) ), 'Stale template read was accepted.' );
			break;
		}
	}
	$before_style = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
	$stored = wpai225_design_complete( $styles, array( 'view' => 'stored' ) );
	wpai134_review_require( $stored === (string) ( $before_style['post_content'] ?? '' ), 'Stored Global Styles bytes mismatch.' );
	foreach ( array( 'theme' => 'theme', 'effective' => 'custom' ) as $view => $origin ) {
		$actual = wpai225_design_complete( $styles, array( 'view' => $view ) );
		wpai134_review_require( json_decode( $actual, true ) === json_decode( wp_json_encode( WP_Theme_JSON_Resolver::get_merged_data( $origin )->get_raw_data() ), true ), 'Native Global Styles origin differs.' );
	}
	$inventory = $styles->execute( array( 'view' => 'variations', 'limit' => 1 ) );
	wpai134_review_require( ! is_wp_error( $inventory ) && count( WP_Theme_JSON_Resolver::get_style_variations() ) === $inventory['total'], 'Native variation inventory differs.' );
	if ( $inventory['items'] ) {
		$selected = $inventory['items'][0];
		$bytes = wpai225_design_complete( $styles, array( 'view' => 'variation', 'variation_id' => $selected['id'] ) );
		wpai134_review_require( strlen( $bytes ) === $selected['total_bytes'] && explode( ':', $selected['id'] )[0] === hash( 'sha256', $bytes ), 'Native variation readback differs.' );
	}
	wpai134_review_require( $before_style === WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false ), 'Read created or changed a Global Styles record.' );
	$grants[ Settings::GROUP_SITE_READ ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( is_wp_error( $styles->execute( array( 'view' => 'effective' ) ) ) && is_wp_error( $templates->execute( array( 'kind' => 'template', 'action' => 'list' ) ) ), 'Revoked design read grant accepted.' );
	echo "PASS: native template and part inventory, markup, theme/effective/stored Global Styles, variations, exact continuation and revocation.\n";
} finally {
	wp_set_current_user( $actor );
	update_option( Settings::OPTION_NAME, $before, false );
}
