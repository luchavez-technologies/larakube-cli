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
- [ ] **Milestone 2: Zitadel (`zitadel`, `provides: oidc_provider`)**
  - Package Zitadel with `requires.postgres.createdb` engine support, Zitadel complexity-compliant password generation, and `pat-reader` capture bridged into operational `sso:*` commands.
- [ ] **Milestone 3: OpenBao (`openbao`, `provides: secrets_backend`)**
  - Package OpenBao + External Secrets Operator CRDs (server-side apply support in `AppLifecycleManager`), keeping `bao operator init`, unseal, and ESO wiring as operational `secrets:*` engine commands.
- [ ] **Milestone 4: Plex Commons (`provides: database/redis/s3`)**
  - Package Postgres/MariaDB/Valkey/SeaweedFS Commons components and retire `CloudAppsInstallCommand::APPS`.
