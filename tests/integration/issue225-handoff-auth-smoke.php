<?php
/**
 * Browser redemption authority follows the exact originating OAuth artifact.
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Auth\OAuth_Server;
use WP_AI_Bridge\Support\Browser_Handoff;
use WP_AI_Bridge\Support\Browser_Handoff_Store;
use WP_AI_Bridge\Support\Admission_Lock;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Private_Transfer_Session;
use WP_AI_Bridge\Support\Transfer_Settings;
use WP_AI_Bridge\Support\Settings;

require_once __DIR__ . '/issue134-review-helper.php';

$actor = get_current_user_id();
$before = get_option( Settings::OPTION_NAME, array() );
$handoffs = array();
$corrupt_fixture = null;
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
	$handoffs[] = $id;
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
	$call_ability = static function ( $name, $params, $success = true ) use ( $token, $session, $actor, &$handoffs ) {
		wp_set_current_user( 0 );
		$result = wpai134_review_call( $token, $session, 'wp-ai-bridge/' . $name, $params )['result'] ?? array();
		wp_set_current_user( $actor );
		$ok = true === ( $result['structuredContent']['success'] ?? false );
		wpai134_review_require( $success === $ok, 'Unexpected handoff recovery result: ' . $name );
		$data = $result['structuredContent']['data'] ?? array();
		if ( $ok && 'file-handoff-create' === $name ) { $handoffs[] = $data['handoff_id']; }
		return $data;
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
	$wrong_nonce = substr( $id, 0, 16 ) . substr( $blocked, 16 );
	wpai134_review_require( false === Browser_Handoff_Store::read( $wrong_nonce ) && false === $service->browser_ready( $wrong_nonce ) && is_wp_error( $service->claim( $wrong_nonce ) ), 'A different nonce selected or claimed a native row.' );
	global $wpdb;
	$blocked_row = Browser_Handoff_Store::read( $blocked );
	$refused = 0;
	$refuse = static function ( $query ) use ( $blocked_row, &$refused, $wpdb ) {
		if ( str_starts_with( $query, "UPDATE {$wpdb->options} SET option_name = " ) && str_contains( $query, ' WHERE option_id = ' . $blocked_row['row_id'] . ' AND ' ) ) {
			++$refused;
			return $query . ' AND 1=0';
		}
		return $query;
	};
	add_filter( 'query', $refuse );
	try {
		wpai134_review_require( is_wp_error( $service->claim( $blocked ) ) && 1 === $refused, 'Refused exact-row durable claim was reported successful or was not exercised.' );
	} finally { remove_filter( 'query', $refuse ); }
	wpai134_review_require( is_array( $service->browser_ready( $blocked ) ), 'Refused exact-row claim changed the ready grant.' );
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
	// Both PHP processes observe the same ready link before either claim
	// can enter the existing coordinator. Exactly one may commit the
	// pre-bound lease ID; the loser cannot overwrite it or allocate bytes.
	$race_id = $issue();
	$race_dir = sys_get_temp_dir() . '/wpai225-handoff-' . wp_generate_uuid4();
	wpai134_review_require( mkdir( $race_dir, 0700 ), 'Concurrent claim fixture directory failed.' );
	$worker = <<<'PHP'
$_SERVER['HTTPS'] = 'on';
require $argv[1];
wp_set_current_user( (int) $argv[2] );
$service = new \WP_AI_Bridge\Support\Browser_Handoff( new \WP_AI_Bridge\Support\Permissions( new \WP_AI_Bridge\Support\Settings() ) );
if ( ! is_array( $service->browser_ready( $argv[3] ) ) ) { exit( 2 ); }
file_put_contents( $argv[4], (string) $GLOBALS['wpdb']->get_var( 'SELECT CONNECTION_ID()' ) );
$result = $service->claim( $argv[3], 'race.bin' );
echo wp_json_encode( is_wp_error( $result ) ? array( 'error' => $result->get_error_code() ) : array( 'transfer_id' => $result['transfer_id'] ) );
PHP;
	$workers = array();
	$lock = Admission_Lock::acquire( 'handoff' );
	try {
		wpai134_review_require( $lock && $lock->is_owned(), 'Parent handoff admission failed.' );
		for ( $n = 0; $n < 2; ++$n ) {
			$marker = $race_dir . '/' . $n;
			$proc = proc_open( array( PHP_BINARY, '-r', $worker, ABSPATH . 'wp-load.php', (string) $actor, $race_id, $marker ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
			wpai134_review_require( is_resource( $proc ), 'Independent handoff worker did not start.' );
			fclose( $pipes[0] );
			$workers[] = array( $proc, $pipes[1], $pipes[2], $marker );
		}
		$deadline = microtime( true ) + 7;
		do {
			$connections = array();
			foreach ( $workers as $w ) { if ( is_file( $w[3] ) ) { $connections[] = (int) file_get_contents( $w[3] ); } }
			$waiting = 0;
			if ( 2 === count( $connections ) && min( $connections ) > 0 ) {
				foreach ( $wpdb->get_results( 'SHOW FULL PROCESSLIST' ) as $process ) {
					if ( in_array( (int) $process->Id, $connections, true ) && false !== stripos( (string) $process->Info, 'GET_LOCK(' ) ) { ++$waiting; }
				}
			}
			if ( 2 === $waiting ) { break; }
			usleep( 20000 );
		} while ( microtime( true ) < $deadline );
		wpai134_review_require( 2 === $waiting, 'Both independent handoff workers did not contend on the same native lock.' );
		$lock->release();
		$lock = null;
		$winners = array();
		$losers = 0;
		foreach ( $workers as &$w ) {
			$stdout = stream_get_contents( $w[1] );
			$stderr = stream_get_contents( $w[2] );
			fclose( $w[1] ); fclose( $w[2] );
			$exit = proc_close( $w[0] ); $w[0] = null;
			$data = json_decode( $stdout, true );
			wpai134_review_require( 0 === $exit && is_array( $data ), 'Concurrent handoff worker failed: ' . $stderr );
			if ( isset( $data['transfer_id'] ) ) { $winners[] = $data['transfer_id']; }
			elseif ( 'handoff_denied' === ( $data['error'] ?? '' ) ) { ++$losers; }
		}
		unset( $w );
		$claimed = $status( $race_id );
		wpai134_review_require( 1 === count( $winners ) && 1 === $losers && $winners[0] === $claimed['transfer_id'] && 'claimed_outcome_pending_or_unknown' === $claimed['state'] && is_wp_error( $service->claim( $race_id ) ), 'Concurrent claims did not preserve one exact durable lease identity.' );
		$cancel( $race_id );
	} finally {
		if ( $lock ) { $lock->release(); }
		foreach ( $workers as $w ) {
			if ( is_resource( $w[0] ) ) { proc_terminate( $w[0] ); fclose( $w[1] ); fclose( $w[2] ); proc_close( $w[0] ); }
			if ( is_file( $w[3] ) ) { unlink( $w[3] ); }
		}
		rmdir( $race_dir );
	}

	// A larger, explicitly synthetic retained collection exercises the
	// persistence path without hundreds of redundant full HTTP transfers.
	// The separate actual HTTPS suite still exercises sequential exchanges,
	// concurrent admission exhaustion and real byte-lease exhaustion.
	$ready_record = $service->browser_ready( $id );
	wpai134_review_require( is_array( $ready_record ), 'Ready source for storage fixture missing.' );
	$completed_record = Browser_Handoff_Store::read( $download )['record'];
	unset( $completed_record['revoked'] );
	$now = time();
	$seed = static function ( $record, $active, $oversized = false ) use ( $wpdb, &$handoffs, &$corrupt_fixture ) {
		unset( $record['id'] );
		$nonce = bin2hex( random_bytes( 24 ) );
		$retain = $record['retain_until'] ?? $record['expires_at'];
		$name = Browser_Handoff_Store::PREFIX . ( $active ? 'a_' . sprintf( '%016x', $record['expires_at'] ) : 'r_' . sprintf( '%016x', $retain ) ) . '_' . sprintf( '%016x', $retain ) . '_' . $nonce;
		$raw = $oversized ? str_repeat( 'x', Browser_Handoff_Store::RECORD_BYTES + 1 ) : wp_json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		wpai134_review_require( 1 === $wpdb->insert( $wpdb->options, array( 'option_name' => $name, 'option_value' => $raw, 'autoload' => 'off' ) ), 'Could not seed isolated native row.' );
		$row_id = (int) $wpdb->insert_id;
		$opaque = sprintf( '%016x', $row_id ) . $nonce;
		if ( $oversized ) { $corrupt_fixture = array( 'option_id' => $row_id, 'option_name' => $name ); }
		else { $handoffs[] = $opaque; }
		return $opaque;
	};
	$historical = array();
	for ( $n = 0; $n < 320; ++$n ) {
		$historical[] = $seed( $completed_record, false );
	}
	$expired = array();
	$old = $completed_record;
	$old['expires_at'] = $now - 120;
	$old['retain_until'] = $now - 60;
	for ( $n = 0; $n < Browser_Handoff_Store::SWEEP_ROWS * 2 + 3; ++$n ) {
		$expired[] = $seed( $old, false );
	}
	$old_ready = $ready_record;
	$old_ready['expires_at'] = $now - 120;
	$expired_ready = $seed( $old_ready, true );
	$old_claim = $old_ready;
	$old_claim['state'] = 'claimed';
	$old_claim['retain_until'] = $now + 120;
	$old_claim['transfer_id'] = bin2hex( random_bytes( 32 ) );
	$old_claim['filename'] = 'recoverable-fixture.bin';
	$recoverable = $seed( $old_claim, true );
	$oversized = $seed( $completed_record, false, true );
	wpai134_review_require( is_wp_error( Browser_Handoff_Store::read( $oversized ) ) && false === $service->browser_ready( $oversized ), 'Oversized corrupt row was decoded or redeemed.' );
	// Capture exact storage query shapes and actual native execution plans.
	$queries = array();
	$trace = static function ( $query ) use ( &$queries, $wpdb ) {
		if ( str_contains( $query, $wpdb->options ) && (
			str_contains( $query, 'CASE WHEN OCTET_LENGTH(option_value)' ) ||
			str_starts_with( $query, "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name >= " ) ||
			str_starts_with( $query, "SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name >= " ) ||
			str_starts_with( $query, "UPDATE {$wpdb->options} SET option_name = " )
		) ) { $queries[] = $query; }
		return $query;
	};
	$history_id = $historical[137];
	$untouched = Browser_Handoff_Store::read( $historical[319] );
	add_filter( 'query', $trace );
	try {
		$historical_before = $status( $history_id );
		$historical_after = $cancel( $history_id );
		wpai134_review_require( 'download_dispatched' === $historical_before['state'] && ! $historical_before['link_revoked'] && 'download_dispatched' === $historical_after['state'] && $historical_after['link_revoked'], 'Exact historical status/cancel failed with a large retained collection.' );
	} finally { remove_filter( 'query', $trace ); }
	$reads = array_values( array_filter( $queries, static function ( $sql ) { return str_starts_with( $sql, 'SELECT ' ); } ) );
	wpai134_review_require( ! empty( $reads ) && count( $reads ) <= 3, 'Exact status/cancel processed unrelated metadata.' );
	foreach ( $reads as $sql ) {
		wpai134_review_require( str_contains( $sql, 'CASE WHEN OCTET_LENGTH(option_value)' ) && str_contains( $sql, ' WHERE option_id = ' . Browser_Handoff_Store::read( $history_id )['row_id'] . ' AND ' ), 'Exact operation used a collection lookup.' );
	}
	$plan = $wpdb->get_row( 'EXPLAIN ' . $reads[0], ARRAY_A );
	wpai134_review_require( 'PRIMARY' === ( $plan['key'] ?? '' ) && 1 === (int) $plan['rows'], 'Exact metadata lookup did not use the native one-row primary-key plan.' );
	// New issuance scans only active indexed keys and two expiry pages.
	$queries = array();
	add_filter( 'query', $trace );
	try { $after_sweep = $issue(); } finally { remove_filter( 'query', $trace ); }
	$pages = array_values( array_filter( $queries, static function ( $sql ) { return str_starts_with( $sql, 'SELECT option_id, option_name FROM ' ); } ) );
	$counts = array_values( array_filter( $queries, static function ( $sql ) { return str_starts_with( $sql, 'SELECT COUNT(*) FROM ' ); } ) );
	wpai134_review_require( 2 === count( $pages ) && 1 === count( $counts ), 'Admission did not use exactly two expiry ranges and one active index count.' );
	foreach ( $pages as $page ) {
		wpai134_review_require( str_ends_with( $page, 'LIMIT ' . Browser_Handoff_Store::SWEEP_ROWS ), 'Expiry sweep did not use its bounded work quantum.' );
	}
	foreach ( array_merge( $pages, $counts ) as $range ) {
		$plan = $wpdb->get_row( 'EXPLAIN ' . $range, ARRAY_A );
		wpai134_review_require( 'option_name' === ( $plan['key'] ?? '' ), 'Admission/expiry did not use the native option-name index.' );
	}
	$remaining = 0;
	foreach ( $expired as $old_id ) { if ( is_array( Browser_Handoff_Store::read( $old_id ) ) ) { ++$remaining; } }
	wpai134_review_require( count( $expired ) - Browser_Handoff_Store::SWEEP_ROWS === $remaining, 'Expiry sweep did not remove precisely one bounded expired-receipt page.' );
	$promoted = Browser_Handoff_Store::read( $recoverable );
	wpai134_review_require( false === Browser_Handoff_Store::read( $expired_ready ) && is_array( $promoted ) && str_starts_with( $promoted['name'], Browser_Handoff_Store::PREFIX . 'r_' ) && $old_claim['transfer_id'] === $promoted['record']['transfer_id'] && 'claimed_outcome_pending_or_unknown' === $status( $recoverable )['state'], 'Expiry sweep removed a recoverable claim or kept an expired unclaimed row.' );
	wpai134_review_require( $untouched === Browser_Handoff_Store::read( $historical[319] ) && is_array( $service->browser_ready( $id ) ) && is_array( $service->browser_ready( $after_sweep ) ), 'Expiry sweep altered a live receipt or ready grant.' );
	$cancel( $after_sweep );

	// A refused new row must not disable recovery of existing exact rows.
	$insert_refused = 0;
	$deny_insert = static function ( $query ) use ( $wpdb, &$insert_refused ) {
		if ( str_starts_with( $query, "INSERT INTO `{$wpdb->options}` " ) && str_contains( $query, Browser_Handoff_Store::PREFIX ) ) {
			++$insert_refused;
			return 'SELECT 0';
		}
		return $query;
	};
	add_filter( 'query', $deny_insert );
	try {
		$call_ability( 'file-handoff-create', array( 'direction' => 'upload', 'purpose' => 'media' ), false );
		wpai134_review_require( 1 === $insert_refused, 'Native storage refusal was not exercised.' );
	} finally { remove_filter( 'query', $deny_insert ); }
	$other_history = $status( $historical[138] );
	$other_cancelled = $cancel( $historical[138] );
	wpai134_review_require( 'download_dispatched' === $other_history['state'] && ! $other_history['link_revoked'] && 'download_dispatched' === $other_cancelled['state'] && $other_cancelled['link_revoked'], 'New row refusal affected existing recovery or exact cancellation.' );
	$drain = $issue();
	$cancel( $drain );
	foreach ( $expired as $old_id ) {
		wpai134_review_require( false === Browser_Handoff_Store::read( $old_id ), 'Expired receipt backlog did not drain across successive bounded sweeps.' );
	}
	wpai134_review_require( $untouched === Browser_Handoff_Store::read( $historical[319] ) && $promoted === Browser_Handoff_Store::read( $recoverable ), 'Repeated bounded sweeps altered a live or recoverable receipt.' );

	// Discriminating source-artifact test: this original ready link has
	// never been claimed or cancelled. Revoke ONLY its originating token.
	$still_ready = $service->browser_ready( $id );
	wpai134_review_require( is_array( $still_ready ) && 'ready' === $still_ready['state'] && empty( $still_ready['revoked'] ) && '' === $still_ready['transfer_id'] && $still_ready['expires_at'] > time(), 'Revocation fixture is not otherwise redeemable immediately before token revocation.' );
	wpai134_review_require( $store->revoke( $token ), 'Disposable OAuth token could not be revoked.' );
	wpai134_review_require( false === $service->browser_ready( $id ) && is_wp_error( $service->claim( $id ) ), 'Revoked source access artifact could redeem link.' );
	echo "PASS: authenticated native handoff issue, same-principal requirement, current Bridge grant and exact access-artifact revocation, durable allocation identity, failed claim, interruption, cancellation and terminal receipt recovery, independent concurrent claims, indexed one-row storage, 320 retained receipts, bounded expiry and native storage refusal.\n";
} finally {
	wp_set_current_user( $actor );
	if ( '' !== $token ) {
		foreach ( $leases as $lease_id ) { wp_set_current_user( 0 ); wpai134_review_transfer( $token, $session, array( 'action' => 'cancel', 'transfer_id' => $lease_id ) ); }
		$store->revoke( $token );
		wp_set_current_user( $actor );
	}
	if ( is_int( $other ) && $other > 0 ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $other ); }
	wpai225_review_cleanup_handoffs( $handoffs );
	if ( is_array( $corrupt_fixture ) ) { $GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->options, $corrupt_fixture, array( '%d', '%s' ) ); wp_cache_delete( $corrupt_fixture['option_name'], 'options' ); }
	update_option( Settings::OPTION_NAME, $before, false );
}
