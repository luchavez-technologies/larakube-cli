# Execution Plan: App Bootstrap Credentials & Cluster Capacity Fit in LaraKube Cloud

## Confirmed Design Decisions
1. **Bootstrap Credentials Architecture:** Runner (`cloud:apps:install`) captures credentials immediately after a successful non-`plex` install via `{tool}:show production --domain={$host} --context={$context} --json --no-interaction` using an isolated `BufferedOutput` (never printed to stderr/logs) → returns them in the signed callback → Cloud stores them encrypted **exclusively in Cloud's OpenBao** (never in Postgres `cloud_operations.result` or logs).
2. **Multi-Instance Isolation (CRITICAL — 2+ PocketBase copies on one server):**
   - OpenBao path MUST be keyed by **`ServerApp` ULID** (per ADR 0012, unique per `(server_id, app, host)`):
     `VaultPath::team($server->team_id, 'servers', $server->id, 'apps', $serverApp->id, 'credentials')`
   - In `CloudAppsInstallCommand`, ALWAYS pass `--domain={$host}` to `{tool}:show` and validate the JSON response is a **single object** (not a multi-instance list) whose `host === $host` before returning `credentials`.
   - On `RemoveApp`, capture `$app->credentials_vault_path` **before** `$app->delete()` and delete only that exact Vault path after the DB transaction commits.
   - On `DestroyServer`, iterate all `$server->apps()->whereNotNull('credentials_vault_path')` and delete every copy's Vault path.
   - On reinstall of one copy (`ServerApp::updateOrCreate(['server_id', 'app', 'host'])`), update/clear only that copy's `credentials_vault_path` without touching sibling copies.
   - In Cloud UI, key all reveal/forget/auto-open state by `installed.id` (ULID), never `installed.key`, and display `{app.name} — {app.host}` in the Credentials dialog header.
3. **Credential Retention & Access:** Keep **indefinitely in OpenBao** until the user clicks **Forget**, removes the app, or destroys the server. Accessible to **Team Owners/Admins** (`$user->teamRole($server->team)?->isAtLeast(TeamRole::Admin)`) **OR the user who installed the app** (`$app->installed_by === $user->id`), with every reveal and forget recorded in `audit_logs`.
4. **Capacity Guard Behavior:** Show live Fit verdicts (`fits` / `tight` / `wont_fit_now` / `never_fits` / `unknown`) with Needs-vs-Free numbers and lighter alternatives. When `wont_fit_now` or `never_fits`, display an explicit **"Install anyway (ignore capacity check)"** checkbox; only when explicitly checked does Cloud pass `--ignore-capacity` to `cloud:apps:install`.
5. **UI Scope (Full Desktop Parity):**
   - Server Overview stacked memory bar (`System` / `Platform` / `Apps` / `Free`) in `cloud/resources/js/components/server-cluster.tsx`
   - Live Fit pills, Needs-vs-Free warnings, lighter alternatives, and "Install anyway" override in both `cloud/resources/js/components/server-apps.tsx` and `cloud/resources/js/components/store-install-sheet.tsx`
   - Masked **Credentials** reveal/copy/forget panel on installed app cards in `cloud/resources/js/components/server-apps.tsx`, auto-opened right after a fresh install completes (`installing` → `installed` with `has_credentials: true`).

## Components
- **Step 0:** Archive plan to `cli/plans/active/cloud-app-credentials-and-capacity-fit.md`, resolve `DotenvCommandTest.php:279` merge issue in `cli-sync-wt/`, commit merge to `develop`, consolidate `cli/` onto `develop`, and remove/prune `cli-sync-wt/`.
- **Step 1 (CLI):** `CloudAppsInstallCommand` (`--ignore-capacity` passthrough + isolated `{tool}:show --domain=... --json` credential capture with strict single-object + host verification) & `ReleaseManifestBuilder` (`cpu_request`/`memory_request` via `ToolFootprint`).
- **Step 2 (Cloud Credentials):** `server_apps.credentials_vault_path` migration, `OperationResultHandler` vault storage/stripping/cleanup (multi-instance isolated), `ServerPolicy`, `ServerAppCredentialsController` (`reveal` + `destroy` with `Cache-Control: no-store` and `AuditLog`), routes, and `ServerController::appsPayload()`.
- **Step 3 (Cloud Capacity & Fit):** `ReleaseImporter` (`cpu_request`/`memory_request`), `AppFootprintResolver` (with YAML `ReleaseFile` fallback & `50m`/`64Mi` container floor), `ClusterInsight` (`System`/`Platform`/`Apps`/`Free` capacity breakdown), `ServerCapacityFit` + `GET /servers/{server}/fit`, `--ignore-capacity` plumbing.
- **Step 4 (Cloud Frontend):** `server-capacity-bar.tsx`, `app-fit-banner.tsx` (in `server-apps.tsx` & `store-install-sheet.tsx`), `app-credentials-panel.tsx` (keyed by `installed.id`, auto-open post-install, Reveal/Copy/Forget).
- **Step 5 (Verification):** Mandatory full `composer format`, `composer analyse`, `composer test` on both `cli/` and `cloud/`, plus `vp check`, `tsc --noEmit`, `npm run build`, and `pint --test` on `cloud/`.
