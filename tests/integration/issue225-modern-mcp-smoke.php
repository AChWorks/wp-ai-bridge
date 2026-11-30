<?php
/**
 * Installed official Adapter request-only and legacy parity (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Auth\OAuth_Server;
use WP_AI_Bridge\Support\Settings;
use WP_AI_Bridge\Support\Browser_Handoff;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Private_Transfer_Session;
use WP_AI_Bridge\Support\Transfer_Settings;

require_once __DIR__ . '/issue134-review-helper.php';

function wpai225_modern( $token, $method, $params = array(), $header_method = null ) {
	wp_set_current_user( 0 );
	$request = new WP_REST_Request( 'POST', OAuth_Server::MCP_REQUEST_ROUTE );
	if ( '' !== $token ) {
		$request->set_header( 'Authorization', 'Bearer ' . $token );
	}
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_header( 'Accept', 'application/json' );
	$request->set_header( 'MCP-Protocol-Version', '2026-07-28' );
	$request->set_header( 'Mcp-Method', $header_method ?? $method );
	if ( 'tools/call' === $method ) {
		$request->set_header( 'Mcp-Name', $params['name'] );
	}
	$params['_meta'] = array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => (object) array(),
		'io.modelcontextprotocol/clientInfo'         => array(
			'name'    => 'wpai225-parity',
			'version' => '1',
		),
	);
	$request->set_body(
		wp_json_encode(
			array(
				'jsonrpc' => '2.0',
				'id'      => 225,
				'method'  => $method,
				'params'  => $params,
			)
		)
	);
	return rest_do_request( $request );
}

function wpai225_ability( $token, $name, $input ) {
	$response = wpai225_modern(
		$token,
		'tools/call',
		array(
			'name'      => 'mcp-adapter-execute-ability',
			'arguments' => array(
				'ability_name' => $name,
				'parameters'   => (object) $input,
			),
		)
	);
	wpai134_review_require( 200 === $response->get_status(), 'Unexpected modern tools/call HTTP status.' );
	return json_decode( wp_json_encode( $response->get_data() ), true );
}

$actor = get_current_user_id();
wpai134_review_require( $actor > 0 && current_user_can( 'manage_options' ), 'Disposable administrator required.' );
$before = get_option( Settings::OPTION_NAME, array() );
$grants = $before;
$grants[ Settings::GROUP_SITE_READ ]     = 1;
$grants[ Settings::GROUP_BUILDER_WRITE ] = 1;
$grants[ Settings::GROUP_LIVE_CONTENT ]  = 0;
$grants[ Settings::GROUP_SITE_CONFIG ] = 1;
update_option( Settings::OPTION_NAME, $grants, false );
$token = '';
$id    = 0;
$original_theme = get_stylesheet();
$theme = 'wpai225-wire-' . wp_generate_uuid4();
$root = get_theme_root() . '/' . $theme;
$handoffs = array();
$leases = array();
try {
	wpai134_review_require( mkdir( $root ) && mkdir( $root . '/templates' ), 'Wire fixture theme creation failed.' );
	file_put_contents( $root . '/style.css', "/*\nTheme Name: Issue225 Wire Parity\nVersion: 1.0\n*/\n" );
	file_put_contents( $root . '/templates/index.html', '<!-- wp:paragraph --><p>Wire test</p><!-- /wp:paragraph -->' );
	file_put_contents( $root . '/theme.json', wp_json_encode( array( 'version' => 3 ) ) );
	wp_clean_themes_cache( false );
	switch_theme( $theme );
	WP_Theme_JSON_Resolver::clean_cached_data();
	list( $token, $session, $store ) = wpai134_review_connect( $actor );
	$discovery = wpai225_modern( $token, 'server/discover' );
	$discover  = json_decode( wp_json_encode( $discovery->get_data() ), true );
	wpai134_review_require( 200 === $discovery->get_status() && in_array( '2026-07-28', $discover['result']['supportedVersions'] ?? array(), true ) && in_array( '2025-11-25', $discover['result']['supportedVersions'] ?? array(), true ), 'Official modern discovery must advertise both supported versions.' );
	$list = wpai225_modern( $token, 'tools/list' );
	wpai134_review_require( 200 === $list->get_status() && in_array( 'mcp-adapter-execute-ability', array_column( json_decode( wp_json_encode( $list->get_data() ), true )['result']['tools'] ?? array(), 'name' ), true ), 'Modern tool discovery missing execution tool.' );
	wpai134_review_require( 401 === wpai225_modern( '', 'tools/list' )->get_status(), 'Missing bearer was accepted.' );
	wpai134_review_require( 400 === wpai225_modern( $token, 'tools/list', array(), 'server/discover' )->get_status(), 'Header/body mismatch was accepted.' );

	$params = array( 'action' => 'get', 'name' => 'wp-ai-bridge/content-upsert' );
	$modern = wpai225_ability( $token, 'wp-ai-bridge/abilities-read', $params );
	wp_set_current_user( 0 );
	$legacy = wpai134_review_call( $token, $session, 'wp-ai-bridge/abilities-read', $params );
	$one    = $modern['result']['structuredContent'] ?? array();
	$two    = $legacy['result']['structuredContent'] ?? array();
	wpai134_review_require( true === ( $one['success'] ?? false ) && $one === $two, 'Modern and legacy exact Ability contract differ.' );
	// Discover the new tools using the same search and exact-contract calls
	// exposed to AI clients. Verify actual modern/legacy catalog parity,
	// not just that an Ability is registered.
	$selection = array(
		'additional-css' => array( 'additional-css-read', 'additional-css-update' ),
		'design-templates' => array( 'design-templates-read', 'design-templates-upsert', 'design-templates-delete' ),
		'global-styles' => array( 'global-styles-read', 'global-styles-update' ),
		'registered-patterns' => array( 'registered-patterns-read' ),
		'managed-pattern-sync' => array( 'managed-pattern-sync-read', 'managed-pattern-sync-write' ),
		'cache-' => array( 'cache-read', 'cache-invalidate', 'cache-flush-all' ),
		'content-duplicate' => array( 'content-duplicate' ),
		'file-handoff' => array( 'file-handoff-create', 'file-handoff-status', 'file-handoff-cancel' ),
	);
	foreach ( $selection as $search => $expected ) {
		$query = array( 'action' => 'list', 'namespace' => 'wp-ai-bridge', 'search' => $search, 'per_page' => 100 );
		$modern = wpai225_ability( $token, 'wp-ai-bridge/abilities-read', $query );
		$legacy = wpai134_review_call( $token, $session, 'wp-ai-bridge/abilities-read', $query );
		$one = $modern['result']['structuredContent'] ?? array();
		$two = $legacy['result']['structuredContent'] ?? array();
		wpai134_review_require( true === ( $one['success'] ?? false ) && $one === $two, 'Ability selection catalog differs: ' . $search );
		$names = array_column( $one['data']['items'] ?? array(), 'name' );
		foreach ( $expected as $suffix ) {
			$name = 'wp-ai-bridge/' . $suffix;
			wpai134_review_require( in_array( $name, $names, true ), 'Discovery did not expose ' . $name );
			$query = array( 'action' => 'get', 'name' => $name );
			$modern = wpai225_ability( $token, 'wp-ai-bridge/abilities-read', $query );
			$legacy = wpai134_review_call( $token, $session, 'wp-ai-bridge/abilities-read', $query );
			$one = $modern['result']['structuredContent'] ?? array();
			$two = $legacy['result']['structuredContent'] ?? array();
			$item = $one['data']['items'][0] ?? array();
			wpai134_review_require( true === ( $one['success'] ?? false ) && $one === $two && $name === ( $item['name'] ?? '' ) && ! empty( $item['description'] ) && isset( $item['input_schema'], $item['output_schema'], $item['annotations'] ), 'Exact selection contract missing or differs: ' . $name );
		}
	}

	$input   = array(
		'action'    => 'create',
		'post_type' => 'post',
		'title'     => 'Issue225 wire parity ' . wp_generate_uuid4(),
		'content'   => '<!-- wp:paragraph --><p>Native draft</p><!-- /wp:paragraph -->',
		'status'    => 'draft',
	);
	$created = wpai225_ability( $token, 'wp-ai-bridge/content-upsert', $input );
	$data    = $created['result']['structuredContent'] ?? array();
	$id      = (int) ( $data['data']['id'] ?? 0 );
	wpai134_review_require( true === ( $data['success'] ?? false ) && $id > 0, 'Modern native draft creation failed.' );
	wp_set_current_user( $actor );
	wpai134_review_require( 'draft' === get_post_status( $id ) && $input['content'] === get_post_field( 'post_content', $id, 'raw' ), 'Draft persistence/readback mismatch.' );

	// The modern path must execute the new families, not merely list tools.
	foreach ( array(
		'wp-ai-bridge/cache-read' => array(),
		'wp-ai-bridge/registered-patterns-read' => array( 'action' => 'list', 'limit' => 1 ),
		'wp-ai-bridge/design-templates-read' => array( 'kind' => 'template', 'action' => 'list', 'limit' => 1 ),
		'wp-ai-bridge/global-styles-read' => array( 'view' => 'stored' ),
		'wp-ai-bridge/additional-css-read' => array( 'stylesheet' => get_stylesheet() ),
	) as $name => $args ) {
		$modern = wpai225_ability( $token, $name, $args );
		wp_set_current_user( 0 );
		$legacy = wpai134_review_call( $token, $session, $name, $args );
		$one = $modern['result']['structuredContent'] ?? array();
		$two = $legacy['result']['structuredContent'] ?? array();
		wpai134_review_require( true === ( $one['success'] ?? false ) && $one === $two, 'Native family modern/legacy result differs: ' . $name );
	}
	// Exercise the real typed writes through both negotiated wire contracts.
	$call = static function ( $era, $name, $args, $success = true ) use ( $token, $session, $actor ) {
		wp_set_current_user( 0 );
		$response = 'modern' === $era ? wpai225_ability( $token, 'wp-ai-bridge/' . $name, $args ) : wpai134_review_call( $token, $session, 'wp-ai-bridge/' . $name, $args );
		wp_set_current_user( $actor );
		$result = $response['result']['structuredContent'] ?? array();
		wpai134_review_require( $success === ( true === ( $result['success'] ?? false ) ), 'Unexpected ' . $era . ' result for ' . $name . ': ' . wp_json_encode( $response['result'] ?? array() ) );
		return $result['data'] ?? array();
	};
	$sections = array(
		'styles' => array( 'color' => array( 'text' => '#123456' ), 'elements' => array( 'link' => array( 'color' => array( 'text' => '#654321' ) ) ), 'blocks' => (object) array() ),
		'settings' => array( 'color' => array( 'palette' => array( array( 'slug' => 'wire-blue', 'name' => 'Wire Blue', 'color' => '#123456' ) ) ), 'spacing' => array( 'spacingSizes' => array() ) ),
	);
	$raw = array();
	foreach ( array( 'legacy', 'modern' ) as $era ) {
		$css_state = $call( $era, 'additional-css-read', array( 'stylesheet' => $theme ) );
		$css_input = array( 'stylesheet' => $theme, 'action' => 'replace', 'css' => '.wire-' . $era . ' {color: red;}', 'expected_state_hash' => $css_state['state_hash'] );
		$call( $era, 'additional-css-update', array_replace( $css_input, array( 'css' => '</style><script>1</script>' ) ), false );
		$css_result = $call( $era, 'additional-css-update', $css_input );
		wpai134_review_require( $css_result['stored_matches_requested'] && wp_get_custom_css( $theme ) === $css_input['css'], 'Wire CSS write did not persist exact content.' );
		$call( $era, 'additional-css-update', $css_input, false );
		$style_state = $call( $era, 'global-styles-read', array( 'view' => 'stored' ) );
		$style_input = array( 'stylesheet' => $theme, 'action' => 'update', 'expected_state_hash' => $style_state['state_hash'] ) + $sections;
		$call( $era, 'global-styles-update', array_replace( $style_input, array( 'styles' => 'malformed' ) ), false );
		wpai134_review_require( $style_state['state_hash'] === $call( $era, 'global-styles-read', array( 'view' => 'stored' ) )['state_hash'], 'Malformed style input changed native state.' );
		$style_result = $call( $era, 'global-styles-update', $style_input );
		wpai134_review_require( $style_result['sections_match_requested'], 'Nested wire style readback mismatch.' );
		$stored = json_decode( get_post_field( 'post_content', $style_result['wp_id'], 'raw' ) );
		$raw[$era] = wp_json_encode( array( 'styles' => $stored->styles, 'settings' => $stored->settings ) );
		wpai134_review_require( is_object( $stored->styles->elements->link->color ) && '#654321' === $stored->styles->elements->link->color->text && is_array( $stored->settings->color->palette ) && 'wire-blue' === $stored->settings->color->palette[0]->slug, 'Nested object/list shape was lost.' );
		// Compare empty-container normalization against the Core REST JSON path.
		$request = new WP_REST_Request( 'POST', '/wp/v2/global-styles/' . $style_result['wp_id'] );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $sections ) );
		$native = rest_do_request( $request );
		wpai134_review_require( ! $native->is_error(), 'Native reference Global Styles request failed.' );
		$reference = json_decode( get_post_field( 'post_content', $style_result['wp_id'], 'raw' ) );
		wpai134_review_require( $raw[$era] === wp_json_encode( array( 'styles' => $reference->styles, 'settings' => $reference->settings ) ), 'Wire container normalization differs from native REST.' );
		$style_state = $call( $era, 'global-styles-read', array( 'view' => 'stored' ) );
		$empty = $call( $era, 'global-styles-update', array( 'stylesheet' => $theme, 'action' => 'update', 'expected_state_hash' => $style_state['state_hash'], 'styles' => (object) array() ) );
		wpai134_review_require( $empty['sections_match_requested'] && empty( json_decode( get_post_field( 'post_content', $empty['wp_id'], 'raw' ), true )['styles'] ), 'Explicit empty native section lost.' );
		$grants[ Settings::GROUP_SITE_CONFIG ] = 0;
		update_option( Settings::OPTION_NAME, $grants, false );
		$call( $era, 'additional-css-update', array_replace( $css_input, array( 'expected_state_hash' => $css_result['state_hash'], 'css' => '.denied{}' ) ), false );
		$call( $era, 'global-styles-update', array_replace( $style_input, array( 'expected_state_hash' => $empty['state_hash'] ) ), false );
		wpai134_review_require( $css_input['css'] === wp_get_custom_css( $theme ) && $empty['state_hash'] === $call( $era, 'global-styles-read', array( 'view' => 'stored' ) )['state_hash'], 'Revoked native design grant produced an effect.' );
		$grants[ Settings::GROUP_SITE_CONFIG ] = 1;
		update_option( Settings::OPTION_NAME, $grants, false );
		$policy = ( new Transfer_Settings() )->bytes();
		$call( $era, 'file-handoff-create', array( 'direction' => 'upload', 'purpose' => 'media', 'expected_bytes' => min( $policy['file'], wp_max_upload_size() ) + 1 ), false );
	}
	wpai134_review_require( $raw['legacy'] === $raw['modern'], 'Typed write wire eras persisted different native JSON.' );
	// Use modern MCP for actual issue, claim/lease recovery, status and cancel.
	$handoff = $call( 'modern', 'file-handoff-create', array( 'direction' => 'upload', 'purpose' => 'media', 'expected_bytes' => 0 ) );
	wpai134_review_require( 'ready' === $handoff['state'] && false === strpos( $handoff['url'], $token ), 'Modern browser issue did not produce safe link.' );
	$handoffs[] = $handoff['handoff_id'];
	$permissions = new Permissions( new Settings() );
	$browser = new Browser_Handoff( $permissions );
	$claim = $browser->claim( $handoff['handoff_id'], 'wire.bin' );
	wpai134_review_require( ! is_wp_error( $claim ), 'Modern-issued native browser claim failed.' );
	$private = Private_Transfer_Session::for_browser_handoff( $permissions, $browser, $handoff['handoff_id'] );
	$lease = $private->begin( 'media', 0, hash( 'sha256', '' ), $policy['file'], min( $policy['chunk'], $policy['file'] ), $policy['sessions'], $policy['ttl'], $policy['active'] );
	wpai134_review_require( ! is_wp_error( $lease ) && $claim['transfer_id'] === $lease['id'], 'Modern-issued exact private allocation failed.' );
	$leases[] = $lease['id'];
	wpai134_review_require( ! is_wp_error( $private->verify( $lease['id'] ) ), 'Modern-issued lease verification failed.' );
	$recovered = $call( 'modern', 'file-handoff-status', array( 'handoff_id' => $handoff['handoff_id'] ) );
	wpai134_review_require( 'verified' === $recovered['state'] && $lease['id'] === $recovered['transfer_id'] && $recovered === $call( 'legacy', 'file-handoff-status', array( 'handoff_id' => $handoff['handoff_id'] ) ), 'Modern handoff recovery or legacy parity failed.' );
	$cancelled = $call( 'modern', 'file-handoff-cancel', array( 'handoff_id' => $handoff['handoff_id'] ) );
	wpai134_review_require( $cancelled['link_revoked'] && 'verified' === $cancelled['state'], 'Modern cancellation lost verified effect.' );
	$call( 'modern', 'private-transfer', array( 'action' => 'cancel', 'transfer_id' => $lease['id'] ) );
	$leases = array();
	$grants[ Settings::GROUP_BUILDER_WRITE ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	$input['title'] .= ' denied';
	$denied = wpai225_ability( $token, 'wp-ai-bridge/content-upsert', $input );
	wpai134_review_require( true === ( $denied['result']['isError'] ?? false ), 'Modern reused bearer ignored revoked write grant.' );
	wp_set_current_user( $actor );
	wpai134_review_require( $store->revoke( $token ), 'Fixture OAuth revoke failed.' );
	wpai134_review_require( 401 === wpai225_modern( $token, 'tools/list' )->get_status(), 'Revoked OAuth artifact remained valid.' );
	echo "PASS: installed official Adapter modern/legacy contract parity, native draft, typed CSS/Global Styles writes and native JSON normalization, malformed/oversize denial, modern handoff recovery, header validation and current grant/token revocation.\n";
} finally {
	wp_set_current_user( $actor );
	if ( $id > 0 ) {
		wp_delete_post( $id, true );
	}
	if ( '' !== $token ) {
		foreach ( $leases as $lease_id ) { wp_set_current_user( 0 ); wpai134_review_transfer( $token, $session, array( 'action' => 'cancel', 'transfer_id' => $lease_id ) ); }
		$store->revoke( $token );
		wp_set_current_user( $actor );
	}
	if ( get_stylesheet() === $theme ) {
		$record = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
		if ( ! empty( $record['ID'] ) ) { wp_delete_post( $record['ID'], true ); }
		$css = wp_get_custom_css_post( $theme );
		if ( $css ) { wp_delete_post( $css->ID, true ); }
		switch_theme( $original_theme );
		WP_Theme_JSON_Resolver::clean_cached_data();
	}
	foreach ( array( '/templates/index.html', '/style.css', '/theme.json' ) as $file ) { if ( is_file( $root . $file ) ) { unlink( $root . $file ); } }
	foreach ( array( '/templates', '' ) as $dir ) { if ( is_dir( $root . $dir ) ) { rmdir( $root . $dir ); } }
	wp_clean_themes_cache( false );
	wpai225_review_cleanup_handoffs( $handoffs );
	update_option( Settings::OPTION_NAME, $before, false );
}
