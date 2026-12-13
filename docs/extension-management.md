# WordPress plugin and theme management

Implemented in Jobayer AI Agent v0.8.0; deploy this WP plugin and the Node MCP independently.

## Supported actions

- List installed plugins/themes, versions and activation state.
- Inspect an exact WordPress.org plugin or theme slug without installing.
- Install from the official WordPress.org download host; activation is optional and OFF by default.
- Activate an already installed plugin or theme after explicit approval.
- Deactivate an installed plugin after separate approval and removal opt-in; blocks the MCP and active declared dependents.
- Delete inactive plugins/themes after separate approval and removal opt-in, with a verified encrypted file snapshot. Blocks active plugins/themes, required parents, declared dependencies, symlinks, ambiguous plugin directories, MCP connectors, and plugins with uninstall routines.
- Inspect and install approved custom plugin/theme ZIPs from trusted HTTPS download hosts, with separate opt-in and matching SHA-256. New installations only, never overwrite or activate. No updates, arbitrary download hosts, shell commands or repository code execution. Automated extension restore is not yet implemented.

## Three independent security gates

1. WordPress administrator: go to Tools → Jobayer AI Agent, select **Allow my authenticated MCP to install and activate WordPress.org plugins/themes**, and save. Disabled by default for all sites.
2. For removal, additionally select the separate removal checkbox and set JAI_ALLOW_EXTENSION_REMOVAL=true on the server. Node MCP Hostinger environment: set JAI_ALLOW_WRITES=true, JAI_ALLOW_EXTENSION_MANAGEMENT=true, and JAI_EXTENSION_ALLOWED_SITES to a comma-separated list of the exact site aliases (for example honored-khaki-swallow-85-hostingersite-com). No site aliases means all installation and activation actions are blocked.
3. Each call requires exact site alias, type (plugin/theme), official directory slug, and confirmed=true after explicit user approval. Activating a theme changes the site appearance, so should be separately approved.

The Agent verifies HMAC signatures and request nonce replay protection. Extension operations verify site opt-in, reject multisite installations, and respect WordPress file modification policy. Installation uses WordPress core Plugin_Upgrader and Theme_Upgrader. Plugin and theme activation uses the native WordPress APIs. Extensions may affect site security, functionality and appearance; back up staging or production before enabling the feature.

## Signed REST endpoints

All requests are signed POST to /wp-json/jobayer-ai/v1/<route>:

- extensions/list: empty JSON body. Returns installed plugins/themes and site opt-in status.
- extensions/inspect: JSON type=plugin, slug=woocommerce. Returns WordPress.org metadata (read-only).
- extensions/install: JSON type=plugin, slug=woocommerce, activate=false, confirmed=true.
- extensions/activate: JSON type=plugin, slug=woocommerce, confirmed=true.
- extensions/deactivate: JSON slug=woocommerce, confirmed=true.
- extensions/delete: JSON type=theme, slug=astra, confirmed=true. Only inactive, non-required themes or plugins are eligible.
- extensions/zip/inspect: JSON type, slug, source_url. Returns SHA-256 and archive details without installing.
- extensions/zip/install: JSON type, slug, source_url, expected_sha256, confirmed=true. Installs a new inactive extension.

## Custom package workflow

Enable the independent custom ZIP checkbox in Tools → Jobayer AI Agent. The MCP server also needs JAI_ALLOW_CUSTOM_EXTENSION_ZIPS=true and an exact JAI_EXTENSION_ZIP_ALLOWED_HOSTS list, in addition to its usual write flag and site allowlist. Use only package sources controlled or trusted by the site owner. Preview a package first, review its source code independently, then approve its exact checksum and destination. Install downloads again and verifies the same SHA-256. Activate separately only after approval.

ZIP constraints: 20 MiB compressed, 64 MiB expanded, 16 MiB per file, 4,000 entries, one exact slug-named root directory. Only conservative ASCII paths; hidden files, unsafe paths, case collisions, symlinks, special files, encrypted entries and server config files are refused. Archive integrity, WordPress plugin/theme headers and PHP tokenizer checks are required. Child themes need an installed parent. Packages are fetched over HTTPS with WordPress safe HTTP APIs and no redirects; direct filesystem mode is required for installation. Existing destinations and protected connector directories are refused.

Archive and tokenizer checks do not detect malicious code or all PHP runtime failures. Only trusted packages should be approved. Do not retry ambiguous requests automatically; check installed state. No upload into the Media Library or automatic activation. Temporary files are removed after inspection/installation.

## Removal boundaries

Deletion requires direct WordPress filesystem access and a successful encrypted backup readback before core deletion. Backup limit: 16 MiB raw content and 4,000 entries. Larger packages, symlinked paths, and plugins with uninstall routines are refused. Deactivation saves an activation-state snapshot, not plugin files or data. Neither snapshot covers the database or third-party hook effects. Automated restoration is planned separately; take a full site backup before removal. WordPress declared dependencies and theme inheritance are checked; undocumented third-party dependencies cannot be guaranteed. Avoid simultaneous admin changes; verify website health and inventory after each operation. Never retry uncertain writes automatically.

The official-directory theme equivalent uses type=theme with a WordPress.org theme slug such as astra. Custom sources are only accepted by the dedicated ZIP routes. Site opt-in and MCP site allowlist are required for writes.

## Deployment and release

After merging, the existing GitHub Actions release workflow publishes a versioned jobayer-ai-agent.zip on v0.8.0. The installed Agent v0.7.0 should offer an update from GitHub under WordPress Plugins (allow for its update cache). Upgrade the Agent through the WordPress dashboard and verify Tools → Jobayer AI Agent has the new opt-in setting. Separately deploy the Node MCP branch, configure its environment flags, and refresh the ChatGPT MCP tool list.

If WordPress.org is unavailable or Hostinger filesystem permissions prevent installation, the tool reports a failure. A request timeout may mean the install completed: first run extensions/list before retrying. Never automatically retry an ambiguous extension installation.

## WooCommerce staging

For the staging alias honored-khaki-swallow-85-hostingersite-com, list installed extensions, inspect the official woocommerce slug, then install/activate ONLY after specific approval. Verify the site reports a WooCommerce version in a subsequent site_info request. Payment, shipping and catalog setup are separate operations.
