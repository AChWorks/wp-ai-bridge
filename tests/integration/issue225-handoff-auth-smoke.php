<?php
/**
 * Browser redemption authority follows the exact originating OAuth artifact.
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Auth\OAuth_Server;
use WP_AI_Bridge\Support\Browser_Handoff;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Private_Transfer_Session;
use WP_AI_Bridge\Support\Transfer_Settings;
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
$leases = array();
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
	$call_ability = static function ( $name, $params, $success = true ) use ( $token, $session, $actor ) {
		wp_set_current_user( 0 );
		$result = wpai134_review_call( $token, $session, 'wp-ai-bridge/' . $name, $params )['result'] ?? array();
		wp_set_current_user( $actor );
		$ok = true === ( $result['structuredContent']['success'] ?? false );
		wpai134_review_require( $success === $ok, 'Unexpected handoff recovery result: ' . $name );
		return $result['structuredContent']['data'] ?? array();
	};
	$permissions = new Permissions( new Settings() );
	$policy = ( new Transfer_Settings() )->bytes();
	$allocate = static function ( $handoff, $size, $digest ) use ( $permissions, $service, $policy ) {
		return Private_Transfer_Session::for_browser_handoff( $permissions, $service, $handoff )->begin( 'media', $size, $digest, $policy['file'], min( $policy['chunk'], $policy['file'] ), $policy['sessions'], $policy['ttl'], $policy['active'] );
	};
	$cancel = static function ( $handoff ) use ( $call_ability ) { return $call_ability( 'file-handoff-cancel', array( 'handoff_id' => $handoff ) ); };
	$status = static function ( $handoff ) use ( $call_ability ) { return $call_ability( 'file-handoff-status', array( 'handoff_id' => $handoff ) ); };
	$issue = static function () use ( $call_ability ) { return $call_ability( 'file-handoff-create', array( 'direction' => 'upload', 'purpose' => 'media' ) )['handoff_id']; };
	// A refused durable claim must not enter allocation, even if the caller retries.
	$blocked = $issue();
	$refuse = static function ( $new, $old ) { return $old; };
	add_filter( 'pre_update_option_' . Browser_Handoff::OPTION, $refuse, 10, 2 );
	try {
		wpai134_review_require( is_wp_error( $service->claim( $blocked ) ), 'Unpersisted claim was reported successful.' );
	} finally { remove_filter( 'pre_update_option_' . Browser_Handoff::OPTION, $refuse, 10 ); }
	wpai134_review_require( '' === $status( $blocked )['transfer_id'] && is_wp_error( $allocate( $blocked, 0, hash( 'sha256', '' ) ) ), 'Failed claim entered allocation.' );
	$cancel( $blocked );

	// Stop after successful allocation, before bytes or a handoff receipt.
	$interrupted = $issue();
	$claim = $service->claim( $interrupted, 'interrupted.bin' );
	wpai134_review_require( ! is_wp_error( $claim ) && strlen( $claim['transfer_id'] ) === 64, 'Claim did not persist the lease identity first.' );
	$lease = $allocate( $interrupted, 3, hash( 'sha256', 'abc' ) );
	wpai134_review_require( ! is_wp_error( $lease ) && $claim['transfer_id'] === $lease['id'] && $claim['retain_until'] >= $lease['expires'], 'Allocated lease identity or lifetime differs from durable claim.' );
	$leases[] = $lease['id'];
	$pending = $status( $interrupted );
	wpai134_review_require( 'claimed_outcome_pending_or_unknown' === $pending['state'] && $lease['id'] === $pending['transfer_id'] && $pending === $status( $interrupted ), 'Interrupted allocation cannot be recovered exactly.' );
	$revoked = $cancel( $interrupted );
	wpai134_review_require( $revoked['link_revoked'] && 'claimed_outcome_pending_or_unknown' === $revoked['state'] && false === $service->authorized_claim( $interrupted ) && is_wp_error( $service->claim( $interrupted ) ), 'Claim cancellation erased uncertainty or reopened redemption.' );
	$receipt = $call_ability( 'private-transfer', array( 'action' => 'status', 'transfer_id' => $lease['id'] ) );
	wpai134_review_require( 'open' === $receipt['state'] && $lease['id'] === $receipt['transfer_id'], 'Interrupted lease is not inspectable.' );
	$call_ability( 'private-transfer', array( 'action' => 'cancel', 'transfer_id' => $lease['id'] ) );
	$leases = array_values( array_diff( $leases, array( $lease['id'] ) ) );
	$call_ability( 'private-transfer', array( 'action' => 'status', 'transfer_id' => $lease['id'] ), false );

	// Verified bytes survived a lost handoff acknowledgement and racing revocation.
	$verified = $issue();
	$claim = $service->claim( $verified, 'verified.bin' );
	$lease = $allocate( $verified, 0, hash( 'sha256', '' ) );
	wpai134_review_require( ! is_wp_error( $lease ) && $claim['transfer_id'] === $lease['id'], 'Recovery allocation failed after cleanup.' );
	$leases[] = $lease['id'];
	$receipt = Private_Transfer_Session::for_browser_handoff( $permissions, $service, $verified )->verify( $lease['id'] );
	wpai134_review_require( ! is_wp_error( $receipt ) && 'verified' === $receipt['state'], 'Fixture verification failed.' );
	$cancel( $verified );
	$recovered = $status( $verified );
	wpai134_review_require( 'verified' === $recovered['state'] && $recovered['link_revoked'] && $lease['id'] === $recovered['transfer_id'] && $receipt['sha256'] === $recovered['sha256'] && 'verified' === $cancel( $verified )['state'], 'Verified receipt did not survive revocation/recovery.' );
	$download = $call_ability( 'file-handoff-create', array( 'direction' => 'download', 'transfer_id' => $lease['id'] ) )['handoff_id'];
	wpai134_review_require( ! is_wp_error( $service->claim( $download ) ), 'Download claim failed.' );
	$sent = Private_Transfer_Session::for_browser_handoff( $permissions, $service, $download )->with_browser_download( $lease['id'], static function ( $stream ) { return '' === stream_get_contents( $stream ); } );
	wpai134_review_require( true === $sent && 'claimed_outcome_pending_or_unknown' === $cancel( $download )['state'], 'In-flight download revocation erased uncertainty.' );
	wpai134_review_require( $service->finish_download( $download ) && 'download_dispatched' === $status( $download )['state'] && 'download_dispatched' === $cancel( $download )['state'], 'Dispatched download receipt lost after cancellation.' );
	$call_ability( 'private-transfer', array( 'action' => 'cancel', 'transfer_id' => $lease['id'] ) );
	$leases = array_values( array_diff( $leases, array( $lease['id'] ) ) );
	$cancel( $id );
	wpai134_review_require( $store->revoke( $token ), 'Disposable OAuth token could not be revoked.' );
	wpai134_review_require( false === $service->browser_ready( $id ) && is_wp_error( $service->claim( $id ) ), 'Revoked source access artifact could redeem link.' );
	echo "PASS: authenticated native handoff issue, same-principal requirement, current Bridge grant and exact access-artifact revocation, durable allocation identity, failed claim, interruption, cancellation and terminal receipt recovery.\n";
} finally {
	wp_set_current_user( $actor );
	if ( '' !== $token ) {
		foreach ( $leases as $lease_id ) { wp_set_current_user( 0 ); wpai134_review_transfer( $token, $session, array( 'action' => 'cancel', 'transfer_id' => $lease_id ) ); }
		$store->revoke( $token );
		wp_set_current_user( $actor );
	}
	if ( is_int( $other ) && $other > 0 ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $other ); }
	if ( false === $old_handoffs ) { delete_option( Browser_Handoff::OPTION ); } else { update_option( Browser_Handoff::OPTION, $old_handoffs, false ); }
	update_option( Settings::OPTION_NAME, $before, false );
}
