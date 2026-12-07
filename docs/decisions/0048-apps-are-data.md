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
4. **Moving an app deletes its CLI footprint.** When an app moves to `larakube-apps` and is published to Cloud, its `ClusterTool` case, vendor class/enum, `ToolInitSpec` entry, `:init`/`:show`/`:logs`/`:remove` commands, Blade folder, and `CloudAppsInstallCommand::APPS` entry are deleted in one breaking release under ADR 0025 (`feat(apps)!:`), replaced by generic `app:install` / `tool:init`, `app:update` / `tool:update`, `app:remove` / `tool:remove`, `tool:show`, `tool:logs`, `app:wire` / `*:wire`, and `backup:run` / `backup:restore`.
5. **Cloud's catalog decides what can be installed.** `CloudAppsInstallCommand::APPS` is retired; `cloud:apps:install` delegates data slugs to `app:install --release=<version> --inputs-file=<path>`, while Cloud renders forms from the release's `inputs` (extending ADR 0045).
6. **Installed apps run without Cloud.** `app:install` persists the exact `app.yaml` (with release version and signature) inside the cluster's `larakube-tools-registry` Secret via `InstalledApp`, keyed by slug string. `tool:list`, `tool:show`, `tool:pause`, `tool:resume`, `tool:update`, `tool:outdated`, `tool:remove`, `tool:logs`, and backups read from the cluster entry without reaching Cloud.
7. **Zero-drift live adoption.** Data releases generate the exact same namespace, Deployment, Service, Secret, Secret key, PVC, Ingress host, and Commons tenant names as the prior Blade templates (`ToolInstance` / ADR 0021 conventions) and reuse existing Secrets (`reuse_existing: true`) so `app:update` adopts live installs with zero migration scripts.
8. **Single source repository (`larakube-apps`).** Official app definitions live at `apps/<slug>/app.yaml` and `apps/<slug>/manifests/*.yaml` in `larakube-apps`, validated by `larakube app:validate`, signed in CI, and uploaded to Cloud without triggering CLI commits or runner rebuilds.
9. **Strict manifest safety rules.** `AppSchema` and `ManifestRenderer` reject un-digested images (requiring `@sha256:...` or resolving digests on publish), `hostPath`, `hostNetwork`, `hostPID`, `privileged: true`, `ClusterRole`/`ClusterRoleBinding`, hard-coded non-`${namespace}` namespaces, literal Secret data, and non-allowlisted Kubernetes Kinds, unless an official app declares an explicit `exceptions:` rationale (disallowed for community releases).

## Consequences

- Adding an official app (verified with Hermes) or bumping an app image tag becomes a release in `larakube-apps` plus a Cloud catalog entry — zero CLI code, zero CLI `./build`, and zero runner rebuild.
- `GuestSpace` guest namespace isolation (ADR 0047), shared-server trial pause/resume, and per-app declarative backup all operate uniformly through `InstalledApp` and `app.yaml`.
- Per-app `:init`/`:show`/`:logs`/`:remove` removal bumps the CLI's pre-v1 minor version when apps graduate out of the CLI; operational runtime commands (e.g., `pocketbase:backup`, `dashboard:trust`) remain in PHP.
