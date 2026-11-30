<?php
/**
 * Real WordPress runtime smoke for the bundled Persian translation catalog.
 *
 * @package WP_AI_Bridge
 */

function wpai_issue6_i18n_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$domain        = 'wp-ai-bridge';
$language_file = dirname( WP_AI_BRIDGE_FILE ) . '/languages/wp-ai-bridge-fa_IR.l10n.php';

wpai_issue6_i18n_assert( file_exists( $language_file ), 'Bundled fa_IR runtime catalog is missing.' );

unload_textdomain( $domain );
$loaded = load_textdomain( $domain, $language_file, 'fa_IR' );
wpai_issue6_i18n_assert( true === $loaded, 'WordPress could not load the bundled fa_IR runtime catalog.' );

wpai_issue6_i18n_assert(
	'اتصال‌های کلاینت AI/MCP' === __( 'AI/MCP client connections', $domain ),
	'Persian admin connection heading did not load at runtime.'
);
wpai_issue6_i18n_assert(
	'گروه‌های دسترسی' === __( 'Access groups', $domain ),
	'Persian access-group heading did not load at runtime.'
);
wpai_issue6_i18n_assert(
	'محتوای زنده' === __( 'Live Content', $domain ),
	'Persian access-group label did not load at runtime.'
);
wpai_issue6_i18n_assert(
	'تأیید دسترسی ChatGPT' === __( 'Authorize ChatGPT', $domain ),
	'Persian OAuth consent action did not load at runtime.'
);
wpai_issue6_i18n_assert(
	'خطای احراز مجوز OAuth' === __( 'OAuth authorization error', $domain ),
	'Persian OAuth error heading did not load at runtime.'
);
wpai_issue6_i18n_assert(
	'پیشخوان' === __( 'Dashboard', $domain ),
	'Persian Workspace dashboard label did not load at runtime.'
);
wpai_issue6_i18n_assert(
	'چرخهٔ عمر داده‌های فضای کاری' === __( 'Workspace data lifecycle', $domain ),
	'Persian Workspace lifecycle label did not load at runtime.'
);
wpai_issue6_i18n_assert(
	'در حال انجام' === __( 'In progress', $domain ),
	'Persian Workspace task-state label did not load at runtime.'
);

// The native registry, not a second translated catalog, owns AI metadata.
// These two labels are intentionally also translated for human Workspace UI.
wpai_issue6_i18n_assert( 'Workspace Document' !== __( 'Workspace Document', $domain ), 'Shared human translation was removed.' );
wpai_issue6_i18n_assert( 'Workspace Task' !== __( 'Workspace Task', $domain ), 'Shared human translation was removed.' );
$contracts = array();
foreach ( wp_get_abilities() as $ability ) {
	if ( 0 !== strpos( $ability->get_name(), 'wp-ai-bridge/' ) ) {
		continue;
	}
	$name = $ability->get_name();
	$label = $ability->get_label();
	$description = $ability->get_description();
	wpai_issue6_i18n_assert( 1 === preg_match( '/^[\x20-\x7e]+$/D', $label ) && 1 === preg_match( '/^[\x20-\x7e]+$/D', $description ), 'Non-English or empty Bridge contract metadata: ' . $name );
	$contracts[ $name ] = array( $label, $description, $ability->get_input_schema(), $ability->get_output_schema() );
}
wpai_issue6_i18n_assert( 'Workspace Document' === $contracts['wp-ai-bridge/workspace-document'][0], 'Shared Workspace human string localized an Ability label.' );
wpai_issue6_i18n_assert( 'Workspace Task' === $contracts['wp-ai-bridge/workspace-task'][0], 'Shared Workspace human string localized an Ability label.' );
wpai_issue6_i18n_assert( ! empty( $contracts['wp-ai-bridge/abilities-read'] ), 'Bridge catalog absent from native registry.' );
$catalog = wp_get_ability( 'wp-ai-bridge/abilities-read' );
foreach ( array( 'wp-ai-bridge/workspace-document', 'wp-ai-bridge/filesystem-read', 'wp-ai-bridge/filesystem-write', 'wp-ai-bridge/filesystem-transfer' ) as $name ) {
	$detail = $catalog->execute( array( 'action' => 'get', 'name' => $name ) );
	wpai_issue6_i18n_assert( ! is_wp_error( $detail ) && array( $detail['items'][0]['label'], $detail['items'][0]['description'], $detail['items'][0]['input_schema'], $detail['items'][0]['output_schema'] ) === $contracts[ $name ], 'Catalog changed native English contract: ' . $name );
}
wpai_issue6_i18n_assert( count( array_unique( array_map( static fn( $name ) => $contracts[ 'wp-ai-bridge/' . $name ][1], array( 'filesystem-read', 'filesystem-write', 'filesystem-transfer' ) ) ) ) === 3, 'Filesystem descriptions do not distinguish the workflows.' );
unload_textdomain( $domain );

echo "PASS: Issue #6 bundled fa_IR human translations and locale-independent Bridge Ability contracts.\n";
