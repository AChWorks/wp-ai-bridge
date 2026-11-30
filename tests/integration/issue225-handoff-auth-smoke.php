<?php
/**
 * Browser redemption authority follows the exact originating OAuth artifact.
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Auth\OAuth_Server;
use WP_AI_Bridge\Support\Browser_Handoff;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Settings;

require_once __DIR__ . '/issue134-review-helper.php';

$actor = get_current_user_id();
$before = get_option( Settings::OPTION_NAME, array() );
$old_handoffs = get_option( Browser_Handoff::OPTION, false );
$grants = $before;
$grants[ Settings::GROUP_BUILDER_WRITE ] = 1;
$grants[ Settings::GROUP_SITE_READ ] = 1;
$other = 0;
$token = '';
try {
	update_option( Settings::OPTION_NAME, $grants, false );
	list( $token, $session, $store ) = wpai134_review_connect( $actor );
	$call = wpai134_review_call( $token, $session, 'wp-ai-bridge/file-handoff-create', array( 'direction' => 'upload', 'purpose' => 'media' ) );
	$result = $call['result']['structuredContent'] ?? array();
	wpai134_review_require( true === ( $result['success'] ?? false ), 'Native MCP handoff creation failed.' );
	$id = $result['data']['handoff_id'];
	$url = $result['data']['url'];
	wpai134_review_require( 64 === strlen( $id ) && false === strpos( $url, $token ), 'Link identity or credential containment failed.' );
	$service = new Browser_Handoff( new Permissions( new Settings() ) );
	wp_set_current_user( $actor );
	wpai134_review_require( is_array( $service->browser_ready( $id ) ), 'Owner cannot inspect ready grant.' );
	$other = wp_create_user( 'wpai225-other-' . wp_generate_uuid4(), wp_generate_password( 32 ) );
	wpai134_review_require( ! is_wp_error( $other ), 'Disposable second principal failed.' );
	( new WP_User( $other ) )->set_role( 'administrator' );
	wp_set_current_user( $other );
	wpai134_review_require( false === $service->browser_ready( $id ) && is_wp_error( $service->claim( $id ) ), 'Different native administrator could redeem the handoff.' );
	wp_set_current_user( $actor );
	$grants[ Settings::GROUP_BUILDER_WRITE ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( false === $service->browser_ready( $id ) && is_wp_error( $service->claim( $id ) ), 'Revoked current Bridge group could redeem link.' );
	$grants[ Settings::GROUP_BUILDER_WRITE ] = 1;
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( is_array( $service->browser_ready( $id ) ), 'Restored group did not restore unclaimed current grant.' );
	wpai134_review_require( $store->revoke( $token ), 'Disposable OAuth token could not be revoked.' );
	wpai134_review_require( false === $service->browser_ready( $id ) && is_wp_error( $service->claim( $id ) ), 'Revoked source access artifact could redeem link.' );
	echo "PASS: authenticated native handoff issue, same-principal requirement, current Bridge grant and exact access-artifact revocation.\n";
} finally {
	wp_set_current_user( $actor );
	if ( '' !== $token ) { $store->revoke( $token ); }
	if ( is_int( $other ) && $other > 0 ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $other ); }
	if ( false === $old_handoffs ) { delete_option( Browser_Handoff::OPTION ); } else { update_option( Browser_Handoff::OPTION, $old_handoffs, false ); }
	update_option( Settings::OPTION_NAME, $before, false );
}
