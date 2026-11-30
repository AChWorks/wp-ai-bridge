<?php
/**
 * Installed official Adapter request-only and legacy parity (#225).
 *
 * @package WP_AI_Bridge
 */

use WP_AI_Bridge\Auth\OAuth_Server;
use WP_AI_Bridge\Support\Settings;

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
update_option( Settings::OPTION_NAME, $grants, false );
$token = '';
$id    = 0;
try {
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
	$grants[ Settings::GROUP_BUILDER_WRITE ] = 0;
	update_option( Settings::OPTION_NAME, $grants, false );
	$input['title'] .= ' denied';
	$denied = wpai225_ability( $token, 'wp-ai-bridge/content-upsert', $input );
	wpai134_review_require( true === ( $denied['result']['isError'] ?? false ), 'Modern reused bearer ignored revoked write grant.' );
	wp_set_current_user( $actor );
	wpai134_review_require( $store->revoke( $token ), 'Fixture OAuth revoke failed.' );
	wpai134_review_require( 401 === wpai225_modern( $token, 'tools/list' )->get_status(), 'Revoked OAuth artifact remained valid.' );
	echo "PASS: installed official Adapter modern/legacy contract parity, native draft, header validation and current grant/token revocation.\n";
} finally {
	wp_set_current_user( $actor );
	if ( $id > 0 ) {
		wp_delete_post( $id, true );
	}
	if ( '' !== $token ) {
		$store->revoke( $token );
	}
	update_option( Settings::OPTION_NAME, $before, false );
}
