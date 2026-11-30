# WP AI Bridge

[![Latest release](https://img.shields.io/github/v/release/AChWorks/wp-ai-bridge)](https://github.com/AChWorks/wp-ai-bridge/releases/latest)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-blue.svg)](./LICENSE)

**Connect compatible AI assistants and approved integrations to your WordPress site, on your terms.** WP AI Bridge lets authorized clients discover and perform supported WordPress administration through native WordPress permissions and access groups controlled by the site administrator.

The plugin is free and self-hosted. A direct **ChatGPT** connection is tested; a separate Gateway is optional. Other compatible clients and services can use approved connections where their authentication and transport actually interoperate. **Not every administrator operation or future service workflow is available yet.**

High-trust administration is explicitly delegated. The Bridge uses native WordPress and provider contracts rather than a second site builder. See [advanced administration](./docs/ADMINISTRATION.md) and [security](./docs/SECURITY.md) before enabling sensitive operations.

## Requirements

- **WordPress 6.9 or newer**.
- The separate official [WordPress MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin, installed and active before activating WP AI Bridge. Integration tests cover Adapter 0.6.1, 0.7.0, 0.7.1 and 0.7.2.
- HTTPS and a publicly reachable WordPress REST API for direct ChatGPT access.
- A WordPress account with the capabilities needed for the operations you authorize.

## Install

1. Download the official **`wp-ai-bridge.zip`** from the [latest stable GitHub Release](https://github.com/AChWorks/wp-ai-bridge/releases/latest). **Do not download “Source code (zip)”; it is not the installable plugin package.**
2. In WordPress open **Plugins → Add Plugin → Upload Plugin**, select the ZIP and install it.
3. Install and activate the official **MCP Adapter**, then activate **WP AI Bridge**. WordPress identifies a missing or inactive Adapter as a required dependency on the Plugins screen.
4. Visit **WP AI Bridge → Settings** to review the connection details and access groups.

Upgrading? Back up your site and database first and ensure the official MCP Adapter is installed and active, then use WordPress's normal **Replace current with uploaded** flow, without uninstalling the old plugin. Existing canonical settings, OAuth identity and private Workspace are intended to remain intact; verify them after upgrading.

For legacy v0.3.0 installations with Workspace data, complete the one-time v0.4.0 migration first. See the [installation and upgrade guide](./docs/INSTALLATION.md).

## Connect ChatGPT directly

Your site's settings screen displays the actual MCP endpoint, in this form:

```text
https://YOUR-SITE.example/wp-json/wp-ai-bridge/v1/mcp
```

In a ChatGPT workspace with Developer Mode enabled:

1. Open **Workspace settings → Apps** and create a custom App.
2. Enter your WordPress MCP endpoint and select OAuth authentication.
3. Scan Tools, sign in to WordPress, then review and approve the consent screen.
4. Back in WordPress, enable only the access groups needed for your intended work.

OAuth consent does **not** automatically enable Bridge write privileges or grant missing WordPress capabilities. Another compatible OAuth client must have its own administrator-approved identity; it cannot borrow ChatGPT's connection. See [approved OAuth clients](./docs/OAUTH-CLIENTS.md) and [connection troubleshooting](./docs/TROUBLESHOOTING.md).

## What you can do

The actual operations available depend on your site's WordPress/plugins/themes, the connected user's WordPress authority and the Bridge access groups you enable.

- **Content:** read and manage supported posts, pages, custom post types, revisions, Gutenberg blocks, taxonomies and navigation; duplicate ordinary native content as an independent draft.
- **Native design:** manage Additional CSS, Site Editor templates and parts, Global Styles, registered patterns and managed pattern sync state through WordPress-native contracts. Discover and invalidate supported object-cache scopes; page, asset, host and CDN cache operations remain provider-specific.
- **Media:** inspect and manage the Media Library; upload files and import media from approved public HTTP(S) URLs.
- **Site administration:** manage supported settings, comments, user operations, registered Core/provider Abilities, and eligible registered REST operations under the applicable extra permissions.
- **Database and configuration:** inspect installation/plugin tables, read exact values, execute typed row/schema changes, and use separately enabled native-account SQL. Native options, current-theme modifications, transients and compatible registered Customizer settings retain their own WordPress/provider lifecycle.
- **Files, logs and scheduling:** read or change files under approved roots, tail authorized file logs and manage supported Core/Action Scheduler events through native contracts.
- **Backup and recovery:** capture approved database objects and installation files under declared quiescence, then verify an isolated restore into an approved empty schema and nonserved directory. Live activation is separate.
- **Extensions:** manage supported plugins, themes and managed snippets. Explicit additional grants enable approved external package installation or installed plugin/theme source read/edit/recovery.
- **Project continuity:** keep private Workspace documents and tasks inside WordPress, with project references, compact resume, guarded editing and archival.
- **Supported data transfer:** exchange bounded text and file content through authenticated private-transfer workflows, user-confirmed one-use browser links and native Media/WXR operations, where the client/hosting transport supports them.
- **Optional providers:** reuse applicable Abilities/APIs from installed integrations such as Astra, Code Snippets and Gravity Forms.

File exchange depends on the actual client and transport. The Bridge supports verified byte-window transfers and user-confirmed browser handoff; neither guarantees native AI attachment ingestion. See [file exchange and client compatibility](./docs/LARGE-PAYLOADS.md#consumer-and-connector-boundary).

## Permissions you control

Open **WP AI Bridge → Settings**. **Only Site Read is enabled by default.** OAuth consent never enables write permissions or overrides WordPress capabilities. Use the [settings guide](./docs/USER-GUIDE.md#dashboard-and-settings) and [access-group reference](./docs/SECURITY.md#access-groups) to choose grants.

Database, credentials, code, files, scheduler and backup operations have additional explicit delegation and hosting prerequisites. Configure approved filesystem roots and restore schemas under **Files & backups**. Native-account SQL requires separate hosting opt-in and can reach every resource available to the database account. External Packages, Source Editing and executable filesystem changes are not sandboxes. See [advanced administration](./docs/ADMINISTRATION.md) and [database administration](./docs/DATABASE-ADMINISTRATION.md).

## Updates from GitHub

Active versions from v0.6.8 can discover official stable GitHub Releases through WordPress's native update interface. Versions from v0.7.4 can retry a failed download via the verified official REST asset endpoint; this is not a guaranteed CDN bypass. Older or inactive installations may need a manual official ZIP replacement. WordPress Core manages installation and optional auto-updates; the Bridge does not enable them automatically.

Use the [installation/update guide](./docs/INSTALLATION.md#github-release-updates-in-the-wordpress-dashboard-v068-and-later) for exact upgrade steps and recovery. GitHub Releases is the maintained distribution channel; WordPress.org listing is not claimed.

## Help and documentation

- [Installation, updates and connection](./docs/INSTALLATION.md)
- [Using the WordPress Workspace](./docs/USER-GUIDE.md)
- [Supported operations and permissions](./docs/ABILITIES.md)
- [Authentication and approved clients](./docs/OAUTH-CLIENTS.md)
- [Large text, media and file exchange](./docs/LARGE-PAYLOADS.md)
- [Advanced administration: database, settings, files, logs, scheduling and backup](./docs/ADMINISTRATION.md)
- [Provider integrations and reuse](./docs/INTEGRATIONS.md)
- [External plugin/theme packages](./docs/EXTERNAL-PACKAGES.md)
- [Security and privacy](./docs/SECURITY.md)
- [Troubleshooting](./docs/TROUBLESHOOTING.md)
- [Release history](./CHANGELOG.md)

**For maintainers:** Start with the [canonical product specification](./MASTER-SPEC.md), [architecture](./docs/ARCHITECTURE.md) and [development/testing guide](./docs/DEVELOPMENT.md). Recover unfinished acceptance from [GitHub Issues](https://github.com/AChWorks/wp-ai-bridge/issues), candidate changes from [Pull Requests](https://github.com/AChWorks/wp-ai-bridge/pulls) and shipped artifacts from [Releases](https://github.com/AChWorks/wp-ai-bridge/releases). A merged source PR is not proof of a live-site installation; an Owner-parked Issue is not permission to start development.

**License:** GPL-2.0-or-later — [LICENSE](./LICENSE) · **Author:** [ACh](https://ach.li)
