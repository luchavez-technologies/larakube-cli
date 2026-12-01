# 0045. Schema-Driven App Install Options and Storage Choices

**Status:** Accepted

## Context

Cluster Tools in the LaraKube CLI already declare every install option — selects (`--db=`), toggles (`--no-plex`, `--vpn-only`, `--proxied`, `--no-realtime`, `--no-logs`), and branding inputs (`--app-name`, `--logo-url`) — in `App\Services\Tools\ToolInitSpec`. Desktop renders its install drawer forms directly from `ToolInitSpec::fields()`.

LaraKube Cloud, however, previously hardcoded only `db: ['sqlite', 'mysql']` for WordPress in `CatalogAppSeeder`, omitted `--no-plex` and RAM-saving flags, and failed to offer SQLite for apps like n8n that already support local SQLite when Plex Commons Postgres is bypassed. Meanwhile, installed app cards stacked up to four action buttons on Cloud rather than matching Desktop's single-row footer + **Manage** slide-over drawer.

Future project deploys (such as Laravel applications choosing SQLite, MySQL, PostgreSQL, or MongoDB via Plex Commons) also need Cloud to render and validate storage/option choices from an authoritative schema rather than duplicating hard-coded option lists in Cloud's frontend and validation requests.

## Decision

1. **Publish app option schemas inside signed release manifests:** `ReleaseManifestBuilder::describe()` and `build()['manifest']` include an `options` array derived from `ToolInitSpec::fields()`, excluding CLI mechanics and deferred secret custom-env arrays. Cloud's `InstallableApps::cards()` reads `manifest['options']` from the active release, falling back to `AppInstallSchema` for older published releases until `templates:publish` runs again.
2. **Expose `db` (`postgres` vs `sqlite`) uniformly for SQLite-capable tools:** `ToolInitSpec` defines a `db` `select` option for `n8n`, `netbird`, and `ocis` (alongside `wordpress`). Choosing `--db=sqlite` maps cleanly inside each init command to its local-SQLite path (`$noPlex = true`), while `--no-plex` remains supported for CLI scripts and `hiddenFromForm()` avoids duplicate database toggles in Desktop and Cloud UIs.
3. **Whitelisted runner pass-through and option-aware capacity fit:** `CloudAppsInstallCommand` and `OperationLauncher` validate submitted options against the app's schema and forward only explicitly whitelisted flags to `tool:init`. `AppFootprintResolver` and `ServerCapacityFit` evaluate RAM/CPU headroom dynamically using selected options (`savesMemoryMb` savings and skipping Plex Commons Postgres demand when `db=sqlite` or `no_plex=true`).
4. **Reuse for future Laravel / project deploys:** Project-deploy frameworks and stacks will follow the same pattern — emitting a typed option schema (database driver, storage, access toggles) that Cloud validates and renders dynamically without per-app form duplication.

## Consequences

- Adding a new database choice or install toggle to a Cluster Tool in `ToolInitSpec` automatically propagates through `templates:publish` into Cloud's Install Drawer validation, UI, and capacity fit calculation.
- Small servers (`<= 2 GiB` allocatable RAM) can safely default `n8n`, `netbird`, and `ocis` to SQLite in Cloud, matching user expectations without provisioning Plex Commons PostgreSQL.
- Backwards compatibility is preserved: existing CLI scripts using `--no-plex` and existing signed releases without `options` continue to work without breaking canonical manifest signatures.
