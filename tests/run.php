<?php
require __DIR__ . '/bootstrap.php';

// The foundation fixture inspects registration; native hook execution is covered
// by the dedicated WordPress configuration-authority integration fixture.
function add_filter( $name, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['wpai_test']['registered_filters'][ $name ][] = array( $callback, $priority, $accepted_args );
	return true;
}

// Native rendering primitives are scoped to this standalone foundation fixture.
// Dedicated native and unified-save tests execute real hooks/security checks.
function nocache_headers() { $GLOBALS['wpai_test']['nocache'] = true; }
function is_multisite() { return false; }
function is_super_admin( $user = false ) { return false; }
function get_current_blog_id() { return 1; }
function get_current_network_id() { return 1; }
function get_network_option( $network, $name, $default = false ) { return $default; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function wp_salt( $scheme = 'auth' ) { return 'synthetic-foundation-settings-salt'; }
function esc_attr__( $value, $domain = '' ) { return esc_attr( $value ); }
function esc_textarea( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wp_max_upload_size() { return 200 * 1024 * 1024; }

use WP_AI_Bridge\Abilities\Ability_Resolver;
use WP_AI_Bridge\Abilities\Content_Eligibility;
use WP_AI_Bridge\Abilities\Registrar;
use WP_AI_Bridge\Admin\Settings_Page;
use WP_AI_Bridge\Admin\Settings_Save;
use WP_AI_Bridge\Support\Environment;
use WP_AI_Bridge\Support\Mutation_Log;
use WP_AI_Bridge\Support\Permissions;
use WP_AI_Bridge\Support\Payload_Settings;
use WP_AI_Bridge\Workspace\Store;
use WP_AI_Bridge\Support\Bounded_Payload;
use WP_AI_Bridge\Support\Settings;

$failures = 0;
$tests    = 0;

function wpai_assert( $condition, $message ) {
	global $failures, $tests;
	++$tests;
	if ( ! $condition ) {
		++$failures;
		fwrite( STDERR, "FAIL: {$message}\n" );
	}
}

function wpai_test_ability( $name, array $properties = array(), array $meta = array(), $category = 'test' ) {
	return new WP_Native_Builder_Test_Ability(
		$name,
		$name,
		'Test ability ' . $name,
		$category,
		array(
			'type'       => 'object',
			'properties' => $properties,
		),
		$meta
	);
}

$environment = new Environment();
wpai_assert( false === $environment->abilities_api_available(), 'Abilities API is absent when WP_Ability is unavailable.' );
wpai_assert( false === $environment->mcp_adapter_available(), 'MCP Adapter is absent when its class is unavailable.' );

eval( 'class WP_Ability {}' );
wpai_assert( true === $environment->abilities_api_available(), 'Abilities API is detected on the supported WordPress baseline.' );

eval( 'namespace WP\\MCP\\Core; class McpAdapter {}' );
define( 'WP_MCP_VERSION', '0.6.1' );
wpai_assert( true === $environment->mcp_adapter_available(), 'MCP Adapter class detection works.' );
wpai_assert( '0.6.1' === $environment->mcp_adapter_version(), 'MCP Adapter version detection uses WP_MCP_VERSION.' );

wpai_test_reset_state();
$settings = new Settings();
$defaults = $settings->defaults();
wpai_assert( 1 === $defaults[ Settings::GROUP_SITE_READ ], 'Site Read defaults to enabled.' );
wpai_assert( 0 === $defaults[ Settings::GROUP_BUILDER_WRITE ], 'Builder Write defaults to disabled.' );
wpai_assert( 0 === $defaults[ Settings::GROUP_LIVE_CONTENT ], 'Live Content defaults to disabled.' );
wpai_assert( 0 === $defaults[ Settings::GROUP_SOURCE_EDITING ], 'Source Editing defaults to disabled.' );
wpai_assert( 0 === $defaults[ Settings::GROUP_COMMENTS ], 'Comments defaults to disabled.' );
$GLOBALS['wpai_test']['options'][ Settings::OPTION_NAME ] = array( Settings::GROUP_CODE_EXTENSIONS => 1 );
$upgrade_settings = $settings->all();
wpai_assert( 1 === $upgrade_settings[ Settings::GROUP_CODE_EXTENSIONS ], 'Existing Code & Extensions consent is preserved on upgrade.' );
wpai_assert( 0 === $upgrade_settings[ Settings::GROUP_SOURCE_EDITING ], 'Existing Code & Extensions consent does not silently enable Source Editing on upgrade.' );
wpai_assert( 0 === $upgrade_settings[ Settings::GROUP_COMMENTS ], 'Existing access grants do not silently enable Comments on upgrade.' );
$GLOBALS['wpai_test']['options'][ Settings::OPTION_NAME ] = array();

$sanitized = $settings->sanitize(
	array(
		Settings::GROUP_SITE_READ      => '1',
		Settings::GROUP_BUILDER_WRITE => 'yes',
		'unknown_group'                => '1',
	)
);
wpai_assert( ! isset( $sanitized['unknown_group'] ), 'Unknown access groups are discarded.' );
wpai_assert( 1 === $sanitized[ Settings::GROUP_BUILDER_WRITE ], 'Known enabled access group is persisted as a boolean integer.' );
wpai_assert( 0 === $sanitized[ Settings::GROUP_LIVE_CONTENT ], 'Missing checkbox values persist as disabled.' );

$settings->register();
$registered_setting = $GLOBALS['wpai_test']['registered_settings'][ Settings::OPTION_NAME ];
wpai_assert( Settings::OPTION_GROUP === $registered_setting['group'], 'Settings register in the bridge option group.' );
wpai_assert( false === $registered_setting['args']['show_in_rest'], 'Bridge access settings are not exposed for REST writes.' );
wpai_assert( is_callable( $registered_setting['args']['sanitize_callback'] ), 'Settings have a sanitize callback.' );

// Operator-configurable response budgets are an independent Settings API
// option; changing them must not alter WordPress/Bridge access grants.
$payload = new Payload_Settings();
wpai_assert( 512 === $payload->defaults()[ Payload_Settings::DOCUMENT_KEY ] &&
	128 === $payload->defaults()[ Payload_Settings::NOTES_KEY ], 'Workspace record defaults are higher and independent of the transport envelope.' );
wpai_assert( 512 * 1024 === Store::document_limit() &&
	128 * 1024 === Store::notes_limit(), 'Workspace storage quotas must not inherit MCP response/window budgets.' );
wpai_assert( 128 === $payload->defaults()[ Payload_Settings::RESPONSE_KEY ] &&
	128 === $payload->defaults()[ Payload_Settings::WINDOW_KEY ], 'Conservative wire-compatible defaults must exceed the original fixed limits.' );
wpai_assert( 128 * 1024 === Bounded_Payload::response_limit() &&
	128 * 1024 === Bounded_Payload::window_limit(), 'Default per-site limits must be effective without a saved option.' );
$payload->register();
$payload_registration = $GLOBALS['wpai_test']['registered_settings'][ Payload_Settings::OPTION_NAME ] ?? array();
wpai_assert( Payload_Settings::OPTION_GROUP === ( $payload_registration['group'] ?? '' ) &&
	false === ( $payload_registration['args']['show_in_rest'] ?? true ) &&
	is_callable( $payload_registration['args']['sanitize_callback'] ?? null ), 'Independent payload setting must be private and registered through WP Settings API.' );
$payload_valid = $payload->sanitize(
	array(
		Payload_Settings::RESPONSE_KEY => '128',
		Payload_Settings::WINDOW_KEY   => '256',
	)
);
wpai_assert( 128 === $payload_valid[ Payload_Settings::RESPONSE_KEY ] && 256 === $payload_valid[ Payload_Settings::WINDOW_KEY ], 'Whole-KiB per-site transport values were rejected.' );
wpai_assert( 512 === $payload_valid[ Payload_Settings::DOCUMENT_KEY ] &&
	128 === $payload_valid[ Payload_Settings::NOTES_KEY ], 'Saving only transport budgets must preserve current Workspace quotas.' );

update_option( Payload_Settings::OPTION_NAME, $payload_valid );
wpai_assert( 128 * 1024 === Bounded_Payload::response_limit() && 256 * 1024 === Bounded_Payload::window_limit(), 'Runtime limits ignored validated administrator values.' );
wpai_assert(
	Bounded_Payload::fits( str_repeat( 'a', 60 * 1024 ) ) &&
	! Bounded_Payload::fits( str_repeat( 'a', 100 * 1024 ) ),
	'Expanded MCP budget must permit useful larger results but count the duplicated Adapter envelope.'
);
$wire_fixture      = array( 'content' => str_repeat( 'سلام WordPress', 2200 ) );
$wire_structured   = array( 'success' => true, 'data' => $wire_fixture );
$wire_text         = wp_json_encode( $wire_structured );
$wire_actual       = wp_json_encode(
	array(
		'jsonrpc' => '2.0',
		'id'      => 42,
		'result'  => array(
			'content'           => array( array( 'type' => 'text', 'text' => $wire_text ) ),
			'isError'           => false,
			'structuredContent' => $wire_structured,
		),
	)
);
wpai_assert(
	is_string( $wire_actual ) &&
	Bounded_Payload::projected_mcp_bytes( $wire_fixture ) >= strlen( $wire_actual ),
	'Projected MCP wire budget omitted official Adapter duplicated text/structured content.'
);
$sample_window = Bounded_Payload::text_window( str_repeat( 'b', 320 * 1024 ), 0, 120 * 1024 );
wpai_assert( ! is_wp_error( $sample_window ) && 120 * 1024 === $sample_window['next_offset'] && ! $sample_window['complete'], 'Increased per-request text window did not advance correctly.' );
wpai_assert( is_wp_error( Bounded_Payload::text_window( 'abc', 0, 257 * 1024 ) ), 'Oversized requested window bypassed current admin limit.' );

$payload_after_bad = $payload->sanitize(
	array(
		Payload_Settings::RESPONSE_KEY => '9999999999999999999999999',
		Payload_Settings::WINDOW_KEY   => '2e3',
		Settings::GROUP_BUILDER_WRITE  => 1,
	)
);
wpai_assert( $payload_valid === $payload_after_bad, 'Invalid/unknown values silently changed transfer or access settings.' );
$payload_after_mixed = $payload->sanitize(
	array(
		Payload_Settings::RESPONSE_KEY => '96',
		Payload_Settings::WINDOW_KEY   => array( 'unexpected' ),
	)
);
wpai_assert( 96 === $payload_after_mixed[ Payload_Settings::RESPONSE_KEY ] &&
	256 === $payload_after_mixed[ Payload_Settings::WINDOW_KEY ], 'Invalid nested field discarded a valid independent setting.' );
update_option( Payload_Settings::OPTION_NAME, $payload_after_mixed );
wpai_assert( ! Bounded_Payload::fits( str_repeat( 'a', 60 * 1024 ) ), 'Lowered runtime MCP wire-response budget was not honored.' );
wpai_assert( 96 * 1024 === Bounded_Payload::response_limit(), 'Decreased configured budget not effective.' );
$payload_with_workspace = $payload->sanitize(
	array(
		Payload_Settings::DOCUMENT_KEY => '512',
		Payload_Settings::NOTES_KEY    => '128',
	)
);
update_option( Payload_Settings::OPTION_NAME, $payload_with_workspace );
wpai_assert( 512 * 1024 === Store::document_limit() && 128 * 1024 === Store::notes_limit(), 'Increasing Workspace quota changed transport settings or failed to apply.' );
$store = new Store();
$validate_record = new ReflectionMethod( Store::class, 'validate_input_fidelity' );
wpai_assert( true === $validate_record->invoke( $store, array( 'content' => str_repeat( 'd', 300 * 1024 ) ), 'document' ),
	'Administrator-expanded Workspace document quota was ignored.' );
wpai_assert( true === $validate_record->invoke( $store, array( 'notes' => str_repeat( 'n', 100 * 1024 ) ), 'task' ),
	'Administrator-expanded Workspace task notes quota was ignored.' );
wpai_assert( is_wp_error( $validate_record->invoke( $store, array( 'content' => str_repeat( 'd', 513 * 1024 ) ), 'document' ) ),
	'Oversized document was silently accepted or truncated.' );
wpai_assert( is_wp_error( $validate_record->invoke( $store, array( 'notes' => str_repeat( 'n', 129 * 1024 ) ), 'task' ) ),
	'Oversized task notes were silently accepted or truncated.' );
$reduced_workspace = $payload->sanitize(
	array(
		Payload_Settings::DOCUMENT_KEY => '64',
		Payload_Settings::NOTES_KEY    => '16',
	)
);
update_option( Payload_Settings::OPTION_NAME, $reduced_workspace );
wpai_assert( is_wp_error( $validate_record->invoke( $store, array( 'content' => str_repeat( 'd', 65 * 1024 ) ), 'document' ) ),
	'Lowering admin quota failed to reject a new oversized document write.' );
wpai_assert( is_wp_error( $validate_record->invoke( $store, array( 'notes' => str_repeat( 'n', 17 * 1024 ) ), 'task' ) ),
	'Lowering admin notes quota failed to reject new oversized task notes.' );
wpai_assert( $payload->defaults()[ Payload_Settings::RESPONSE_KEY ] !== $payload->defaults()[ Payload_Settings::DOCUMENT_KEY ],
	'Transport and storage limits were conflated.' );
wpai_assert( $payload->defaults() === ( new Payload_Settings() )->all() ||
	96 === $payload->all()[ Payload_Settings::RESPONSE_KEY ], 'Payload setting readback failed.' );
// The test suite also needs the fresh-install defaults on all unrelated
// content fixture cases; local per-site operator values never remain global.
$GLOBALS['wpai_test']['options'][ Payload_Settings::OPTION_NAME ] = array();
wpai_assert( 128 * 1024 === Bounded_Payload::response_limit(), 'Restoring defaults did not clear the per-site override.' );

$GLOBALS['wpai_test']['options'][ Settings::OPTION_NAME ] = array( Settings::GROUP_SITE_READ => 1 );
$permissions = new Permissions( $settings );
wpai_assert( true === $permissions->allowed( Settings::GROUP_SITE_READ, 'read' ), 'Enabled group plus WordPress capability authorizes an ability.' );
$GLOBALS['wpai_test']['capabilities']['read'] = false;
wpai_assert( false === $permissions->allowed( Settings::GROUP_SITE_READ, 'read' ), 'Missing WordPress capability denies an ability.' );
$GLOBALS['wpai_test']['capabilities']['read'] = true;
$GLOBALS['wpai_test']['options'][ Settings::OPTION_NAME ][ Settings::GROUP_SITE_READ ] = 0;
wpai_assert( false === $permissions->allowed( Settings::GROUP_SITE_READ, 'read' ), 'Disabled bridge group denies an ability.' );
wpai_assert( false === $permissions->allowed( 'unknown_group', 'read' ), 'Unknown bridge group is denied.' );

$GLOBALS['wpai_test']['options'][ Settings::OPTION_NAME ] = $settings->defaults();
$registrar = new Registrar( $environment, $settings, $permissions );
$registrar->register_category();
$registrar->register_abilities();
// Prove registration itself is locale-independent, not merely catalog
// projection after a registry was initialized in English.
function wpai_assert_english_contract_registration( Registrar $registrar ) {
	$registrar->register_category();
	$keys = array_flip( array( 'label', 'description', 'category', 'input_schema', 'output_schema', 'meta' ) );
	$snapshot = static function () use ( $keys ) {
		return array_map( static fn( $args ) => array_intersect_key( $args, $keys ), $GLOBALS['wpai_test']['registered_abilities'] );
	};
	$before = $snapshot();
	$categories = $GLOBALS['wpai_test']['registered_categories'];
	foreach ( $before as $name => $args ) {
		wpai_assert( '' !== trim( $args['label'] ) && '' !== trim( $args['description'] ) && 1 === preg_match( '/^[\x20-\x7e]+$/D', $args['label'] ) && 1 === preg_match( '/^[\x20-\x7e]+$/D', $args['description'] ), 'English registration metadata missing: ' . $name );
	}
	$GLOBALS['wpai_test_gettext'] = static fn( $text, $domain ) => 'wp-ai-bridge' === $domain ? 'translated: ' . $text : $text;
	try {
		wpai_assert( 'translated: Dashboard' === __( 'Dashboard', 'wp-ai-bridge' ), 'Synthetic locale did not activate.' );
		$GLOBALS['wpai_test']['registered_abilities'] = array();
		$GLOBALS['wpai_test']['registered_categories'] = array();
		$registrar->register_category();
		$registrar->register_abilities();
		wpai_assert( $before === $snapshot(), 'Bridge Ability contracts changed under translation.' );
		wpai_assert( $categories === $GLOBALS['wpai_test']['registered_categories'], 'Bridge category changed under translation.' );
	} finally {
		unset( $GLOBALS['wpai_test_gettext'] );
	}
}
wpai_assert_english_contract_registration( $registrar );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_categories'][ Registrar::CATEGORY ] ), 'Bridge ability category is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/bridge-info'] ), 'Bridge discovery ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/site-context'] ), 'Site context ability is registered.' );
$ability = $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/bridge-info'];
wpai_assert( true === $ability['meta']['mcp']['public'], 'Bridge discovery ability explicitly opts into MCP exposure.' );
wpai_assert( true === $ability['meta']['annotations']['readonly'], 'Bridge discovery ability is marked read-only.' );
wpai_assert( true === call_user_func( $ability['permission_callback'] ), 'Bridge discovery ability permission callback honors Site Read.' );
$bridge_info = call_user_func( $ability['execute_callback'] );
wpai_assert( '0.4.0' === $bridge_info['plugin_version'], 'Bridge discovery ability returns plugin version.' );
wpai_assert( true === $bridge_info['mcp_adapter']['available'], 'Bridge discovery ability reports adapter availability.' );

wpai_test_reset_state();
$GLOBALS['wpai_test']['abilities'] = array(
	'vendor/private' => wpai_test_ability(
		'vendor/private',
		array( 'post_type' => array( 'type' => 'string' ) ),
		array( 'public' => false )
	),
	'vendor/mcp-optout' => wpai_test_ability(
		'vendor/mcp-optout',
		array( 'post_type' => array( 'type' => 'string' ) ),
		array( 'public' => true, 'mcp' => array( 'public' => false ) )
	),
	'vendor/compatible' => wpai_test_ability(
		'vendor/compatible',
		array(
			'post_type' => array( 'type' => 'string' ),
			'fields'    => array( 'type' => 'array' ),
		),
		array( 'public' => true, 'mcp' => array( 'public' => true ) ),
		'content'
	),
	'wp-ai-bridge/internal' => wpai_test_ability( 'wp-ai-bridge/internal', array(), array( 'public' => true ) ),
	'mcp-adapter/meta' => wpai_test_ability( 'mcp-adapter/meta', array(), array( 'public' => true ) ),
);
$resolver = new Ability_Resolver();
$resolved = $resolver->find(
	array( 'vendor/private', 'vendor/mcp-optout', 'vendor/compatible' ),
	array( 'post_type', 'fields' )
);
wpai_assert( $resolved instanceof WP_Native_Builder_Test_Ability, 'Resolver finds a compatible external Ability.' );
wpai_assert( 'vendor/compatible' === $resolved->get_name(), 'Resolver skips private and MCP-opted-out candidates.' );
wpai_assert( null === $resolver->find( array( 'vendor/compatible' ), array( 'missing_input' ) ), 'Resolver rejects an incompatible input contract.' );
wpai_assert( false === $resolver->is_mcp_exposed( $GLOBALS['wpai_test']['abilities']['vendor/mcp-optout'] ), 'Explicit MCP opt-out overrides general public exposure.' );

$catalog       = $resolver->public_catalog( 50 );
$catalog_names = array_map(
	static function ( $item ) {
		return $item['name'];
	},
	$catalog
);
wpai_assert( in_array( 'vendor/compatible', $catalog_names, true ), 'Catalog surfaces an already-installed third-party public Ability.' );
wpai_assert( ! in_array( 'wp-ai-bridge/internal', $catalog_names, true ), 'Catalog does not mirror Bridge-owned Abilities.' );
wpai_assert( ! in_array( 'mcp-adapter/meta', $catalog_names, true ), 'Catalog omits MCP Adapter meta abilities.' );

wpai_test_reset_state();
$GLOBALS['wpai_test']['options'] = array(
	Settings::OPTION_NAME   => $settings->defaults(),
	'permalink_structure'   => '/%postname%/',
	'show_on_front'         => 'page',
	'page_on_front'         => 42,
	'page_for_posts'        => 43,
	'active_plugins'        => array( 'acme/acme.php' ),
);
$GLOBALS['wpai_test']['capabilities'] = array(
	'read'              => true,
	'edit_posts'        => true,
	'publish_posts'     => true,
	'upload_files'      => true,
	'manage_categories' => true,
);
$GLOBALS['wpai_test']['plugins'] = array(
	'acme/acme.php' => array( 'Name' => 'Acme Content', 'Version' => '2.3.4' ),
);
$GLOBALS['wpai_test']['theme'] = array(
	'Name'       => 'Twenty Twenty-Six',
	'Version'    => '1.0',
	'stylesheet' => 'twentytwentysix',
	'template'   => 'twentytwentysix',
	'block'      => true,
);
$GLOBALS['wpai_test']['post_types'] = array(
	'book' => (object) array(
		'name'         => 'book',
		'label'        => 'Books',
		'hierarchical' => false,
		'show_in_rest' => true,
		'rest_base'    => 'books',
	),
);
$GLOBALS['wpai_test']['post_type_supports'] = array(
	'book' => array( 'editor' => true, 'thumbnail' => true ),
);
$admin_record = (object) array(
	'name'               => 'admin_record',
	'cap'                => (object) array( 'edit_posts' => 'edit_posts' ),
	'public'             => false,
	'publicly_queryable' => false,
	'show_ui'            => true,
	'show_in_rest'       => false,
);
$content_record = (object) array(
	'name'               => 'content_record',
	'cap'                => (object) array( 'edit_posts' => 'edit_posts' ),
	'public'             => true,
	'publicly_queryable' => true,
	'show_ui'            => true,
	'show_in_rest'       => true,
);
$GLOBALS['wpai_test']['post_types']['admin_record']   = $admin_record;
$GLOBALS['wpai_test']['post_types']['content_record'] = $content_record;
$GLOBALS['wpai_test']['post_type_supports']['content_record'] = array( 'editor' => true );
wpai_assert( null === Content_Eligibility::post_type_object( 'admin_record' ), 'show_ui alone does not make an administrative CPT generic Builder content.' );
wpai_assert( $content_record === Content_Eligibility::post_type_object( 'content_record' ), 'A content-facing CPT remains eligible for generic Builder content.' );
wpai_assert( false === Content_Eligibility::supports_blocks( 'admin_record' ), 'Administrative non-editor CPTs are rejected as Gutenberg targets.' );
wpai_assert( true === Content_Eligibility::supports_blocks( 'content_record' ), 'Content-facing editor CPTs remain valid Gutenberg targets.' );
wpai_assert( null === Content_Eligibility::post_type_object( 'wpai_doc' ), 'Workspace documents are explicitly rejected as generic content.' );
wpai_assert( null === Content_Eligibility::post_type_object( 'wpai_task' ), 'Workspace tasks are explicitly rejected as generic content.' );
wpai_assert( false === Content_Eligibility::supports_blocks( 'wpai_doc' ), 'Workspace documents cannot be targeted by generic Gutenberg abilities.' );

$GLOBALS['wpai_test']['taxonomies'] = array(
	'genre' => (object) array(
		'name'         => 'genre',
		'label'        => 'Genres',
		'hierarchical' => true,
		'show_in_rest' => true,
		'rest_base'    => 'genres',
		'object_type'  => array( 'book' ),
	),
);
$GLOBALS['wpai_test']['abilities'] = array(
	'core/get-site-info' => wpai_test_ability( 'core/get-site-info', array( 'fields' => array( 'type' => 'array' ) ), array( 'public' => true, 'mcp' => array( 'public' => true ) ), 'site' ),
	'core/get-user-info' => wpai_test_ability( 'core/get-user-info', array( 'fields' => array( 'type' => 'array' ) ), array( 'public' => true, 'mcp' => array( 'public' => true ) ), 'user' ),
	'core/get-environment-info' => wpai_test_ability( 'core/get-environment-info', array( 'fields' => array( 'type' => 'array' ) ), array( 'public' => true, 'mcp' => array( 'public' => true ) ), 'site' ),
	'acme/site-builder-info' => wpai_test_ability( 'acme/site-builder-info', array(), array( 'public' => true, 'mcp' => array( 'public' => true ) ), 'acme' ),
);
$permissions = new Permissions( $settings );
$registrar   = new Registrar( $environment, $settings, $permissions );
$registrar->register_abilities();
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/content-read'] ), 'Bridge content-read fallback remains registered unless a provider contract is deliberately verified.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/content-upsert'] ), 'Bridge content mutation fallback remains available for uncovered operations.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/blocks-read'] ), 'Generic Gutenberg block inspection ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/blocks-mutate'] ), 'Generic Gutenberg block mutation ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/media-read'] ), 'Generic Media Library inspection ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/media-upload'] ), 'Bounded WordPress media upload ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/media-update'] ), 'Media metadata update ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/media-delete'] ), 'Gated media deletion ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/terms-read'] ), 'Generic taxonomy inspection ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/term-upsert'] ), 'Generic taxonomy term mutation ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/terms-assign'] ), 'Generic taxonomy assignment ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/term-delete'] ), 'Gated taxonomy term deletion ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/navigation-read'] ), 'Theme-neutral navigation inspection ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/classic-navigation-mutate'] ), 'Classic navigation mutation ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/integration-status'] ), 'Optional integration status ability is registered without requiring providers.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/site-settings-read'] ), 'Bounded site settings read ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/site-settings-update'] ), 'Bounded site settings update ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/extensions-read'] ), 'Extension inspection ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/extension-lifecycle'] ), 'Extension lifecycle ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/source-files-read'] ), 'Elevated installed source inspection ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/source-file-preview'] ), 'Elevated source preview ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/source-file-apply'] ), 'Elevated source apply ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/source-file-recover'] ), 'Elevated source recovery ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/users-read'] ), 'User and role inspection ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/user-upsert'] ), 'Bounded user mutation ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/user-remove'] ), 'Explicit reassignment user removal ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/comments-read'] ), 'Comment inspection ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/comment-reply'] ), 'Comment reply ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/comment-status'] ), 'Comment moderation ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/comment-delete'] ), 'Comment deletion ability is registered.' );
wpai_assert( ! isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-forms-read'] ), 'Gravity Forms fallback disappears when GFAPI is unavailable.' );
wpai_assert( ! isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/snippets-read'] ), 'Code Snippets fallback disappears when its supported API is unavailable.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/workspace-resume'] ), 'Compact Workspace resume ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/workspace-document'] ), 'Workspace document ability is registered.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/workspace-task'] ), 'Workspace task ability is registered.' );
wpai_assert( false === $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/workspace-document']['input_schema']['additionalProperties'], 'Workspace document input schema is closed.' );
wpai_assert( false === $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/workspace-task']['input_schema']['additionalProperties'], 'Workspace task input schema is closed.' );


// Simulate the documented GFAPI surface only after the provider-absent assertions above.
eval( 'class GFAPI {
	public static $forms = array();
	public static $next_id = 1;
	public static function get_forms( $active = null, $trash = false, $sort_column = "id", $sort_dir = "ASC" ) {
		$forms = array_values( self::$forms );
		return array_values( array_filter( $forms, static function ( $form ) use ( $active, $trash ) {
			if ( null !== $active && (bool) $form["is_active"] !== (bool) $active ) { return false; }
			if ( null !== $trash && (bool) $form["is_trash"] !== (bool) $trash ) { return false; }
			return true;
		} ) );
	}
	public static function get_form( $id ) { return isset( self::$forms[ $id ] ) ? self::$forms[ $id ] : false; }
	public static function form_id_exists( $id ) { return isset( self::$forms[ $id ] ); }
	public static function add_form( $form ) { $id = self::$next_id++; $form["id"] = $id; $form["is_active"] = false; $form["is_trash"] = false; self::$forms[ $id ] = $form; return $id; }
	public static function update_form( $form ) { if ( empty( $form["id"] ) || ! isset( self::$forms[ $form["id"] ] ) ) { return false; } $old = self::$forms[ $form["id"] ]; self::$forms[ $form["id"] ] = array_merge( $old, $form ); return true; }
	public static function update_form_property( $id, $property, $value ) { if ( ! isset( self::$forms[ $id ] ) ) { return false; } self::$forms[ $id ][ $property ] = $value; return true; }
	public static function delete_form( $id ) { if ( ! isset( self::$forms[ $id ] ) ) { return false; } unset( self::$forms[ $id ] ); return true; }
}' );
$GLOBALS['wpai_test']['registered_abilities'] = array();
$gf_registrar = new Registrar( $environment, $settings, $permissions );
$gf_registrar->register_abilities();
wpai_assert_english_contract_registration( $gf_registrar );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-forms-read'] ), 'Documented GFAPI surface registers the Bridge fallback when no native Gravity Forms Ability is observed.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-form-upsert'] ), 'GFAPI fallback includes form creation/update.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-form-status'] ), 'GFAPI fallback includes form activation state.' );
wpai_assert( isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-form-delete'] ), 'GFAPI fallback includes gated form deletion.' );
$gf_read = $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-forms-read'];
$GLOBALS['wpai_test']['capabilities']['gravityforms_edit_forms'] = true;
wpai_assert( true === call_user_func( $gf_read['permission_callback'] ), 'GFAPI fallback form reads use the supported gravityforms_edit_forms capability.' );
unset( $GLOBALS['wpai_test']['capabilities']['gravityforms_edit_forms'] );
wpai_assert( false === call_user_func( $gf_read['permission_callback'] ), 'A user without gravityforms_edit_forms is denied GFAPI fallback form reads.' );
$GLOBALS['wpai_test']['capabilities']['gravityforms_view_forms'] = true;
wpai_assert( false === call_user_func( $gf_read['permission_callback'] ), 'An invented gravityforms_view_forms capability does not authorize GFAPI fallback form reads.' );
unset( $GLOBALS['wpai_test']['capabilities']['gravityforms_view_forms'] );
$GLOBALS['wpai_test']['capabilities']['gravityforms_edit_forms'] = true;
$gf_upsert = $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-form-upsert'];
$gf_created = call_user_func( $gf_upsert['execute_callback'], array( 'action' => 'create', 'form' => array( 'title' => 'Provider contract fixture', 'description' => 'Fast GFAPI fallback coverage', 'fields' => array() ) ) );
wpai_assert( ! is_wp_error( $gf_created ) && 1 === $gf_created['form']['id'], 'GFAPI fallback creates and reads back a form without private storage access.' );
$gf_list = call_user_func( $gf_read['execute_callback'], array( 'action' => 'list' ) );
wpai_assert( ! is_wp_error( $gf_list ) && 1 === count( $gf_list['items'] ) && 'Provider contract fixture' === $gf_list['items'][0]['title'], 'Authorized GFAPI fallback form reads list forms through the documented provider API.' );
$gf_status = $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-form-status'];
$gf_activated = call_user_func( $gf_status['execute_callback'], array( 'id' => 1, 'active' => true ) );
wpai_assert( ! is_wp_error( $gf_activated ) && true === $gf_activated['form']['active'], 'GFAPI fallback updates form activation state.' );
$gf_delete = $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-form-delete'];
$gf_deleted = call_user_func( $gf_delete['execute_callback'], array( 'id' => 1 ) );
wpai_assert( ! is_wp_error( $gf_deleted ) && true === $gf_deleted['deleted'], 'GFAPI fallback deletes through GFAPI rather than provider storage internals.' );
unset( $GLOBALS['wpai_test']['capabilities']['gravityforms_edit_forms'] );

// A current MCP-exposed native Gravity Forms Ability must suppress the Bridge GFAPI duplicate.
$GLOBALS['wpai_test']['abilities']['gravityforms/forms-get'] = wpai_test_ability( 'gravityforms/forms-get', array( 'id' => array( 'type' => 'integer' ) ), array( 'public' => true, 'mcp' => array( 'public' => true ) ), 'gravityforms' );
$GLOBALS['wpai_test']['registered_abilities'] = array();
$gf_native_registrar = new Registrar( $environment, $settings, $permissions );
$gf_native_registrar->register_abilities();
wpai_assert( ! isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-forms-read'] ), 'Observed MCP-exposed Gravity Forms native Ability suppresses the GFAPI fallback.' );
$integration_status = call_user_func( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/integration-status']['execute_callback'] );
wpai_assert( 'ability' === $integration_status['gravity_forms']['mode'], 'Integration status prefers observed Gravity Forms native Abilities over GFAPI fallback.' );
wpai_assert( in_array( 'gravityforms/forms-get', $integration_status['gravity_forms']['ability_names'], true ), 'Integration status exposes the observed stable Gravity Forms Ability name.' );

// A provider-native Ability hidden from MCP must still suppress the Bridge fallback and must not be reported as an active API fallback.
$GLOBALS['wpai_test']['abilities']['gravityforms/forms-get'] = wpai_test_ability( 'gravityforms/forms-get', array( 'id' => array( 'type' => 'integer' ) ), array( 'public' => false ), 'gravityforms' );
$GLOBALS['wpai_test']['registered_abilities'] = array();
$gf_hidden_registrar = new Registrar( $environment, $settings, $permissions );
$gf_hidden_registrar->register_abilities();
wpai_assert( ! isset( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/gravity-forms-read'] ), 'MCP-hidden native Gravity Forms Ability still suppresses the GFAPI fallback.' );
$hidden_status = call_user_func( $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/integration-status']['execute_callback'] );
wpai_assert( 'unavailable' === $hidden_status['gravity_forms']['mode'], 'MCP-hidden Gravity Forms native surface is not misreported as an active Bridge API fallback.' );
unset( $GLOBALS['wpai_test']['abilities']['gravityforms/forms-get'] );
wpai_assert( true === $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/classic-navigation-mutate']['meta']['annotations']['destructive'], 'Mixed classic-navigation mutation is conservatively marked destructive because remove_item is permanent.' );
$site_ability = $GLOBALS['wpai_test']['registered_abilities']['wp-ai-bridge/site-context'];
wpai_assert( true === call_user_func( $site_ability['permission_callback'] ), 'Site context honors Site Read plus WordPress read capability.' );
$site_context = call_user_func( $site_ability['execute_callback'] );
wpai_assert( 'core/get-site-info' === $site_context['reuse']['site_info'], 'Site context advertises compatible Core site-info reuse.' );
wpai_assert( 'core/get-user-info' === $site_context['reuse']['user_info'], 'Site context advertises compatible Core user-info reuse.' );
wpai_assert( 'core/get-environment-info' === $site_context['reuse']['environment_info'], 'Site context advertises compatible Core environment-info reuse.' );
wpai_assert( 'Twenty Twenty-Six' === $site_context['theme']['name'], 'Site context is theme-neutral and reports a non-Astra block theme.' );
wpai_assert( true === $site_context['theme']['is_block_theme'], 'Site context reports block-theme capability.' );
wpai_assert( 'book' === $site_context['post_types'][0]['name'], 'Generic site inspection discovers a plugin-provided editable post type.' );
wpai_assert( true === $site_context['post_types'][0]['supports_editor'], 'Generic post-type discovery reports editor support.' );
wpai_assert( 'genre' === $site_context['taxonomies'][0]['name'], 'Generic site inspection discovers a plugin-provided taxonomy.' );
wpai_assert( 'acme/acme.php' === $site_context['plugins'][0]['file'], 'Site context reports the installed provider plugin.' );
wpai_assert( true === $site_context['plugins'][0]['active'], 'Site context reports provider activation state.' );
$site_catalog_names = array_map(
	static function ( $item ) {
		return $item['name'];
	},
	$site_context['external_abilities']
);
wpai_assert( in_array( 'acme/site-builder-info', $site_catalog_names, true ), 'Site context exposes a third-party Ability hint without a hardcoded Acme integration.' );

wpai_assert( ! array_key_exists( 'content_read', $site_context['reuse'] ), 'Site context does not advertise speculative content Ability identifiers.' );

$GLOBALS['wpai_test']['options'][ Settings::OPTION_NAME ][ Settings::GROUP_SITE_READ ] = 0;
wpai_assert( false === call_user_func( $site_ability['permission_callback'] ), 'Disabled Site Read group denies site-context.' );

wpai_test_reset_state();
$log = new Mutation_Log();
for ( $i = 0; $i < 55; ++$i ) {
	$log->record( 'wp-ai-bridge/test-' . $i, 'post', $i, true, '' );
}
$entries = $log->recent( 100 );
wpai_assert( 50 === count( $entries ), 'Mutation log is bounded to 50 records.' );
wpai_assert(
	array( 'timestamp', 'user_id', 'ability', 'target_type', 'target_id', 'success', 'error_code' ) === array_keys( $entries[0] ),
	'Mutation log stores only bounded metadata fields.'
);

$log->record( str_repeat( 'ability-', 40 ), str_repeat( 'target_', 20 ), 1, false, str_repeat( 'error_', 40 ) );
$bounded_entry = $log->recent( 1 )[0];
wpai_assert( strlen( $bounded_entry['ability'] ) <= 160, 'Mutation log bounds the ability field length.' );
wpai_assert( strlen( $bounded_entry['target_type'] ) <= 64, 'Mutation log bounds the target type field length.' );
wpai_assert( strlen( $bounded_entry['error_code'] ) <= \WP_AI_Bridge\Support\Error_Details::MAX_CODE, 'Mutation log bounds the error code field length.' );

wpai_test_reset_state();
$page = new Settings_Page( $environment, $settings );
$page->register_menu();
wpai_assert( 'manage_options' === $GLOBALS['wpai_test']['menu_pages'][ Settings_Page::PAGE_SLUG ]['capability'], 'Top-level WP AI Bridge admin area requires manage_options.' );
wpai_assert( 'Dashboard' === $GLOBALS['submenu'][ Settings_Page::PAGE_SLUG ][0][0], 'Top-level parent route is presented as Dashboard in the submenu.' );
foreach ( array( Settings_Page::DOCUMENTS_SLUG, Settings_Page::TASKS_SLUG, Settings_Page::ACTIVITY_SLUG, Settings_Page::SETTINGS_SLUG ) as $submenu_slug ) {
	wpai_assert( isset( $GLOBALS['wpai_test']['submenu_pages'][ Settings_Page::PAGE_SLUG ][ $submenu_slug ] ), 'Required WP AI Bridge submenu is registered: ' . $submenu_slug );
	wpai_assert( 'manage_options' === $GLOBALS['wpai_test']['submenu_pages'][ Settings_Page::PAGE_SLUG ][ $submenu_slug ]['capability'], 'WP AI Bridge submenu requires manage_options: ' . $submenu_slug );
}
foreach ( array( "wp-native-builder", "wp-native-builder-documents", "wp-native-builder-tasks", "wp-native-builder-activity", "wp-native-builder-settings" ) as $legacy_slug ) {
	wpai_assert( empty( $GLOBALS["wpai_test"]["submenu_pages"][ '' ][ $legacy_slug ] ), "Legacy WP Native Builder admin bookmark alias is not registered: " . $legacy_slug );
}
ob_start();
$page->render_settings();
$html = ob_get_clean();
// Assert the rendered submission boundary and associated controls, independently
// of how sections are implemented or which native option owns each budget.
$dom = new DOMDocument();
$old_xml_errors = libxml_use_internal_errors( true );
$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
libxml_clear_errors();
libxml_use_internal_errors( $old_xml_errors );
$xpath = new DOMXPath( $dom );
$form = '//form[@id="wpai-settings-form"]';
wpai_assert( 1 === $xpath->query( $form . '[@method="post" and @action="' . admin_url( 'admin.php?page=' . Settings_Page::SETTINGS_SLUG ) . '"]' )->length, 'Settings share one same-screen POST form.' );
wpai_assert( 1 === $xpath->query( $form . '//input[@name="_wpnonce"]' )->length &&
	1 === $xpath->query( $form . '//input[@name="action" and @value="' . Settings_Save::ACTION . '"]' )->length, 'The unified settings submission has one nonce and the explicit global Save action.' );
$snapshot = ( new Settings_Save( $settings ) )->snapshot();
foreach ( array( 'expected_revision' => 'revision', 'blog_id' => 'blog_id', 'network_id' => 'network_id', 'user_id' => 'user_id' ) as $field => $key ) {
	wpai_assert( 1 === $xpath->query( $form . '//input[@type="hidden" and @name="' . $field . '" and @value="' . $snapshot[ $key ] . '"]' )->length, 'Unified Save is bound to the current settings context: ' . $field );
}
wpai_assert( 1 === $xpath->query( $form . '/input[last()][@name="form_complete" and @value="1"]' )->length, 'A final completeness sentinel protects settings POST truncation.' );
wpai_assert( 1 === $xpath->query( '//button[@id="wpai-settings-save" and @type="submit" and @form="wpai-settings-form"]' )->length, 'The global Save control submits the complete settings form.' );
wpai_assert( 0 === $xpath->query( '//form[contains(@action,"options.php")]' )->length &&
	array() === $GLOBALS['wpai_test']['settings_fields'], 'The screen does not split Save across old options.php group forms.' );
foreach ( array( Payload_Settings::RESPONSE_KEY, Payload_Settings::WINDOW_KEY, Payload_Settings::DOCUMENT_KEY, Payload_Settings::NOTES_KEY, Payload_Settings::INLINE_FILE_KEY, Payload_Settings::INLINE_MEDIA_KEY ) as $key ) {
	$controls = $xpath->query( $form . '//input[@name="' . Payload_Settings::OPTION_NAME . '[' . $key . ']"]' );
	wpai_assert( 1 === $controls->length, 'Each payload budget has its own native option field: ' . $key );
	$id = $controls->length ? $controls->item( 0 )->getAttribute( 'id' ) : '';
	$labels = $xpath->query( $form . '//label[@for="' . $id . '"]' );
	wpai_assert( '' !== $id && 1 === $labels->length && '' !== trim( $labels->item( 0 )->textContent ), 'Each payload budget has an explicitly associated visible label: ' . $key );
}
wpai_assert( 4 === $xpath->query( '//form' )->length &&
	0 === $xpath->query( $form . '//input[@name="action" and (@value="wpai_workspace_export" or @value="wpai_workspace_clear")]' )->length, 'Workspace operations have separate forms and cannot be submitted by Save changes.' );
wpai_assert( 1 === $xpath->query( '//form[not(@id="wpai-settings-form")]//input[@name="action" and @value="wpai_workspace_export"]' )->length, 'Settings page exposes explicit separate Workspace export.' );
wpai_assert( 1 === $xpath->query( '//form[.//input[@name="action" and @value="wpai_workspace_clear"]]//input[@name="confirm_clear" and @value="clear" and @required]' )->length, 'Workspace clear remains a separate action requiring explicit confirmation.' );

$GLOBALS['wpai_test']['capabilities']['manage_options'] = false;
try {
	$page->render_settings();
	wpai_assert( false, 'Settings page must deny users without manage_options.' );
} catch ( RuntimeException $exception ) {
	wpai_assert( true, 'Settings page denies users without manage_options.' );
}

if ( 0 !== $failures ) {
	fwrite( STDERR, "\n{$failures} failure(s), {$tests} assertion(s).\n" );
	exit( 1 );
}

echo "PASS: {$tests} assertions.\n";
