<?php
/**
 * Native Core cache effects and current Bridge authorization (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Support\Settings;

require_once __DIR__ . '/issue134-review-helper.php';

$before = get_option( Settings::OPTION_NAME, array() );
$actor  = get_current_user_id();
$grants = $before;
$grants[ Settings::GROUP_SITE_READ ]         = 1;
$grants[ Settings::GROUP_SITE_CONFIG ]       = 1;
$grants[ Settings::GROUP_USERS_DESTRUCTIVE ] = 0;
$group = 'wpai225-' . wp_generate_uuid4();
$other = $group . '-other';
try {
	update_option( Settings::OPTION_NAME, $grants, false );
	$read   = wp_get_ability( 'wp-ai-bridge/cache-read' );
	$scoped = wp_get_ability( 'wp-ai-bridge/cache-invalidate' );
	$full   = wp_get_ability( 'wp-ai-bridge/cache-flush-all' );
	$info   = $read->execute( array() );
	wpai134_review_require( ! is_wp_error( $info ) && $info['object_cache']['persistent'] === (bool) wp_using_ext_object_cache() && $info['object_cache']['group_flush'] === wp_cache_supports( 'flush_group' ), 'Cache discovery did not reflect the installed Core capabilities.' );
	wp_cache_set( 'one', 'value', $group );
	wp_cache_set( 'two', 'preserve', $group );
	wp_cache_set( 'one', 'other-group', $other );
	$result = $scoped->execute( array( 'scope' => 'key', 'key' => 'one', 'group' => $group ) );
	wpai134_review_require( ! is_wp_error( $result ) && true === $result['provider_success'] && false === wp_cache_get( 'one', $group ) && 'preserve' === wp_cache_get( 'two', $group ) && 'other-group' === wp_cache_get( 'one', $other ), 'Exact cache key delete did not preserve unrelated keys/groups.' );
	if ( wp_cache_supports( 'flush_group' ) ) {
		$result = $scoped->execute( array( 'scope' => 'group', 'group' => $group ) );
		wpai134_review_require( ! is_wp_error( $result ) && true === $result['provider_success'] && false === wp_cache_get( 'two', $group ) && 'other-group' === wp_cache_get( 'one', $other ), 'Native group purge affected another group or missed its target.' );
	}
	$result = $full->execute( array( 'confirm_full_scope' => true ) );
	wpai134_review_require( is_wp_error( $result ) && 'other-group' === wp_cache_get( 'one', $other ), 'Full purge without separate destructive grant was accepted.' );
	$grants[ Settings::GROUP_USERS_DESTRUCTIVE ] = 1;
	update_option( Settings::OPTION_NAME, $grants, false );
	$result = $full->execute( array( 'confirm_full_scope' => false ) );
	wpai134_review_require( is_wp_error( $result ) && 'other-group' === wp_cache_get( 'one', $other ), 'Unconfirmed full purge affected cache.' );
	$grants[ Settings::GROUP_SITE_CONFIG ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	$result = $scoped->execute( array( 'scope' => 'key', 'key' => 'one', 'group' => $other ) );
	wpai134_review_require( is_wp_error( $result ) && 'other-group' === wp_cache_get( 'one', $other ), 'Revoked cache administration grant was ignored.' );
	$grants[ Settings::GROUP_SITE_CONFIG ] = 1;
	update_option( Settings::OPTION_NAME, $grants, false );
	// This is an isolated CI site, never an operator installation.
	$result = $full->execute( array( 'confirm_full_scope' => true ) );
	wpai134_review_require( ! is_wp_error( $result ) && true === $result['provider_success'] && false === wp_cache_get( 'one', $other ), 'Confirmed full cache purge failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : wp_json_encode( $result ) ) );
	echo "PASS: native object cache discovery, exact key/group invalidation, unrelated state, full-effect authorization and revocation.\n";
} finally {
	wp_set_current_user( $actor );
	wp_cache_delete( 'one', $group );
	wp_cache_delete( 'two', $group );
	wp_cache_delete( 'one', $other );
	update_option( Settings::OPTION_NAME, $before, false );
}
