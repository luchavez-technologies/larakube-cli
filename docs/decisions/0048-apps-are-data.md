# 0048. Apps are data

**Status:** Accepted

## Context

LaraKube previously built `TemplateStore`, release verification (`ReleaseVerifier`, `CanonicalJson`, `TrustedKeys`), and `ReleaseManifestBuilder` so app templates could be published to LaraKube Cloud as signed releases (ADR 0045, ADR 0046). However, every app still lived inside the CLI as PHP and Blade:

- a `ClusterTool` enum case (referenced across dozens of commands and tests);
- a vendor class under `app/Vendors/` or `app/Tools/` implementing up to 48 contracts (`HasImages`, `HasCommonsDatabases`, `HasOidcWiring`, `HasSmtpWiring`, etc.);
- a per-app folder under `app/Commands/<App>/` (`:init`, `:show`, `:logs`, `:remove`, plus extra commands);
- Blade files under `resources/views/k8s/<slug>/` (which `TemplateStore::ensureFor()` prefers over downloads whenever present);
- hardcoded lists in `CloudAppsInstallCommand::APPS` and Cloud's install pipeline.

Moving only Blade files to Cloud could never eliminate CLI releases or runner rebuilds for new apps or image bumps.

## Decision

1. **One data-only release format, zero PHP hooks.** Official and community app releases contain `app.yaml` plus static Kubernetes `manifests/*.yaml` using a restricted `${...}` placeholder syntax (no Blade, no PHP execution, no arbitrary conditionals or loops). Apps requiring procedural bootstrap that the engine does not yet generalize remain **built-in** in PHP on an explicit short list.
2. **The LaraKube CLI is the engine, not the catalog.** The engine owns database/Redis/bucket provisioning, secret generation and OpenBao sync, SMTP/OIDC/VPN/ForwardAuth wiring, health waits, pause/resume/update/backup/remove, and ADR 0047 guest namespace isolation (`GuestSpace`). Adding an engine capability makes it available to all data apps declaratively.
3. **Platform components stay in the CLI.** `plex`, `openbao`, and `external-dns` are cluster infrastructure and remain PHP in the CLI (removed from `config('templates.downloadable')`). Cloud still triggers `plex` and `openbao` installs on demand.
4. **Moving an app deletes its CLI footprint.** When an app becomes a data release published from LaraKube Cloud, its `ClusterTool` case, vendor class/enum, `ToolInitSpec` entry, `:init`/`:show`/`:logs`/`:remove` commands, Blade folder, and `CloudAppsInstallCommand::APPS` entry are deleted in one breaking release under ADR 0025 (`feat(apps)!:`), replaced by generic `app:install` / `tool:init`, `app:update` / `tool:update`, `app:remove` / `tool:remove`, `tool:show`, `tool:logs`, `mail:wire` / `sso:wire` / `vpn:wire`, and `backup:run` / `backup:restore`.
5. **Cloud's catalog decides what can be installed.** `CloudAppsInstallCommand::APPS` is retired; `cloud:apps:install` delegates data slugs to `app:install --release=<version> --inputs-file=<path>`, while Cloud renders forms from the release's `inputs` (extending ADR 0045).
6. **Installed apps run without Cloud (lean registry + per-instance spec ConfigMap).** `app:install` writes a lean entry (`slug`, `instance`, `host`, `version`, `namespace`, `source: data`, `spec_configmap: "${name}-app-spec"`) to `larakube-tools-registry` (`larakube-shared`) while persisting the verified `app.yaml`, signature metadata, and applied resource ref list in `${name}-app-spec` inside `${namespace}` (zero secrets stored). This avoids Kubernetes' 1 MiB Secret limit, reduces registry write contention, and lets `tool:list`, `tool:show`, `tool:pause`, `tool:resume`, `tool:update`, `tool:outdated`, `tool:remove`, `tool:logs`, and backups operate when Cloud is unreachable.
7. **Zero-drift live adoption and safe resource pruning.** Data releases generate the exact same namespace, Deployment, Service, Secret, Secret key, PVC, Ingress host, and Commons tenant names as the prior Blade templates (`ToolInstance` / ADR 0021 conventions) and reuse existing Secrets (`reuse_existing: true`) so `app:update` adopts live installs with zero migration scripts. Deleting any app's PHP/Blade code requires a passing **Golden Adoption Diff Test** in Pest (for both default and `--domain=` instances) asserting identical `kind`, `metadata.name`, `metadata.namespace`, `spec.selector.matchLabels` (immutable in Kubernetes), PVC names, Secret names/keys, OpenBao secret key names, and Commons DB/Redis/S3 bucket names. On `app:update`, diffing old vs new resource refs in `${name}-app-spec` prunes removed stateless resources (`Deployment`, `StatefulSet`, `Service`, `Ingress`, `ConfigMap`, `Job`) while **hard-blocking** automatic pruning of `PersistentVolumeClaim` and `Secret`.
8. **Official apps live in LaraKube Cloud's database.** An official app starts as `cloud/database/data/apps/<slug>/app.yaml` plus `manifests/*.yaml`. Cloud's deploy seeder (`OfficialPilotReleasesSeeder`) validates it with the same rules as `larakube app:validate`, signs it with the active OpenBao key and publishes it. New versions and new apps are then authored in Cloud Admin. There is no separate `larakube-apps` repository: it was planned, then replaced by this, so app changes ship with a Cloud deploy and never need a LaraKube CLI release or a runner rebuild.
9. **Strict manifest safety rules.** `AppSchema` and `ManifestRenderer` reject un-digested images (requiring `@sha256:...` or resolving digests on publish), `hostPath`, `hostNetwork`, `hostPID`, `privileged: true`, `ClusterRole`/`ClusterRoleBinding`, hard-coded non-`${namespace}` namespaces, literal Secret data, and non-allowlisted Kubernetes Kinds, unless an official app declares an explicit `exceptions:` rationale (disallowed for community releases).
10. **Provider-agnostic OIDC (`zitadel` or `external`) and pre-boot required OIDC.** `app:install` and `sso:wire` accept either cluster Zitadel (auto-registered via API) or an external OIDC provider (Okta, Auth0, Keycloak, Authentik, Google Workspace, etc.) via `--inputs-file` or Cloud/Desktop forms using OIDC discovery (`/.well-known/openid-configuration`) plus `client_id` and `client_secret` (with optional manual endpoint overrides; secrets never travel as CLI flags, and runner Jobs mount `--inputs-file` from a short-lived Secret/`tmpfs`, never log it, and delete it on completion). Apps that cannot start without OIDC (such as `outline`) declare `wiring.oidc.required: true` so the engine creates `${name}-oidc` before applying manifests, allowing `outline` to move to data instead of staying built-in PHP. Every OIDC app declares `wiring.oidc.redirect_path` so Cloud, Desktop, and CLI display the computed Callback/Redirect URI (`https://<host><redirect_path>`) with a copy action above credential inputs.
11. **Three-layer environment contract and mandatory per-app env audit.** Every data app enforces strict Kubernetes env precedence:
    1. `${name}-defaults` ConfigMap (`envFrom` #1): tunable app defaults declared in `app.yaml` (`settings` / `env`), lowest precedence.
    2. `${name}-custom` ConfigMap + `${name}-custom` Secret (`envFrom` #2–3): arbitrary user overrides and extra env vars/secrets via `tool:env:set`, Cloud/Desktop UI, or `--env`/`--env-secret` at install (Secrets mirrored to OpenBao), always overriding Layer 1.
    3. Inline `env:` / `secretKeyRef`: strictly LaraKube-managed invariants (DB/Redis/S3 connections, `URL`/`PORT`, app master secrets, wired `smtp`/`oidc` refs) updated cleanly by LaraKube commands, highest precedence.
    Every app migration must audit its env vars into Layer 1 vs Layer 3 so user overrides are never silently shadowed by inline `env:`.
12. **Engine-generated Ingress, strategic-merge fragments, frozen JSON contracts, and local authoring.** The engine generates `Ingress` resources directly from `hosts:` + `vpn_only` + `proxied` + `aliasHosts` + `forward_auth`, and `ManifestRenderer` supports `patch: true` strategic-merge fragments so conditional variants never duplicate whole Deployments. Contract tests freeze `tool:list --json`, `tool:show --json`, `tool:env --json`, and `tool:catalog --json` for Desktop (`ToolCatalog`) and Cloud (`InstallableApps`). `app:install --path=./apps/<slug>` and `app:validate ./apps/<slug>` support local authoring without Cloud signing, and Cloud/CLI custom-env classification uses the single ADR 0042 classifier.
13. **Provider-abstracted backing services (`commons` or `external`).** `requires.<service>.source` (`commons`) is only a default; each installed instance records active `bindings.<service>` inside `${name}-app-spec` (`source: commons` or `source: external` with host, port, database, user, `ssl_mode`, and `${name}-external-<service>` Secret synced to OpenBao). Data manifests must use engine-resolved `${requires.<service>.*}` placeholders (including `ssl_mode`, `ssl_enabled`, and `url`) and never hardcode `.svc.cluster.local` Plex hostnames or `PGSSLMODE=disable`, so any app can graduate from Plex Commons to AWS RDS, DO Managed Postgres, Neon, ElastiCache, or R2/S3 with zero manifest changes. When `bindings.<service>.source == external`, `app:remove` NEVER drops an external database/bucket, `backup:run` respects managed external databases, and `secrets:wire` only configures Commons rotation when `source == commons`.

## Consequences

- Adding an official app or bumping an app image tag becomes a Cloud release (a folder in `cloud/database/data/apps/` or a release authored in Cloud Admin) — zero CLI code, zero CLI `./build`, and zero runner rebuild.
- `GuestSpace` guest namespace isolation (ADR 0047), shared-server trial pause/resume, and per-app declarative backup all operate uniformly through `InstalledApp` and `app.yaml`.
- Per-app `:init`/`:show`/`:logs`/`:remove` removal bumps the CLI's pre-v1 minor version when apps graduate out of the CLI; operational runtime commands (e.g., `pocketbase:backup`, `dashboard:trust`) remain in PHP.
- Any OIDC-capable app works with external enterprise IdPs (Okta, Auth0, Keycloak, Authentik, Google Workspace) out of the box, and operators can safely inject or override arbitrary app config and secrets via `${name}-custom` without colliding with LaraKube-managed wiring.

## Amendment: Commons resources for data apps

`app:install` and `app:update` create what `requires.*` with `source: commons` declares. Rendering placeholders alone created nothing.

1. **Every data app gets its own resource and its own login for each Commons service,** never a shared or admin credential.
   - The database, its login, the Redis login and tenant: `<slug>_<instance>` (`AppSpec::commonsTenant()`).
   - The bucket: `<slug>-storage-<instance>` (`AppSpec::commonsBucket()`).
   - The database rule is the one the built-in commands use, so a data install adopts a built-in install's database.
2. **One handler per kind of Commons service** (`App\Apps\Commons\CommonsHandler`): database (`DatabaseLogins`, ADR 0052), Redis (`RedisLogins`) and S3 (`StorageLogins`). Each one:
   - creates the resource and the login;
   - delivers the login to the app's own `<name>-<kind>` Secret;
   - proves it works, or stops the install with the failed step and its fix.

   `CommonsAllocator` only picks the Commons service and calls the handler. A new kind is one handler.
3. **Apps list the database engines they support** (`requires.database.engines`); install takes the caller's pick, else the first engine the Commons offers. SQLite needs no Commons.
4. **Older keys keep working.** Signed releases can't change, so `requires.postgres` / `mysql` / `mariadb` still deliver `db-password` into the credentials Secret, and `cluster.has_<key>` still guards optional services. New packages read `${requires.<key>.credentials_secret}`.
5. **A data app's Redis login names its pods by label,** because data apps share `larakube-shared`. Valkey's shared login goes off only when those pods read their login, so an older package that still connects without one keeps working.
6. **Bindings the caller passes win,** so Cloud can point an install at existing data or an external provider. A service whose `source` changes on `app:update` starts from the new binding alone.
7. **Remove keeps the data** (ADR 0024).
