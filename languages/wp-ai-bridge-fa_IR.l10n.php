<?php
/**
 * Compiled Persian localization catalog.
 *
 * @package WP_AI_Bridge
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$messages = array_merge(
	require __DIR__ . '/fa_IR-parts/part-1.php',
	require __DIR__ . '/fa_IR-parts/part-2.php',
	require __DIR__ . '/fa_IR-parts/part-3.php',
	require __DIR__ . '/fa_IR-parts/part-4.php',
	require __DIR__ . '/fa_IR-parts/part-5.php',
	require __DIR__ . '/fa_IR-parts/part-6.php',
	require __DIR__ . '/fa_IR-parts/ability-catalog.php',
	require __DIR__ . '/fa_IR-parts/rest-discovery.php',
	require __DIR__ . '/fa_IR-parts/rest-invocation.php',
	require __DIR__ . '/fa_IR-parts/rest-invocation-capacity.php',
	require __DIR__ . '/fa_IR-parts/operation-content-capacity.php',
	require __DIR__ . '/fa_IR-parts/extension-authorization.php',
	require __DIR__ . '/fa_IR-parts/ai-clients.php',
	require __DIR__ . '/fa_IR-parts/large-payloads.php',
	require __DIR__ . '/fa_IR-parts/revision-windows.php',
	require __DIR__ . '/fa_IR-parts/site-context.php',
	require __DIR__ . '/fa_IR-parts/native-abilities.php',
	require __DIR__ . '/fa_IR-parts/comments.php',
	require __DIR__ . '/fa_IR-parts/media-import.php',
	require __DIR__ . '/fa_IR-parts/source-editing.php',
	require __DIR__ . '/fa_IR-parts/external-packages.php',
	require __DIR__ . '/fa_IR-parts/oauth-clients.php',
	require __DIR__ . '/fa_IR-parts/registered-settings.php',
	require __DIR__ . '/fa_IR-parts/native-options.php',
	require __DIR__ . '/fa_IR-parts/native-option-write.php',
	require __DIR__ . '/fa_IR-parts/user-comment-meta.php',
	require __DIR__ . '/fa_IR-parts/diagnostics.php',
	require __DIR__ . '/fa_IR-parts/database.php',
	require __DIR__ . '/fa_IR-parts/workspace-reliability.php',
	require __DIR__ . '/fa_IR-parts/application-passwords.php',
	require __DIR__ . '/fa_IR-parts/cron.php',
	require __DIR__ . '/fa_IR-parts/wxr.php',
	require __DIR__ . '/fa_IR-parts/payload-settings.php',
	require __DIR__ . '/fa_IR-parts/private-transfer.php',
	require __DIR__ . '/fa_IR-parts/transfer-consumers.php',
	require __DIR__ . '/fa_IR-parts/operation-receipts.php',
	require __DIR__ . '/fa_IR-parts/administration-completion.php',
	require __DIR__ . '/fa_IR-parts/unified-settings.php',
	require __DIR__ . '/fa_IR-parts/native-sql-config.php',
	require __DIR__ . '/fa_IR-parts/native-design-administration.php'
);

return array(
	'project-id-version' => 'WP AI Bridge 0.4.1',
	'language'           => 'fa_IR',
	'messages'           => $messages,
);
