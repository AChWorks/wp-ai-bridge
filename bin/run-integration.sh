#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
source "$root/bin/ci-official-mcp-adapter.sh"
compose_file="$root/tests/integration/compose.yml"
wordpress_tag="${1:-6.9-php8.4-apache}"
safe_tag="$(printf '%s' "$wordpress_tag" | tr -c 'A-Za-z0-9' '-')"
export WORDPRESS_TAG="$wordpress_tag"
export COMPOSE_PROJECT_NAME="wpai-integration-${safe_tag}-$$"

export COMPOSE_FILE="$compose_file:$root/tests/integration/compose-completion-private.yml"
source "$root/bin/issue199-completion-runtime.sh"
wpai199c_prepare_node_images
compose=(docker compose)
wpai199c_validate_node_mounts
bash "$root/bin/build-zip.sh"
cleanup() {
    "${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
}
trap cleanup EXIT

"${compose[@]}" up -d db wordpress

# The official image copies WordPress into the named volume on first boot.
# wp-load.php alone may exist before the Core tree finishes extracting.
# Require bootstrap, Core upgrade API and generated config before WP-CLI.
for attempt in $(seq 1 45); do
    if "${compose[@]}" exec -T wordpress sh -c '
        test -s /var/www/html/wp-load.php &&
        test -s /var/www/html/wp-settings.php &&
        test -s /var/www/html/wp-includes/version.php &&
        test -s /var/www/html/wp-admin/includes/upgrade.php &&
        test -s /var/www/html/wp-config.php
    '; then
        break
    fi
    if [[ "$attempt" == "45" ]]; then
        echo "ERROR: WordPress Core files and configuration were not initialized." >&2
        exit 1
    fi
    sleep 2
done

"${compose[@]}" cp "$root/build/wp-ai-bridge.zip" wordpress:/var/www/html/wp-ai-bridge.zip

wp=("${compose[@]}" run --rm cli)
"${wp[@]}" core install \
    --url=https://localhost \
    --title='WP Native Builder Bridge Integration' \
    --admin_user=admin \
    --admin_password='integration-only-password' \
    --admin_email=admin@example.invalid \
    --skip-email \
    --allow-root
mcp_adapter_url="${MCP_ADAPTER_URL:-https://github.com/WordPress/mcp-adapter/releases/download/v0.6.1/mcp-adapter.zip}"
mcp_adapter_url="$(wpai_ci_mcp_adapter_package "$mcp_adapter_url")"
"${wp[@]}" plugin install "$mcp_adapter_url" --activate --allow-root
"${wp[@]}" plugin install /var/www/html/wp-ai-bridge.zip --activate --allow-root
"${compose[@]}" exec -T wordpress rm -f /var/www/html/wp-ai-bridge.zip

# Integration-only tests/fixtures are copied beside the installed release package after activation.
# They are deliberately absent from the distributable ZIP itself.
tar --mode='u+rwX,go+rX' -C "$root" -cf - tests \
    | "${compose[@]}" exec -T wordpress tar -xf - -C /var/www/html/wp-content/plugins/wp-ai-bridge

actual_wp="$("${wp[@]}" core version --allow-root | tail -n 1)"
actual_php="$("${wp[@]}" eval 'echo PHP_VERSION;' --allow-root | tail -n 1)"
actual_adapter="$("${wp[@]}" plugin get mcp-adapter --field=version --allow-root | tail -n 1)"
if [[ -n "${MCP_ADAPTER_EXPECTED_VERSION:-}" && "$actual_adapter" != "$MCP_ADAPTER_EXPECTED_VERSION" ]]; then
    echo "ERROR: Installed MCP Adapter ${actual_adapter} does not match expected ${MCP_ADAPTER_EXPECTED_VERSION}." >&2
    exit 1
fi
echo "Integration baseline: WordPress ${actual_wp}; PHP ${actual_php}; MCP Adapter ${actual_adapter}; image ${wordpress_tag}"

# Bare wp-load.php reproduces authenticated MCP/REST bootstrap rather than
# WP-CLI's preloaded wp-admin/includes helpers; no production site is touched.
for core_test in plugin_version php_version theme_version wordpress_version plugin_theme_auto_updates; do
    echo "== issue186 fresh bare WordPress bootstrap / ${core_test} =="
    "${compose[@]}" exec -T -e "WPAI186_TEST=${core_test}" wordpress php -r '
    require "/var/www/html/wp-load.php";
    wp_set_current_user( 1 );
    require "/var/www/html/wp-content/plugins/wp-ai-bridge/tests/integration/issue186-site-health-admin-dependencies-smoke.php";
    '
done

for test in \
    foundation-smoke.php \
    issue199-database-smoke.php \
    issue199-database-mcp-smoke.php \
    issue213-database-input-contract-smoke.php \
    issue199-native-options-smoke.php \
    issue199-native-options-mcp-smoke.php \
    issue199-native-option-write-smoke.php \
    issue199-native-option-write-mcp-smoke.php \
    issue199-database-write-smoke.php \
    issue199-database-write-staging-smoke.php \
    issue199-database-write-mcp-smoke.php \
    issue199-numeric-columns-smoke.php \
    issue39-media-import-smoke.php \
    issue34-post-meta-security-smoke.php \
    issue36-term-meta-security-smoke.php \
    issue36-primary-identity-smoke.php \
    issue42-ability-catalog-smoke.php \
    issue81-core-ability-parity-smoke.php \
    issue110-site-context-smoke.php \
    issue99-extension-authorization-smoke.php \
    issue130-141-diagnostics-smoke.php \
    issue140-site-health-smoke.php \
    issue138-native-cron-smoke.php \
    issue138-native-cron-mutation-smoke.php \
    issue138-cron-native-writer-race-smoke.php \
    issue138-targeted-run-now-smoke.php \
    issue138-targeted-alias-idempotency-smoke.php \
    issue139-wxr-discovery-smoke.php \
    issue139-native-wxr-export-smoke.php \
    issue139-wxr-staged-stream-smoke.php \
    issue139-wxr-budget-rejection-smoke.php \
    issue139-wxr-import-preflight-smoke.php \
    issue139-private-mcp-wxr-smoke.php \
    issue119-registered-rest-smoke.php \
    issue119-native-execution-smoke.php \
    issue147-rest-input-smoke.php \
    issue44-native-ability-delegation-smoke.php \
    issue46-source-editing-smoke.php \
    issue214-large-source-inventory-smoke.php \
    issue147-operation-content-smoke.php \
    issue147-source-transfer-mcp-smoke.php \
    issue3-content-block-smoke.php \
    issue100-bounded-content-smoke.php \
    issue105-bounded-revisions-smoke.php \
    issue3-safety-regressions.php \
    issue3-provider-smoke.php \
    issue4-core-admin-smoke.php \
    issue5-hardening-smoke.php \
    issue6-http-transport-smoke.php \
    issue6-direct-oauth-smoke.php \
    issue6-direct-oauth-negative-smoke.php \
    issue6-direct-mcp-tools-smoke.php \
    issue225-cache-smoke.php \
    issue225-patterns-smoke.php \
    issue225-additional-css-smoke.php \
    issue225-site-design-smoke.php \
    issue225-native-design-write-smoke.php \
    issue225-duplicate-smoke.php \
    issue225-handoff-auth-smoke.php \
    issue6-i18n-smoke.php \
    issue134-payload-settings-smoke.php \
    issue134-direct-mcp-bytes-smoke.php \
    issue134-public-session-smoke.php \
    issue134-private-staging-smoke.php \
    issue165-diagnostics-smoke.php \
    issue126-128-workspace-smoke.php \
    issue126-exact-delete-smoke.php \
    issue128-native-creates-smoke.php \
    issue147-operation-capacity-smoke.php \
    issue8-workspace-smoke.php
do
    echo "== ${test} =="
    if [[ "$test" == "issue42-ability-catalog-smoke.php" ]]; then
        "${compose[@]}" exec -T wordpress mkdir -p /var/www/html/wp-content/mu-plugins
        "${compose[@]}" cp "$root/tests/fixtures/ability-catalog-contract.php" wordpress:/var/www/html/wp-content/mu-plugins/wpai-catalog-contract.php
    fi
    if [[ "$test" == "issue44-native-ability-delegation-smoke.php" ]]; then
        "${compose[@]}" exec -T wordpress mkdir -p /var/www/html/wp-content/mu-plugins
        "${compose[@]}" cp "$root/tests/fixtures/issue44-native-provider.php" wordpress:/var/www/html/wp-content/mu-plugins/wpai-issue44-native-provider.php
    fi
    if [[ "$test" == "issue147-operation-content-smoke.php" ]]; then
        # A real subsequent request must bootstrap the native WP Ability
        # registry after saving the administrator's new size policy.
        "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue147-operation-content-setup.php --user=1 --allow-root
    fi
    "${wp[@]}" eval-file "wp-content/plugins/wp-ai-bridge/tests/integration/${test}" --user=1 --allow-root
    if [[ "$test" == "issue213-database-input-contract-smoke.php" ]]; then
        # Schema registration happens during WordPress bootstrap.
        "${wp[@]}" eval 'update_option("wp_ai_bridge_payload_limits", array("response_kib" => 64), false);' --user=1 --allow-root
        "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue213-database-input-contract-smoke.php --user=1 --allow-root
        "${wp[@]}" eval 'delete_option("wp_ai_bridge_payload_limits");' --user=1 --allow-root
    fi
    if [[ "$test" == "issue110-site-context-smoke.php" ]]; then
        "${compose[@]}" exec -T wordpress rm -f /var/www/html/wp-content/mu-plugins/wpai-catalog-contract.php
    fi
    if [[ "$test" == "issue44-native-ability-delegation-smoke.php" ]]; then
        "${compose[@]}" exec -T wordpress rm -f /var/www/html/wp-content/mu-plugins/wpai-issue44-native-provider.php
    fi
done

# Modern request-only wire support is native to these official Adapter versions.
# All earlier lanes retain the existing legacy MCP tests above.
case "${MCP_ADAPTER_EXPECTED_VERSION:-}" in
    0.7.1|0.7.2)
        echo '== Issue #225 modern and legacy native MCP parity =='
        "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue225-modern-mcp-smoke.php --user=1 --allow-root
        ;;
esac

# Run the official WordPress Importer semantic roundtrip in one representative
# isolated lane. The importer is a separate native plugin, not a Bridge-owned
# PHP/XML import engine, and is intentionally excluded from the shipped ZIP.
if [[ "$wordpress_tag" == '6.9-php8.4-apache' && "${MCP_ADAPTER_EXPECTED_VERSION:-}" == '0.7.0' ]]; then
    echo '== Issue #139 native WXR/official WordPress Importer roundtrip =='
    "${wp[@]}" plugin install wordpress-importer --version="${WPAI_IMPORTER_VERSION:-0.9.6}" --activate --allow-root
    "${wp[@]}" config set WP_LOAD_IMPORTERS true --raw --allow-root >/dev/null
    "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue139-native-import-roundtrip-smoke.php --user=1 --allow-root
    "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue139-wxr-native-plan-smoke.php --user=1 --allow-root
    "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue139-native-mcp-import-execute-smoke.php --user=1 --allow-root
    "${wp[@]}" config delete WP_LOAD_IMPORTERS --allow-root >/dev/null
fi

# Exercise the Workspace 200-item ceiling and unexpected corruption in one
# representative lane, instead of repeating 200 writes in all four lanes.
if [[ "$wordpress_tag" == '6.9-php8.4-apache' && "${MCP_ADAPTER_EXPECTED_VERSION:-}" == '0.7.0' ]]; then
    # #153 R2: enforce 96MiB from the CLI process entrypoint.
    # The fixture verifies effective limit and logs workload/peak memory.
    echo '== #153 deterministic external PHP 96MiB Workspace integration =='
    # WP-CLI's Runner unconditionally sets memory_limit=-1 AFTER WordPress
    # bootstrap, defeating even php -d and WP_MAX_MEMORY_LIMIT=96M.
    # Execute only this test fixture with actual wp-load.php in a fresh PHP
    # process. Do not run the fixture through WP-CLI or relax its 96MiB gate.
    # Both WordPress ceilings are bounded for the disposable test installation.
    "${wp[@]}" config set WP_MEMORY_LIMIT 96M --allow-root
    "${wp[@]}" config set WP_MAX_MEMORY_LIMIT 96M --allow-root
    "${compose[@]}" run --rm --entrypoint php -e WPAI153_MEMORY_CEILING=96M cli \
        -d memory_limit=96M -r '
            if (ini_get("memory_limit") !== "96M") {
                fwrite(STDERR, "WPAI153_MEMORY_ERROR: entrypoint PHP limit is not 96M.\n");
                exit(1);
            }
            echo "WPAI153_MEMORY_ENTRY effective=" . ini_get("memory_limit") . "\n";
            $_SERVER["HTTP_HOST"] = "localhost";
            $_SERVER["SERVER_NAME"] = "localhost";
            require "/var/www/html/wp-load.php";
            // WP-CLI normally preloads admin helpers; a direct, memory-bound
            // bootstrap must supply both Core settings_fields() (plugin.php)
            // and submit_button() (template.php) without the full admin stack.
            require_once ABSPATH . "wp-admin/includes/plugin.php";
            require_once ABSPATH . "wp-admin/includes/template.php";
            if (!function_exists("submit_button") || !function_exists("settings_fields")) {
                fwrite(STDERR, "WPAI153_MEMORY_ERROR: native Settings UI helpers unavailable.\n");
                exit(1);
            }
            if (!function_exists("wp_set_current_user") || !get_user_by("id", 1)) {
                fwrite(STDERR, "WPAI153_MEMORY_ERROR: isolated WordPress admin identity is missing.\n");
                exit(1);
            }
            wp_set_current_user(1);
            require "/var/www/html/wp-content/plugins/wp-ai-bridge/tests/integration/issue126-quotas-corruption-smoke.php";
        '
    "${wp[@]}" config delete WP_MAX_MEMORY_LIMIT --allow-root
    "${wp[@]}" config delete WP_MEMORY_LIMIT --allow-root
    echo '== #153 typed receipt isolation against real MariaDB and native creates =='
    "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue153-mixed-receipts-smoke.php --user=1 --allow-root
    # Distinct-identity 2047/2048 and 199/200 cross-process capacities plus
    # true PHP process death, once on a representative native MariaDB lane.
    # The broader four-lane suite still covers ordinary Core/Adapter behavior.
    bash "$root/bin/run-issue128-capacity-race.sh"
    bash "$root/bin/run-issue126-quota-race.sh"
    bash "$root/bin/run-issue128-crash.sh"
fi

# Two independent PHP workers race for one native database claim.
# Runs against the already bootstrapped disposable WordPress/MariaDB stack.
bash "$root/bin/run-issue128-atomic-race.sh"

echo "== Issue #46 web-user direct filesystem denial =="
wp_web=("${compose[@]}" run --rm --user 33:33 -e WP_CLI_CACHE_DIR=/tmp/wp-cli-cache cli)
"${wp_web[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue46-filesystem-denial-smoke.php --user=1

echo "== Issue #46 deployment policy constants =="
"${wp[@]}" config set DISALLOW_FILE_EDIT true --raw --allow-root >/dev/null
"${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue46-policy-smoke.php --user=1 --allow-root
"${wp[@]}" config delete DISALLOW_FILE_EDIT --allow-root >/dev/null
"${wp[@]}" config set DISALLOW_FILE_MODS true --raw --allow-root >/dev/null
"${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue46-policy-smoke.php --user=1 --allow-root
"${wp[@]}" config delete DISALLOW_FILE_MODS --allow-root >/dev/null

# Pretty routing is needed only for the public .well-known OAuth discovery smoke.
# Configure it after the site-settings regression has completed so the HTTP fixture
# cannot change the baseline that Issue #4 intentionally verifies/restores.
"${wp[@]}" rewrite structure '/%postname%/' --hard --allow-root >/dev/null
http_binding="$("${compose[@]}" port wordpress 80 | tail -n 1)"
http_port="${http_binding##*:}"
if [[ ! "$http_port" =~ ^[1-9][0-9]*$ ]]; then
    echo "ERROR: Could not resolve the isolated WordPress HTTP port." >&2
    exit 1
fi
WPAI_HTTP_BASE_URL="http://127.0.0.1:${http_port}" \
WPAI_PUBLIC_ORIGIN='https://localhost' \
bash "$root/bin/run-direct-http-smoke.sh"

"${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue4-code-snippets-smoke.php --user=1 --allow-root
"${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue4-astra-reuse-smoke.php --user=1 --allow-root

bash "$root/bin/run-mcp-stdio-smoke.sh"

# Preserve every positive Core Customizer assertion before optional themes whose
# registration dependencies require an earlier admin/preview bootstrap.
wpai199c_bootstrap false mariadb
wpai199c_eval issue199-native-configuration-smoke.php
wpai199c_eval issue199-completion-mcp-smoke.php

if [[ "${RUN_OPTIONAL_PROVIDERS:-0}" == "1" ]]; then
    echo "== Code Snippets 3.9.6 provider integration =="
    "${wp[@]}" plugin install code-snippets --version=3.9.6 --activate --allow-root
    "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue4-code-snippets-smoke.php --user=1 --allow-root
    "${wp[@]}" plugin deactivate code-snippets --allow-root >/dev/null
    "${wp[@]}" plugin delete code-snippets --allow-root >/dev/null

    echo "== Code Snippets 3.10.2 provider integration =="
    "${wp[@]}" plugin install code-snippets --version=3.10.2 --activate --allow-root
    "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue4-code-snippets-smoke.php --user=1 --allow-root

    echo "== Astra 4.13.11 native Ability integration =="
    "${wp[@]}" theme install astra --version=4.13.11 --activate --allow-root
    "${wp[@]}" eval 'Astra_API_Init::update_admin_settings_option("enable_abilities", true);' --allow-root
    "${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue4-astra-reuse-smoke.php --user=1 --allow-root
    wpai199c_eval issue199-customizer-prerequisite-smoke.php
    wpai199c_eval issue207-adaptive-customizer-smoke.php

    echo "== GFAPI transport contract fixture =="
    "${compose[@]}" exec -T wordpress mkdir -p /var/www/html/wp-content/mu-plugins
    "${compose[@]}" exec -T wordpress cp /var/www/html/wp-content/plugins/wp-ai-bridge/tests/fixtures/gravity-forms-contract.php /var/www/html/wp-content/mu-plugins/wpai-gravity-forms-contract.php
    for capability in \
        gravityforms_create_form \
        gravityforms_edit_forms \
        gravityforms_delete_forms
    do
        "${wp[@]}" user add-cap 1 "$capability" --allow-root >/dev/null
    done
    bash "$root/bin/run-mcp-provider-smoke.sh"
fi

echo "== Issue #119 registered REST capacity: small, synthetic provider-heavy, exact 4096/4097 ceiling =="
"${wp[@]}" eval-file wp-content/plugins/wp-ai-bridge/tests/integration/issue119-rest-capacity-smoke.php --user=1 --allow-root

# Only one existing WordPress 6.9 / official Adapter 0.7.0 job pays for
# the candidate-specific #134 published-lease and private fallback proof.
# Its own disposable Docker project/volumes are isolated from this suite.
if [[ "$wordpress_tag" == '6.9-php8.4-apache' && "${MCP_ADAPTER_EXPECTED_VERSION:-}" == '0.7.0' ]]; then
    echo '== #134 portable private temp, v0.6.5 upgrade, safe native consumers =='
    bash "$root/bin/run-issue134-private-portability.sh" "$wordpress_tag"
fi

# Scheduler completion coverage also runs with optional providers before lifecycle preservation.
wpai199c_eval issue199-native-schedulers-smoke.php
if [[ "${RUN_OPTIONAL_PROVIDERS:-0}" == '1' ]]; then
    for as_version in 3.9.3 4.2.0; do
        wpai199c_install_as "$as_version"
        wpai199c_eval issue199-native-schedulers-smoke.php
    done
fi
if [[ "$wordpress_tag" == 'php8.4-apache' && "${MCP_ADAPTER_EXPECTED_VERSION:-}" == '0.7.1' ]]; then
    wpai199c_external_https
    wpai199c_eval issue199-backup-smoke.php
    wpai199c_eval issue199-completion-derived-bootstrap-smoke.php
fi
wpai199c_remove_provider

echo "== Workspace deactivation/uninstall preservation =="
"${wp[@]}" eval '
$store = new WP_AI_Bridge\Workspace\Store();
$doc = $store->create_document(array("key" => "lifecycle-fixture", "title" => "Lifecycle fixture", "content" => "Preserve across deactivate/uninstall."));
$task = $store->create_task(array("title" => "Lifecycle fixture task", "progress" => "in_progress", "review" => "not_required", "delivery" => "not_applicable"));
if (is_wp_error($doc) || is_wp_error($task)) { exit(1); }
update_option("wpai_integration_workspace_preserve_ids", array("document_id" => (int) $doc["id"], "document_hash" => $doc["state_hash"], "task_id" => (int) $task["id"], "task_hash" => $task["state_hash"]), false);
' --user=1 --allow-root >/dev/null
"${wp[@]}" plugin deactivate wp-ai-bridge --allow-root >/dev/null
if ! "${wp[@]}" eval '
$fixture = get_option("wpai_integration_workspace_preserve_ids", array());
foreach (array("document_id", "task_id") as $key) {
    $id = isset($fixture[$key]) ? (int) $fixture[$key] : 0;
    if ($id < 1 || ! get_post($id) || "" === (string) get_post_meta($id, "_wpai_workspace_state", true)) { exit(1); }
}
' --allow-root >/dev/null; then
    echo "ERROR: Workspace data did not survive plugin deactivation." >&2
    exit 1
fi
"${wp[@]}" plugin activate wp-ai-bridge --allow-root >/dev/null
if ! "${wp[@]}" eval '
$fixture = get_option("wpai_integration_workspace_preserve_ids", array());
$store = new WP_AI_Bridge\Workspace\Store();
$doc = $store->get_document((int) ($fixture["document_id"] ?? 0));
$task = $store->get_task((int) ($fixture["task_id"] ?? 0));
if (is_wp_error($doc) || is_wp_error($task) || ! hash_equals((string) $fixture["document_hash"], (string) $doc["state_hash"]) || ! hash_equals((string) $fixture["task_hash"], (string) $task["state_hash"])) { exit(1); }
' --user=1 --allow-root >/dev/null; then
    echo "ERROR: Workspace state identity changed across plugin deactivation/reactivation." >&2
    exit 1
fi
echo "Workspace deactivation preservation: PASS"

echo "== release uninstall cleanup =="
"${wp[@]}" option update wp_ai_bridge_settings '{"site_read":1}' --format=json --allow-root >/dev/null
"${wp[@]}" option update wp_ai_bridge_recent_actions '[{"ability":"fixture"}]' --format=json --allow-root >/dev/null
"${wp[@]}" eval '
$dir = WP_PLUGIN_DIR . "/wpai-uninstall-recovery-fixture";
wp_mkdir_p($dir);
$path = $dir . "/wpai-uninstall-recovery-fixture.php";
$preimage = "<?php\n/* Plugin Name: WPNB Uninstall Recovery Fixture */\nfunction wpai_uninstall_recovery_fixture_value() { return 'preimage'; }\n";
$candidate = str_replace("'preimage'", "'candidate'", $preimage);
file_put_contents($path, $candidate);
chmod($path, 0666);
wp_clean_plugins_cache(true);
$token = wp_generate_uuid4();
$record = array(
    "version" => 1,
    "token" => $token,
    "kind" => "plugin",
    "extension" => "wpai-uninstall-recovery-fixture/wpai-uninstall-recovery-fixture.php",
    "file" => "wpai-uninstall-recovery-fixture.php",
    "canonical_root" => realpath($dir),
    "canonical_path" => realpath($path),
    "preimage_sha256" => hash("sha256", $preimage),
    "candidate_sha256" => hash("sha256", $candidate),
    "preimage" => $preimage,
    "created_gmt" => gmdate("c"),
);
update_option("wp_ai_bridge_source_recovery", $record, false);
update_option("wpai_integration_source_recovery_fixture", array(
    "token" => $token,
    "path" => $path,
    "preimage" => $preimage,
    "candidate" => $candidate,
    "candidate_sha256" => $record["candidate_sha256"],
), false);
' --allow-root >/dev/null
"${wp[@]}" option update wp_ai_bridge_source_lock 'fixture-lock' --allow-root >/dev/null
"${wp[@]}" option update wp_ai_bridge_oauth_instance '0123456789abcdef0123456789abcdef' --allow-root >/dev/null
# Earlier direct-OAuth smoke coverage may have already populated these fixed caches.
# Reset them so this uninstall fixture always creates fresh disposable state instead
# of treating WordPress's "unchanged value" false return as a setup failure.
"${wp[@]}" transient delete wpai_oauth_chatgpt_cimd_ok --allow-root >/dev/null 2>&1 || true
"${wp[@]}" transient delete wpai_oauth_chatgpt_jwks --allow-root >/dev/null 2>&1 || true
"${wp[@]}" transient delete wpai_oauth_chatgpt_jwks_refresh --allow-root >/dev/null 2>&1 || true
"${wp[@]}" transient set wpai_oauth_chatgpt_cimd_ok 1 900 --allow-root >/dev/null
"${wp[@]}" transient set wpai_oauth_chatgpt_jwks '[{"kid":"fixture"}]' 900 --allow-root >/dev/null
"${wp[@]}" transient set wpai_oauth_chatgpt_jwks_refresh 1 60 --allow-root >/dev/null
"${wp[@]}" option update wpai_oauth_assertion_0123456789abcdef0123456789abcdef01234567 "$(date +%s)" --allow-root >/dev/null
"${wp[@]}" cron event schedule wpai_oauth_cleanup_client_assertion '+10 minutes' --allow-root >/dev/null
"${wp[@]}" plugin uninstall wp-ai-bridge --deactivate --allow-root >/dev/null
if "${wp[@]}" option get wp_ai_bridge_settings --allow-root >/dev/null 2>&1; then
    echo "ERROR: settings option survived plugin uninstall." >&2
    exit 1
fi
if "${wp[@]}" option get wp_ai_bridge_recent_actions --allow-root >/dev/null 2>&1; then
    echo "ERROR: mutation-log option survived plugin uninstall." >&2
    exit 1
fi
if ! "${wp[@]}" eval '
$record = get_option("wp_ai_bridge_source_recovery", false);
$fixture = get_option("wpai_integration_source_recovery_fixture", array());
if (!is_array($record) || !is_array($fixture) || empty($record["token"]) || !hash_equals((string) $fixture["token"], (string) $record["token"]) || !hash_equals((string) $fixture["candidate_sha256"], (string) $record["candidate_sha256"]) || (string) $fixture["candidate"] !== file_get_contents((string) $fixture["path"])) { exit(1); }
' --allow-root >/dev/null; then
    echo "ERROR: unresolved source recovery ownership did not survive plugin uninstall." >&2
    exit 1
fi
if "${wp[@]}" option get wp_ai_bridge_source_lock --allow-root >/dev/null 2>&1; then
    echo "ERROR: source editing lock survived plugin uninstall." >&2
    exit 1
fi
if "${wp[@]}" option get wp_ai_bridge_oauth_instance --allow-root >/dev/null 2>&1; then
    echo "ERROR: OAuth installation identity survived plugin uninstall." >&2
    exit 1
fi
if ! "${wp[@]}" eval 'if ( false !== get_transient("wpai_oauth_chatgpt_cimd_ok") ) { exit(1); }' --allow-root >/dev/null; then
    echo "ERROR: OAuth client-metadata cache survived plugin uninstall." >&2
    exit 1
fi
if ! "${wp[@]}" eval 'if ( false !== get_transient("wpai_oauth_chatgpt_jwks") ) { exit(1); }' --allow-root >/dev/null; then
    echo "ERROR: OAuth JWKS cache survived plugin uninstall." >&2
    exit 1
fi
if ! "${wp[@]}" eval 'if ( false !== get_transient("wpai_oauth_chatgpt_jwks_refresh") ) { exit(1); }' --allow-root >/dev/null; then
    echo "ERROR: OAuth JWKS refresh cooldown survived plugin uninstall." >&2
    exit 1
fi
if "${wp[@]}" option get wpai_oauth_assertion_0123456789abcdef0123456789abcdef01234567 --allow-root >/dev/null 2>&1; then
    echo "ERROR: OAuth client-assertion replay claim survived plugin uninstall." >&2
    exit 1
fi
if "${wp[@]}" cron event list --hook=wpai_oauth_cleanup_client_assertion --field=hook --allow-root 2>/dev/null | grep -Fxq wpai_oauth_cleanup_client_assertion; then
    echo "ERROR: OAuth client-assertion cleanup event survived plugin uninstall." >&2
    exit 1
fi
if "${wp[@]}" plugin is-installed wp-ai-bridge --allow-root >/dev/null 2>&1; then
    echo "ERROR: plugin files survived WP-CLI uninstall." >&2
    exit 1
fi
if ! "${wp[@]}" eval '
$fixture = get_option("wpai_integration_workspace_preserve_ids", array());
$pairs = array("document_id" => "document_hash", "task_id" => "task_hash");
foreach ($pairs as $id_key => $hash_key) {
    $id = isset($fixture[$id_key]) ? (int) $fixture[$id_key] : 0;
    $json = $id > 0 ? (string) get_post_meta($id, "_wpai_workspace_state", true) : "";
    if ($id < 1 || ! get_post($id) || "" === $json || ! hash_equals((string) ($fixture[$hash_key] ?? ""), hash("sha256", $json))) { exit(1); }
}
' --allow-root >/dev/null; then
    echo "ERROR: Workspace data did not survive plugin uninstall." >&2
    exit 1
fi

# Reinstall the exact validated package and prove the preserved pending recovery record remains usable.
"${compose[@]}" cp "$root/build/wp-ai-bridge.zip" wordpress:/var/www/html/wp-ai-bridge.zip
"${wp[@]}" plugin install /var/www/html/wp-ai-bridge.zip --activate --allow-root >/dev/null
"${compose[@]}" exec -T wordpress rm -f /var/www/html/wp-ai-bridge.zip
if ! "${wp[@]}" eval '
$settings = new WP_AI_Bridge\Support\Settings();
$enabled = $settings->defaults();
$enabled[WP_AI_Bridge\Support\Settings::GROUP_CODE_EXTENSIONS] = 1;
$enabled[WP_AI_Bridge\Support\Settings::GROUP_SOURCE_EDITING] = 1;
update_option(WP_AI_Bridge\Support\Settings::OPTION_NAME, $enabled, false);
$fixture = get_option("wpai_integration_source_recovery_fixture", array());
$recover = wp_get_ability("wp-ai-bridge/source-file-recover");
$result = $recover instanceof WP_Ability ? $recover->execute(array("candidate_sha256" => (string) ($fixture["candidate_sha256"] ?? ""))) : new WP_Error("missing_recovery_ability");
if (is_wp_error($result) || empty($result["recovered"]) || (string) ($fixture["preimage"] ?? "") !== file_get_contents((string) ($fixture["path"] ?? "")) || false !== get_option(WP_AI_Bridge\Abilities\Source_Editing_Abilities::RECOVERY_OPTION, false)) { exit(1); }
' --user=1 --allow-root >/dev/null; then
    echo "ERROR: preserved source recovery ownership was not usable after reinstall." >&2
    exit 1
fi
"${wp[@]}" eval '
$fixture = get_option("wpai_integration_source_recovery_fixture", array());
$path = (string) ($fixture["path"] ?? "");
if ("" !== $path) { @unlink($path); @rmdir(dirname($path)); }
delete_option("wpai_integration_source_recovery_fixture");
' --allow-root >/dev/null
# Isolated WordPress configuration setup must run after the other feature tests.
# This config belongs only to a disposable Docker volume, never a hosted site.
if [[ "$wordpress_tag" == '6.9-php8.4-apache' && "${MCP_ADAPTER_EXPECTED_VERSION:-}" == '0.7.0' ]]; then
    echo '== Issue #209 disposable WordPress config setup =='
    "${compose[@]}" exec -T wordpress mkdir -p /var/www/html/wp-content/plugins/wp-ai-bridge/tests/integration
    for file in issue209-native-sql-config-smoke.php issue209-unsupported-config-smoke.php issue209-prepare-disposable-config.php; do
        "${compose[@]}" cp "$root/tests/integration/$file" "wordpress:/var/www/html/wp-content/plugins/wp-ai-bridge/tests/integration/$file"
    done

    # First prove fail-closed behavior for the *actual* Docker wp-config:
    # the official template contains an inactive optional eval() branch.
    unsupported="$("${compose[@]}" exec -T --user www-data wordpress php -r '
        require "/var/www/html/wp-load.php";
        wp_set_current_user(1);
        require "/var/www/html/wp-content/plugins/wp-ai-bridge/tests/integration/issue209-unsupported-config-smoke.php";
    ')"
    printf '%s\n' "$unsupported"
    if ! grep -Fxq 'WPAI209_UNSUPPORTED=1' <<< "$unsupported"; then
        echo 'ERROR: Issue #209 must refuse the dynamic Docker configuration without changing it.' >&2
        exit 1
    fi

    # Keep production handling of eval() and explicit false unchanged.
    # Reconcile only an inactive Docker extension and the previous Issue #199
    # test-owned false definition inside this verified disposable volume.
    case "${COMPOSE_PROJECT_NAME:-}" in
        wpai-integration-*) ;;
        *) echo 'ERROR: Issue #209 requires an owned disposable Compose project.' >&2; exit 1 ;;
    esac
    prepared="$("${compose[@]}" exec -T -e WPAI209_DISPOSABLE_TEST=1 -e "WPAI209_COMPOSE_PROJECT=$COMPOSE_PROJECT_NAME" wordpress php /var/www/html/wp-content/plugins/wp-ai-bridge/tests/integration/issue209-prepare-disposable-config.php)"
    printf '%s\n' "$prepared"
    if ! grep -Fxq 'WPAI209_FIXTURE_READY=1' <<< "$prepared" ||
        ! grep -Fxq 'WPAI209_FALSE_REMOVED=1' <<< "$prepared"; then
        echo 'ERROR: Issue #209 disposable WordPress static config and test-owned false policy were not reconciled.' >&2
        exit 1
    fi
    "${compose[@]}" exec -T wordpress sh -ec '
        chown www-data:www-data /var/www/html /var/www/html/wp-config.php
        chmod 0755 /var/www/html
        chmod 0640 /var/www/html/wp-config.php
    '
    result="$("${compose[@]}" exec -T --user www-data wordpress php -r '
        require "/var/www/html/wp-load.php";
        wp_set_current_user(1);
        require "/var/www/html/wp-content/plugins/wp-ai-bridge/tests/integration/issue209-native-sql-config-smoke.php";
    ')"
    printf '%s\n' "$result"
    if ! grep -Fxq 'WPAI209_FALLBACK=1' <<< "$result" || ! grep -Fxq 'WPAI209_WRITTEN=1' <<< "$result"; then
        echo 'ERROR: Issue #209 requires both denied/fallback and successful automatic WordPress publication.' >&2
        exit 1
    fi
    "${compose[@]}" exec -T --user www-data wordpress php -r '
        require "/var/www/html/wp-load.php";
        if (!defined("WP_AI_BRIDGE_ALLOW_NATIVE_ACCOUNT_SQL") || true !== WP_AI_BRIDGE_ALLOW_NATIVE_ACCOUNT_SQL) {
            fwrite(STDERR, "Fresh WordPress bootstrap did not activate Issue 209 policy.\n");
            exit(1);
        }
        echo "PASS: #209 new WordPress request confirms boolean true.\n";
    '
fi
"${wp[@]}" plugin uninstall wp-ai-bridge --deactivate --allow-root >/dev/null
if "${wp[@]}" plugin is-installed wp-ai-bridge --allow-root >/dev/null 2>&1; then
    echo "ERROR: plugin files survived final post-recovery uninstall." >&2
    exit 1
fi
echo "Source recovery uninstall/reinstall preservation: PASS"
"${wp[@]}" eval '
$fixture = get_option("wpai_integration_workspace_preserve_ids", array());
foreach (array("document_id", "task_id") as $key) {
    $id = isset($fixture[$key]) ? (int) $fixture[$key] : 0;
    if ($id > 0) { wp_delete_post($id, true); }
}
delete_option("wpai_integration_workspace_preserve_ids");
' --allow-root >/dev/null
echo "Workspace uninstall preservation: PASS"
echo "Release uninstall cleanup: PASS"

echo "PASS: Docker integration suite for ${wordpress_tag}."
