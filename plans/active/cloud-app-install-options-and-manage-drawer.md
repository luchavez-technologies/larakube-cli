# Execution Plan: Desktop-Parity App Install & Manage Drawers + Schema-Driven DB/Install Options

## Goal Description
1. Reorganize installed app card actions in LaraKube Cloud to match LaraKube Desktop: keep card footers to a single clean row (**Credentials** + **Manage**) and move **Reinstall**, **Deploy another**, **Remove** (with Purge data), and instance details into a right-side **Manage** drawer.
2. Replace the narrow centered install modal with a right-side Desktop-parity **Install Drawer** featuring a smart **Host Picker** (subdomain + managed domain dropdown + ExternalDNS Auto-Sync callout + custom full domain toggle).
3. Make per-app install options (including SQLite vs PostgreSQL/MySQL storage choices for `n8n`, `netbird`, `ocis`, `wordpress`, plus RAM-saving toggles on `supabase`/`grafana`, `proxied`, `vpn-only`, and safe branding fields) **schema-driven from the CLI's `ToolInitSpec`**, published inside signed release manifests (`options`), validated on install, mapped to whitelisted flags in `cloud:apps:install` / `OperationLauncher`, and wired into live option-aware Capacity Fit evaluation (`n8n` on SQLite drops the Postgres requirement and flips `wont_fit_now` → `fits` on tight servers).

## Architecture
- **Step 0:** Archive this plan and add ADR 0045 (`0045-schema-driven-app-install-options.md`), documenting how catalog apps publish `ToolInitSpec`-derived schemas and how future project deploys (Laravel apps choosing SQLite/MySQL/Postgres/MongoDB via Plex) reuse the same signed schema pattern.
- **Step 1 (CLI):**
  - Extend `InitOption` (`savesMemoryMb`, `hiddenFromForm`) and `ToolInitSpec` (`db` select with `sqlite`/`postgres` on `N8N`, `NETBIRD`, `OCIS` with legacy `--no-plex` hidden from form; `savesMemoryMb` hints on `GRAFANA`/`SUPABASE`).
  - Update `N8nInitCommand`, `NetBirdInitCommand`, and `OcisInitCommand` so `--db=sqlite` sets `$noPlex = true` alongside `--no-plex`.
  - Publish filtered `options` schema in `ReleaseManifestBuilder::describe()` / `build()['manifest']`.
  - Extend `CloudAppsInstallCommand` with the safe option flags and spec-checked forwarding.
- **Step 2 (Cloud Backend):**
  - `ReleaseImporter`: preserve optional `'options'` cleanly without breaking older signed manifests.
  - `AppInstallSchema`: read `manifest['options']` from published release or fall back to built-in `ToolInitSpec`-matched schemas (including `small_server_default: 'sqlite'` for `n8n`/`netbird`/`ocis`).
  - `InstallServerAppRequest`, `ServerAppController`, `OperationLauncher`: validate & forward whitelisted options cleanly.
  - `AppFootprintResolver`, `ServerCapacityFit`, `ServerClusterController::fit()`: option-aware fit subtracting `savesMemoryMb` and crediting/debiting Plex Postgres when `--db=sqlite` / `--no-plex` is selected.
- **Step 3 (Cloud Frontend):**
  - `host-picker.tsx`, `app-install-drawer.tsx`, `manage-app-drawer.tsx`, updated `server-apps.tsx`, `app-fit-banner.tsx`, and `store-install-sheet.tsx`.
- **Step 4 (Verification):**
  - Full `composer format`, `composer analyse`, `composer test` on `cli/`, plus `vp check`, `tsc --noEmit`, `vp build`, Pint, PHPStan, and full `composer test` on `cloud/`.
