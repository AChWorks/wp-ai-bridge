<?php
/**
 * Native registry, bounded exact markup, and copied vs linked patterns (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Support\Bounded_Payload;
use WP_AI_Bridge\Support\Settings;

require_once __DIR__ . '/issue134-review-helper.php';

$actor  = get_current_user_id();
$before = get_option( Settings::OPTION_NAME, array() );
$grants = $before;
$grants[ Settings::GROUP_SITE_READ ]     = 1;
$grants[ Settings::GROUP_BUILDER_WRITE ] = 1;
$grants[ Settings::GROUP_LIVE_CONTENT ]  = 1;
$grants[ Settings::GROUP_ADVANCED_METADATA ] = 1;
$name   = 'wpai225/' . wp_generate_uuid4();
$markup = '<!-- wp:paragraph --><p>' . str_repeat( 'فارسی — ', 14000 ) . '</p><!-- /wp:paragraph -->';
$id     = 0;
$page   = 0;
try {
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( register_block_pattern( $name, array( 'title' => 'Issue225 pattern', 'content' => $markup, 'categories' => array( 'text' ) ) ), 'Native fixture pattern registration failed.' );
	$ability = wp_get_ability( 'wp-ai-bridge/registered-patterns-read' );
	wpai134_review_require( $ability instanceof WP_Ability, 'Registered pattern Ability missing.' );
	$list = $ability->execute( array( 'action' => 'list', 'search' => $name, 'category' => 'text' ) );
	wpai134_review_require( ! is_wp_error( $list ) && 1 === $list['total'] && $name === $list['items'][0]['name'] && ! isset( $list['items'][0]['content'] ), 'Pattern list did not retain compact native identity.' );
	$native = WP_Block_Patterns_Registry::get_instance()->get_registered( $name )['content'];
	$data   = $ability->execute( array( 'action' => 'get', 'name' => $name ) );
	wpai134_review_require( ! is_wp_error( $data ) && false === $data['complete'], 'Large native pattern did not return a bounded partial window.' );
	$hash    = $data['content_sha256'];
	$content = $data['content'];
	while ( ! $data['complete'] ) {
		wpai134_review_require( Bounded_Payload::fits( $data ), 'Pattern page exceeds projected MCP budget.' );
		$next = $data['next_offset'];
		$data = $ability->execute( array( 'action' => 'get', 'name' => $name, 'offset' => $next, 'expected_sha256' => $hash ) );
		wpai134_review_require( ! is_wp_error( $data ) && $data['next_offset'] > $next, 'Exact continuation failed.' );
		$content .= $data['content'];
	}
	wpai134_review_require( $content === $native && hash( 'sha256', $content ) === $hash, 'Reconstructed pattern bytes changed.' );
	$stale = $ability->execute( array( 'action' => 'get', 'name' => $name, 'offset' => 1, 'expected_sha256' => str_repeat( '0', 64 ) ) );
	wpai134_review_require( is_wp_error( $stale ) && 'registered_pattern_changed' === $stale->get_error_code(), 'Stale content continuation was not rejected.' );

	// Reuse existing content lifecycle for managed wp_block records. This is
	// a native synced reference, not a second registry or a copied block.
	$upsert = wp_get_ability( 'wp-ai-bridge/content-upsert' );
	$first  = '<!-- wp:paragraph --><p>First native pattern</p><!-- /wp:paragraph -->';
	$second = '<!-- wp:paragraph --><p>Second native pattern</p><!-- /wp:paragraph -->';
	$saved  = $upsert->execute( array( 'action' => 'create', 'post_type' => 'wp_block', 'title' => 'Issue225 saved fixture', 'content' => $first, 'status' => 'publish' ) );
	wpai134_review_require( ! is_wp_error( $saved ) && ! empty( $saved['id'] ), 'Existing managed-pattern create path failed.' );
	$id = (int) $saved['id'];
	$reference = '<!-- wp:block {"ref":' . $id . '} /-->';
	$independent = $upsert->execute( array( 'action' => 'create', 'post_type' => 'page', 'title' => 'Issue225 independent fixture', 'content' => $first, 'status' => 'draft' ) );
	wpai134_review_require( ! is_wp_error( $independent ) && ! empty( $independent['id'] ), 'Existing independent pattern insertion failed.' );
	$page = (int) $independent['id'];
	wpai134_review_require( false !== strpos( do_blocks( $reference ), 'First native pattern' ), 'Native synced reference did not render source content.' );
	$changed = $upsert->execute( array( 'action' => 'update', 'id' => $id, 'content' => $second, 'expected_modified_gmt' => $saved['modified_gmt'], 'expected_state_hash' => $saved['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $changed ) && false !== strpos( do_blocks( $reference ), 'Second native pattern' ) && $first === get_post_field( 'post_content', $page, 'raw' ), 'Synced vs independent insertion effects diverged from Core: ' . ( is_wp_error( $changed ) ? $changed->get_error_code() : wp_json_encode( array( 'source' => get_post_field( 'post_content', $id, 'raw' ), 'rendered' => do_blocks( $reference ), 'copy' => get_post_field( 'post_content', $page, 'raw' ) ) ) ) );

	$sync_read = wp_get_ability( 'wp-ai-bridge/managed-pattern-sync-read' );
	$sync_write = wp_get_ability( 'wp-ai-bridge/managed-pattern-sync-write' );
	$sync = $sync_read->execute( array( 'id' => $id ) );
	wpai134_review_require( ! is_wp_error( $sync ) && 'synced' === $sync['sync'], 'Native initial synced state not discovered.' );
	$unsynced = $sync_write->execute( array( 'id' => $id, 'sync' => 'unsynced', 'expected_state_hash' => $sync['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $unsynced ) && 'unsynced' === $unsynced['sync'] && 'unsynced' === get_post_meta( $id, 'wp_pattern_sync_status', true ), 'Native unsynced mutation failed: ' . ( is_wp_error( $unsynced ) ? $unsynced->get_error_code() : wp_json_encode( $unsynced ) ) );
	wpai134_review_require( false !== strpos( do_blocks( $reference ), 'Second native pattern' ), 'Sync metadata unexpectedly detached an existing native reference.' );
	wpai134_review_require( is_wp_error( $sync_write->execute( array( 'id' => $id, 'sync' => 'partial', 'expected_state_hash' => $sync['state_hash'] ) ) ), 'Stale sync state was accepted.' );
	$partial = $sync_write->execute( array( 'id' => $id, 'sync' => 'partial', 'expected_state_hash' => $unsynced['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $partial ) && 'partial' === $partial['sync'], 'Native partial sync mutation failed.' );
	$synced = $sync_write->execute( array( 'id' => $id, 'sync' => 'synced', 'expected_state_hash' => $partial['state_hash'] ) );
	wpai134_review_require( ! is_wp_error( $synced ) && 'synced' === $synced['sync'] && '' === get_post_meta( $id, 'wp_pattern_sync_status', true ), 'Native sync reset failed: ' . ( is_wp_error( $synced ) ? $synced->get_error_code() : wp_json_encode( $synced ) ) );
	$grants[ Settings::GROUP_LIVE_CONTENT ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( is_wp_error( $sync_write->execute( array( 'id' => $id, 'sync' => 'unsynced', 'expected_state_hash' => $synced['state_hash'] ) ) ), 'Revoked live pattern mutation was accepted.' );

	$grants[ Settings::GROUP_SITE_READ ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	wpai134_review_require( is_wp_error( $ability->execute( array( 'action' => 'get', 'name' => $name ) ) ), 'Revoked Site Read grant was ignored.' );
	echo "PASS: registered native patterns, byte-exact bounded reads, stale continuation, existing synced/independent content lifecycle and current grant.\n";
} finally {
	wp_set_current_user( $actor );
	if ( $id ) { wp_delete_post( $id, true ); }
	if ( $page ) { wp_delete_post( $page, true ); }
	unregister_block_pattern( $name );
	update_option( Settings::OPTION_NAME, $before, false );
}
