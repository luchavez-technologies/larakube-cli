# Platform Split: Moving Platform Components to Signed Packages with Critical Update Gates

**Status:** In progress (Milestone 0 & Milestone 1 complete on `cloud`/`cli`; Desktop follow-up next, then Milestone 2). Decisions: [ADR 0048 Decision 3](../../docs/decisions/0048-apps-are-data.md) and [ADR 0054](../../docs/decisions/0054-ports-dependencies-setup-steps-and-platform-exceptions.md). Parent: [apps-as-data](apps-as-data.md).
**Spans:** LaraKube CLI, LaraKube Cloud, and follow-up Desktop command alignment (`external-dns:*` → `dns:*`). A pointer lives in `cloud/plans/active/platform-split.md`.

## Milestones

- [x] **Milestone 0: Critical platform update gate**
  - Any package whose `provides:` declares a `Vocabulary::PLATFORM_CAPABILITIES` key (`AppSpec::isPlatformPackage()`) is treated as **critical**: updates never auto-apply, require explicit per-cluster approval (`--approve-critical` or interactive confirmation in `app:update`), and verify workload health before (`assertPlatformWorkloadsHealthy`) and after (`Kubectl::rolloutStatus`) applying manifests.
  - CLI `app:install` supports headless packages (`hosts: []`) cleanly, and `AppLifecycleManager::remove()` preserves cluster-scoped `ClusterRole` objects while sibling instances remain registered.
  - Cloud `AppRelease::isCritical()` / `platformCapabilities()` surface a critical badge and per-cluster approval notice in `AppReleaseResource`.
- [x] **Milestone 1: ExternalDNS (`external-dns`, `provides: dns`)**
  - `cloud/database/data/apps/external-dns/` ships `registry.k8s.io/external-dns/external-dns:v0.24.0` with pinned digest, `ClusterRole` + `ClusterRoleBinding` platform `exceptions:`, multi-provider patches (`cloudflare`, `aws`, `google`), and `--regex-domain-filter`.
  - CLI replaces `ClusterTool::EXTERNAL_DNS`, `DnsTool`, `ExternalDns*Command`, and `resources/views/k8s/external-dns/` with operational `dns:init`, `dns:list`, and `dns:remove` commands delegating deployment/removal to `AppLifecycleManager` while keeping zone discovery, conflict checks, TXT owner ID, and provider credential Secret management.
  - Follow-up: update `ServerController`, `ClusterStatus`, and `ConnectDomainTool` in `desktop/` to call `dns:init` / `dns:list` / `dns:remove` instead of `tool:init --tool=external-dns` / `external-dns:list` / `external-dns:remove`.
- [~] **Milestone 2: Zitadel (`zitadel`, `provides: oidc_provider`)**
  - `cloud/database/data/apps/zitadel/` ships `ghcr.io/zitadel/zitadel:v4.21.0` + `pat-reader` as a critical `oidc_provider` data package.
  - CLI engine supports `requires.postgres.createdb` (`DatabaseHandler`), `complex: true` passwords (`AppSecretGenerator`), `pat-reader` PAT capture (`AppLifecycleManager`), and `InteractsWithSso::readSsoSecret()` fallback (`*-credentials`).
  - Remaining: retire `ClusterTool::ZITADEL` on its own, ahead of OpenBao. Until it is gone, `InstalledDataApps` skips the `zitadel` slug, so backups, Move (`cloud:apps:transfer`) and the store listing cannot see a Zitadel install. Steps:
    1. `InteractsWithSso` finds Zitadel through `InstalledDataApps::providing('oidc_provider')` (as `InteractsWithVpn` finds NetBird): instance, Deployment, `*-credentials-*` Secret, host, labels. No `*-secrets-*` fallback.
    2. The ForwardAuth proxy code in `sso:wire` / `sso:unwire` is deleted: no app implements `UsesForwardAuth`, so it could not be reached.
    3. `mail:wire` / `mail:unwire` / `mail:status` treat the installed `oidc_provider` app as the Zitadel target (SMTP through its API), not a `ClusterTool` case.
    4. Delete `zitadel:init|show|logs|remove`, `SsoTool`, `resources/views/k8s/zitadel/`, the `ZITADEL` case and every match arm, and its rows in `ToolInitSpec`, `ToolInitCommands`, `ToolFootprint`, `SupportedDriversTrait`, `SharedClusterService::SSO`.
    5. Tests, then a live run on kiri (install from the store, `sso:wire` an app, sign in), then the move of the real one.
- [~] **Milestone 3: OpenBao (`openbao`, `provides: secrets_backend`)**
  - `cloud/database/data/apps/openbao/` ships `openbao/openbao:2.6.1` with `ClusterRoleBinding` (`system:auth-delegator`) exception approval.
  - CLI engine supports server-side apply for platform/large packages + `bootstrapOpenBao()` (`bao operator init` + unseal) in `AppLifecycleManager` and `resolveSecretsSecretName()` fallback in `InteractsWithSecrets`.
  - Remaining: ESO packaging + retiring `ClusterTool` enum together with Milestone 4 (Plex Commons).
- [x] **Milestone 4: Plex Commons (`provides: database/redis/s3`)**
  - `cloud/database/data/apps/plex/` ships all 8 Commons engines (`postgres`, `mysql`, `mariadb`, `redis`, `meilisearch`, `seaweedfs`, `garage`, `headless-shell`), PgBouncer pooler, Prometheus exporter patches, and S3 ingresses as a critical `database` + `redis` + `s3` platform package with pinned digests.
  - CLI `PlexCommonsPackage` + `AppLifecycleManager` bridges additive engine selection, `plex-admin` Secret preservation, `plex-registry` & `plex-commons` ConfigMaps, and Garage bootstrap; `CloudAppsInstallCommand::isDataAppRequest()` enables `plex` & `openbao` data installs when `--release`, `--path`, or `--inputs-file` is passed.
  - `CloudAppsInstallCommand::APPS` is retired; `CloudAppsInstallCommand`, `CloudAppsRemoveCommand`, and Cloud `OperationLauncher::installInputs()` are 100% data-package only with zero legacy fallback, and `ClusterAppDiscovery` discovers all `luchtech.dev/tool`-labeled data apps.
  - Remaining CLI-internal cleanup: retire `ClusterTool` enum (`ZITADEL`, `OPENBAO`) + ESO CRD packaging.
