# LaraKube CLI: Advanced Features & Cloud-Native Core Expansion

> ### 🎯 v1.0.0 scope — mostly **DEFERRED to 1.x**
>
> The 1.0 promise is **a stable, secure, multi-platform deploy surface** — not the PaaS expansion. Rule of thumb: breaking/API-shaping work lands in 1.0; purely additive infra ships in any 1.x without breaking semver.
>
> | Item | v1.0.0 | Notes |
> | :--- | :--- | :--- |
> | `cloud:configure:*` consolidation — clean break (§7.2) | ✅ **Mechanical merge shipped 2026-07-02** | The 5→1 command collapse + `--only=registry\|ci\|hosts` landed. `--platform`/`--registry` flags still pending Phase 1 below |
> | `--platform` + forge≠registry decoupling (§7.1) | ⏳ Not started | Shapes the core deploy surface; re-modeling it post-1.0 is a breaking migration. `--only=ci` currently auto-detects GitHub/GitLab instead of taking this flag |
> | Docker Hub public-image option + `gitea` `RegistryProvider` case (§7.3) | ✅ In | Near-free once the registry axis is modeled |
> | `git:init` (Gitea forge + CI + registry, §A) | 🔮 1.x | Flagship of the PaaS *vision*; heaviest/riskiest item — keep it out of the 1.0 freeze |
> | `uptime:init` (§C) | 🔮 1.x | Clean new `SharedClusterService` case; additive, ships anytime |
> | `pipeline:*` local `act` tooling (§B) | 🔮 1.x | Additive DX, external-binary dependency |
> | Gitea **workflow template** | 🔮 1.x | Ships with `git:init` — low value until the self-hosted registry exists |
>
> So: **§7 (the cross-cutting consolidation + registry model) is the only part of this plan in 1.0.** Everything under §3 (git/uptime/pipeline) is the 1.x roadmap. Pairs with `plans/active/secure-pipeline-generation.md` (GitHub gates, also in 1.0).

## Strategic Feature Specification and Implementation Roadmap

This plan outlines the architecture, integration strategy, and CLI commands for extending **LaraKube CLI** from a Kubernetes deployment utility toward a self-hosted Platform-as-a-Service (PaaS) for the Laravel ecosystem. It is grounded in the patterns already present in `laravel-k8s-cli/` so each feature plugs into existing seams rather than inventing parallel machinery.

---

## 1. Codebase Grounding (read before implementing)

The good news: the in-cluster service installers map almost 1:1 onto an existing, deliberately-extensible seam. The `SharedClusterService` enum (`app/Enums/SharedClusterService.php`) was written **anticipating exactly these features** — its own docblocks name "Uptime Kuma, a status page" as the intended future cases. New cluster-wide UIs are meant to be a single enum case plus a Blade template, with **no bespoke patching anywhere else**.

| Concept in draft | Real seam in LaraKube CLI |
| :--- | :--- |
| `monitor:init`-style installer pattern | `app/Commands/Monitor/MonitorInitCommand.php` — the canonical install-point: resolve host → ensure namespace → render Blade → `kubectl apply` → wait for rollout |
| Cluster-wide service registration | `SharedClusterService` enum (`MAILPIT`, `TRAEFIK_DASHBOARD`, `CONSOLE`, `GRAFANA`) — owns template, host prefix, presence probe, namespace, local-vs-cloud eligibility |
| Re-applying host-carrying ingresses on `up` | `InteractsWithTraefik::reconcileSharedCluster()` loops `SharedClusterService::cases()` and re-points each via `applySharedService()` |
| Host resolution + persistence | `ConfigData::getSharedServiceHost()` / `setHost()` / `getLocalTld()`; per-env hosts live in `.larakube.json` under `EnvironmentData.hosts[serviceKey]` |
| Manifests | Blade views in `resources/views/k8s/<service>/…` (e.g. `monitoring/`, `minio/`) — **not** raw `.yml` stubs |
| Registry auth / pull secrets | `dockerconfigjson` / `imagePullSecrets` already handled in `InteractsWithRemoteDeploy`, `ConfiguresCloudEnvironment`, `EnvironmentData`, and the production overlay patch |
| Existing object storage | MinIO is already a first-class bundled console (`resources/views/k8s/minio/`) — the registry storage backend already exists in-cluster |
| Namespace convention | Shared globals live in `larakube-shared`; the Console lives in `larakube-system` |

**Naming rule that affects this plan:** per project convention, always write "LaraKube CLI" (never the product name alone) and never use `$this->table()` — render any summary tables with the Laravel Prompts `table()` helper, consistent with the rest of the CLI.

### Feasibility read per feature

- **`git:init` (Gitea — forge + CI/CD + registry)** — The **flagship** of this expansion: one Go binary delivering a private cluster-wide Git remote, in-cluster CI/CD (Gitea Actions, GitHub-Actions-compatible), and a native OCI container registry under one sub-domain. It fits the `SharedClusterService` installer pattern but is the heaviest piece — stateful, cloud-eligible, with a registry-auth/pull-secret story and an object-storage backend. **The registry backs its image blobs onto a Plex Commons MinIO by default** (see §1 grounding below), reusing infrastructure the CLI already provisions.
- **`uptime:init` (Uptime Kuma)** — Cleanest, smallest fit: the textbook new `SharedClusterService` case. **Recommend building first** to prove/refine the shared-service path before the heavier `git:init`.
- **`pipeline:*` (local `act` runner)** — Different shape entirely: **client-side** commands (no cluster manifests), wrapping the `act` binary and reading the workflow files this repo already generates. Lowest cluster risk, but depends on a third-party binary. Pairs naturally with Gitea Actions (same workflow syntax).

### The "Plex MinIO by default" path already exists

The Plex Commons is **already** the home for shared object storage, so `git:init` should not stand up its own MinIO — it should provision (or reuse) a Commons MinIO:

- `InteractsWithPlex::commonsServiceCatalog()` already lists **`minio`** (and `seaweedfs`) as provisionable Commons services, enum-driven via `StorageDriver` + the `PlexProvisionable` / `isPlexReady()` contract.
- `PlexInitCommand` already mints **S3 credentials** into the `plex-admin` secret (`S3_ACCESS_KEY` = `larakube`, `S3_SECRET_KEY` = random) and supports a public S3 host via `HasPromptableHosts` + `--s3-host`.
- Demand-driven bootstrap already exists: `plex:init --services=minio` provisions exactly that service non-interactively (the same mechanism `plex:join` uses). So `git:init` can ensure a Commons MinIO with the existing path rather than new machinery.

The split of responsibilities: **Gitea (the forge) is cluster-base infrastructure** in `larakube-shared` (like monitoring — a `SharedClusterService` case), while **its registry blob storage is a Plex Commons MinIO** in the Plex namespace (shared, multi-tenant, already credentialed). Gitea's `[storage]`/`[packages]` config points at `minio.<plex-ns>.svc.cluster.local:9000` using the `plex-admin` S3 creds and a dedicated bucket (e.g. `gitea-registry`).

---

## 2. System Architecture Matrix

| Feature | Target Engine / Stack | Resource Overhead | Key Benefit |
| :--- | :--- | :--- | :--- |
| Sovereign Forge + CI/CD + Registry | Gitea Core (Actions + OCI Packages) | ~200 MB RAM, 0.5 vCPU | One Go binary: private Git remote, in-cluster CI/CD runner, AND a native container registry under one sub-domain |
| Registry blob storage | Plex Commons MinIO (default) | ~512 Mi RAM, 10 Gi PVC | Image layers stored in shared, already-credentialed Commons object storage instead of a Gitea-local PVC |
| Local Workflow Validation | `act` (client-side) | Local machine only | Catch CI/CD errors locally before pushing to the in-cluster Gitea runner |
| Cluster Health & Alerts | Uptime Kuma | ~150 MB RAM, 0.1 vCPU | Public status pages, HTTP/K8s endpoint checks, instant alerting |

CI/CD is delivered by **Gitea Actions** — a lightweight, GitHub-Actions-compatible runner Gitea hosts natively — so the same workflow syntax the CLI already generates (`.gitea/workflows/`) runs in-cluster with no separate automation engine to operate.

---

## 3. Deep-Dive Feature Specifications

### A. Sovereign Forge, CI/CD & Registry — `git:init` (flagship)

Provision Gitea as a cluster-wide shared service delivering three things from one Go binary: a **private Git remote**, **in-cluster CI/CD** (Gitea Actions), and a **native OCI container registry** — all behind a single domain, with image blobs stored in a **Plex Commons MinIO by default**.

* **Register as a `SharedClusterService` case** — add `GITEA` with:
  * `template()` → new `k8s.gitea.shared` (full manifest at install) + `k8s.gitea.ingress` (host-carrying partial re-applied on `up`).
  * `hostPrefix()` → `git`.
  * `isLocalOnly()` → `false` (cloud-eligible, like `GRAFANA`).
  * `presenceProbe()` → `deployment gitea -n larakube-shared` (install-gated: `up` re-points but never auto-installs).
  * `namespace()` → stays `null` (install-gated services create their namespace at their own install point).
* **Installer command** `GitInitCommand` mirroring `MonitorInitCommand`: resolve host (`--domain` override → `git.{domain}`; local → dev TLD; cloud env → prompt + persist to `.larakube.json`), ensure `larakube-shared`, render Blade, apply, wait for rollout, print credentials.
* **Registry storage on a Plex Commons MinIO (default):** before applying Gitea, ensure a Commons MinIO exists — reuse the existing demand-driven path (`plex:init --services=minio` semantics via `InteractsWithPlex`) rather than new machinery. Then wire Gitea's `[storage]`/`[packages]` S3 config to `minio.<plex-ns>.svc.cluster.local:9000`, reading the `plex-admin` S3 creds (`S3_ACCESS_KEY` / `S3_SECRET_KEY`) and a dedicated bucket (e.g. `gitea-registry`). If the cluster has no Plex Commons and the user declines to bootstrap one, fall back to a Gitea-local PVC (`--storage=pvc`).
* **In-cluster CI/CD (Gitea Actions):** deploy an `act_runner` Deployment alongside Gitea and register it against the instance so pushed `.gitea/workflows/` files execute in-cluster. Because Gitea Actions is GitHub-Actions-compatible, the security-pipeline workflows the CLI already generates run here with minimal adaptation — and `pipeline:test` (§B) validates the very same files locally first. The runner needs registry credentials (below) to push built images.
* **Unified ingress surface:** one host serving Git (HTTP) and the registry `/v2/` API. SSH Git access needs a separate `LoadBalancer`/`NodePort` Service (Traefik ingress is HTTP-only) — call this out explicitly; it is the one part that does not fit the pure-ingress mold.
* **K8s pull-secret injection:** on install, mint a registry robot token and write a `dockerconfigjson` pull secret, reusing the existing `imagePullSecrets` plumbing in `InteractsWithRemoteDeploy` / the production overlay patch so project deployments pull private images with no extra wiring. This is the highest-value integration and the most code to get right. It also lets `cloud:deploy` / `cloud:configure:gha` target the in-cluster Gitea registry as a first-class `RegistryProvider` option (new enum case) instead of GHCR/Docker Hub.

### B. Local Pipeline Tooling — `pipeline:*`

Client-side commands (no cluster footprint) that operate on the workflow files this CLI already generates (`cloud:configure:gha` → `.github/workflows/larakube-deploy-{env}.yml`, `cloud:configure:gitlab` → `.gitlab-ci.yml`, plus the planned Gitea workflows). New `app/Commands/Pipeline/` group.

* **`pipeline:list`** — scan `.github/workflows/`, `.gitea/workflows/`, and `.gitlab-ci.yml`; render the discovered workflows with Laravel Prompts `table()` (platform, file, trigger).
* **`pipeline:show {environment}`** — parse the target workflow YAML and render a colour-blocked breakdown (stages, parallel jobs, required secrets). Read-only.
* **`pipeline:test {environment}`** — run the workflow locally via `act` (GitHub/Gitea-Actions compatible). Reuse the CLI's existing base64 `.env`/kubeconfig handling to build a local mock secret context and inject it into the runner. Guard rails: detect a missing `act`/Docker daemon and print install guidance instead of failing opaquely; refuse to run the real `deploy` job against a real cluster (dry-run / job filter to the audit+build jobs).

> Dependency note: `act` and `gitlab-runner` are third-party binaries. Follow the existing pattern for optional external tools (like `k9s`) — detect, guide install, never silently assume present. GitLab `.gitlab-ci.yml` is **not** `act`-compatible; either scope `pipeline:test` to Actions-style workflows first or shell out to `gitlab-runner exec` as a separate adapter.

### C. Cluster Health & Status — `uptime:init`

Provision **Uptime Kuma** as a shared service for external availability tracking, internal endpoint checks, and incident comms. **This is the reference implementation of the "new shared service" path** and should ship first.

* **Register `UPTIME_KUMA` as a `SharedClusterService` case:**
  * `template()` → `k8s.uptime.shared` (Deployment + Service + PVC + Ingress) and `k8s.uptime.ingress` (partial for `up` re-pointing).
  * `hostPrefix()` → `status`.
  * `isLocalOnly()` → `false`.
  * `presenceProbe()` → `deployment uptime-kuma -n larakube-shared`.
* **`UptimeInitCommand`** — clone `MonitorInitCommand` almost verbatim: host resolution (`--domain`/local-TLD/prompt+persist), namespace ensure, apply, rollout wait, print URL. Persistent `PVC` so monitor history survives restarts.
* **Smart route discovery (optional, later):** read the project's configured `EnvironmentData.hosts` (web/api) to pre-seed monitors. Uptime Kuma's pre-seed path is its API/SQLite — non-trivial; ship the bare install first, treat auto-seeding as a follow-up.
* **Alerting:** interactive prompts at install to wire Slack/Discord/Telegram/Webhook notifiers. Also a follow-up; the base install is the MVP.

---

## 4. Laravel Zero Command Map

```bash
# ── Core infrastructure expansion (cluster-side) ─────────────────────────
larakube uptime:init                         # local dev TLD → status.<tld>
larakube uptime:init production --domain=example.com   # → status.example.com (persisted)

larakube git:init                            # local: git.<dev-tld>, registry on Commons MinIO
larakube git:init production --domain=git.example.com  # cloud: prompt/override + persist

# ── Local CI/CD execution (client-side, no cluster) ──────────────────────
larakube pipeline:list                       # discover Actions / Gitea / GitLab workflows
larakube pipeline:show production            # parsed structural overview of one workflow
larakube pipeline:test production            # run locally via `act`, mock secret context
```

Signatures should mirror `monitor:init` for consistency (positional `{environment?}`, `--context=`, `--domain=`, `--remove`):

```
uptime:init {environment?} {--context=} {--domain=} {--remove}
git:init    {environment?} {--context=} {--domain=} {--storage=commons-minio|pvc} {--remove}
pipeline:test {environment} {--job=} {--dry-run}
```

`git:init` defaults to `--storage=commons-minio` (ensures/reuses a Plex Commons MinIO for registry blobs); `--storage=pvc` is the dependency-free fallback when no Commons is wanted.

---

## 5. Implementation Sequencing

| Phase | Deliverable | Why this order |
| :--- | :--- | :--- |
| 1 | `uptime:init` + `UPTIME_KUMA` enum case + Blade manifests + `--remove` | Lowest risk; proves/refines the "new shared service" path end-to-end (install + `up` reconcile + teardown) |
| 2 | `pipeline:list` + `pipeline:show` | Read-only, no cluster, no external binary — pure parsing of files we already emit |
| 3 | `pipeline:test` (`act` adapter) | Adds the external-binary dependency and mock-secret injection on top of phase 2 |
| 4 | `git:init` (Gitea forge + registry on Commons MinIO + pull-secret injection) | Flagship; heaviest — stateful + ingress + SSH Service + registry auth + Commons MinIO wiring. Lands after the shared-service path is proven by phase 1 |
| 5 | Gitea Actions runner (`act_runner`) + Gitea as a `RegistryProvider` for `cloud:deploy`/`cloud:configure:gha` | In-cluster CI/CD + closing the loop so projects build/push to the self-hosted registry |
| 6 | Smart route discovery + Uptime alerting + PVC storage fallback polish | Optional integrations once the cores are stable |

Each cluster-side phase must also: add the case to the `reconcileSharedCluster()` loop coverage (automatic via `cases()`), provide a `--remove` teardown like `MonitorInitCommand::removeMonitoring()`, run `larakube php vendor/bin/pint`, and add Pest coverage. Per the standing workflow, edits stop at the source change — the user runs `./php vendor/bin/pint && ./build`.

---

## 6. Out of Scope (deferred / follow-ups)

- **Jenkins — dropped.** Not part of this roadmap. CI/CD is delivered by Gitea Actions (in-cluster) plus the existing generated GitHub/GitLab/Gitea pipelines; there is no separate heavyweight automation engine.
- **GitLab support in `pipeline:test`.** `.gitlab-ci.yml` is not `act`-compatible; a `gitlab-runner exec` adapter is a separate workstream.
- **Auto-seeding Uptime Kuma monitors** and **interactive alert wiring** — phase 6.
- **Gitea SSH ingress via Traefik** — requires a dedicated TCP `LoadBalancer`/`NodePort` Service; design separately from the HTTP ingress.

---

## 7. Cross-Cutting: Multi-Forge Workflow Generation & Registry Choice

Adding Gitea makes **three** supported remote forges (GitHub, GitLab, Gitea), and each forge ships its own registry — but registry choice must stay **independent** of forge choice so a user can publish images to **Docker Hub** for a public project regardless of where the repo lives. This needs a deliberate rethink of workflow generation; see the companion plan `plans/active/secure-pipeline-generation.md`, which this section extends.

### 7.1 Forge ≠ registry (decouple the two axes)

Today `cloud:configure:gha` (GitHub) and `cloud:configure:gitlab` (GitLab) each bake in registry assumptions. With three forges and a public-Docker-Hub option, model these as two orthogonal choices:

| Axis | Options | Where it lives |
| :--- | :--- | :--- |
| Platform (where the repo + CI run) | `github` \| `gitlab` \| `gitea` | Selects which workflow file/template is generated (the `--platform` flag) |
| Registry (where images are pushed) | `ghcr` \| `gitlab` \| `gitea` (self-hosted) \| `dockerhub` | `RegistryProvider` enum on `RegistryData`, resolved per environment via `ConfigData::getRegistry()` |

The `RegistryProvider` enum already covers GHCR / Docker Hub / GitLab; **add a `gitea` case** for the self-hosted registry from §A. The two axes combine freely — e.g. *Gitea forge + Docker Hub registry* for a public image, or *GitHub forge + self-hosted Gitea registry* for a private one.

### 7.2 Consolidate `cloud:configure:*` into one command (clean break)

> **✅ Mechanical merge SHIPPED 2026-07-02.** The five-command surface collapsed into one `cloud:configure {environment?} {--only=registry|ci|hosts} {--rotate}`, clean break, all four wrapper commands deleted. **Deferred (not shipped):** the `--platform`/`--registry` flags below — those need Phase 1's registry/platform model (§7.1/§7.3, unbuilt). In their place, `--only=ci` **auto-detects** GitHub vs. GitLab from the git remote (`ConfiguresCloudEnvironment::detectCiPlatform()` — defaults to GitHub when the remote is missing/ambiguous) rather than taking an explicit `--platform` value; Gitea isn't reachable yet since it requires the Phase 1 registry model to mean anything. See implementation notes at the end of this section for exactly what shipped and the stale references it fixed.

The five-command surface — `cloud:configure` + `:base` + `:gha` + `:gitlab` + `:registry` — collapses into a **single** `cloud:configure`. Decided approach: **clean break** — the four granular sub-commands are removed outright (no aliases), since there is no real user base to protect yet and the smaller surface is worth the break.

This is mostly a CLI-surface change, not a logic rewrite: the steps already live as trait methods in `ConfiguresCloudEnvironment` (`configureBase()`, `configureRegistry()`, `configureGha()`, `configureGitlab()`) that `configureAll()` already chains. The merge keeps those private step methods, deletes the four command wrappers, and exposes the steps through flags on the one command.

**Unified surface:**

```
cloud:configure {environment?}
    {--platform=github|gitlab|gitea}  # which CI workflow to emit (auto-detected from git remote)
    {--registry=ghcr|dockerhub|gitlab|gitea}  # where images are pushed (independent of forge)
    {--only=registry|ci|hosts}        # re-run just one step (replaces the granular commands)
    {--rotate}                        # carried over from :gha / :gitlab
```

- **No `--only`** → the full guided flow: env → deploy target + hosts → registry (with the Docker Hub "make it public" option) → optional Commons → forge CI (workflow + secret upload).
- **`--only=registry|ci|hosts`** preserves the one real thing the sub-commands gave: targeted re-runs of the steps people actually revisit, without walking the whole wizard. Each value calls the matching existing trait method:
  - `registry` → re-pick / rotate the container registry (was `cloud:configure:registry`).
  - `ci` → regenerate the workflow + re-upload secrets for the resolved `--platform` (was `cloud:configure:gha` / `:gitlab`).
  - `hosts` → re-run the shared `promptForHosts()` wizard, covering **all** client-facing hosts the project uses — `web` always, `reverb` (WS) if Reverb is enabled, and the object-storage S3/CDN host if the driver is `HasPromptableHosts`. Replaces the old web-only `cloud:configure:base` host prompt.
- **Dropped: `--only=base`.** Its name was vague and it bundled two unrelated things (deploy target + web host). The **web/reverb/storage** half is now `--only=hosts` (above); the **deploy-target** half (pick a managed cluster / VPS) is a one-time provisioning step with no targeted re-run — change it by re-running the full guided `cloud:configure` (a new target usually means redoing registry/secrets anyway), or rely on the lazy capture in `cloud:deploy` when a target isn't recorded yet.
- **`--platform`** replaces `:gha` + `:gitlab` and adds `gitea`; auto-detected from the `origin` remote host, prompted only when ambiguous. Named `--platform` rather than `--forge` (jargon; also collides with Laravel **Forge**) or `--remote` (overloads git's own "remote", which is the very thing we auto-detect the platform *from*).
- **`--registry`** replaces `:registry`, now with `gitea` and the explicit public-Docker-Hub path (§7.3).

**Workflow emission** is driven by the resolved platform:

- Three Blade templates from the **same** resolved view-data array: `cloud-pilot-deploy.blade.php` (GitHub), `…-gitlab.blade.php` (GitLab), `…-gitea.blade.php` (new). Gitea Actions is GitHub-compatible, so its template forks the GitHub one with secret-syntax/action-availability tweaks.
- The login + push step is selected by the **registry** axis, not the platform — a single `@switch($registry->provider->value)` block emits the right `docker login` (ghcr.io / registry.gitlab.com / git.<domain> / docker.io) and image ref. Docker Hub is always offered as the "make it public" choice.
- Secrets differ per registry (`DOCKERHUB_USERNAME`/`DOCKERHUB_TOKEN`, `GITEA_REGISTRY_TOKEN`, etc.); the existing per-env secret-upload step extends to upload the registry creds for the chosen provider.

**Migration notes:** update `docs/` and any READMEs that reference `cloud:configure:base|gha|gitlab|registry`; print a friendly "command removed → use `cloud:configure --only=…`" hint if the old strings are still discoverable via help. `cloud:configure:tunnel` is unaffected (distinct concern, out of this merge).

**In-code call-sites that reference the removed commands — ✅ all fixed as part of the shipped merge.** (The line numbers below were already stale by the time this shipped — both files had changed from the `remove-default-production-env.md` work earlier the same day — so this table is kept for historical record only; don't trust the line numbers, the *call sites* were found fresh via a full-codebase grep instead.)

| Call-site | Was | Changed to |
| :--- | :--- | :--- |
| `EnvCommand.php` | `$this->call('cloud:configure:gha', ['environment' => $envName])` | `$this->call('cloud:configure', ['environment' => $envName, '--only' => 'ci'])` |
| `EnvCommand.php` | "Next steps" hint pointing at `cloud:configure:gha {env}` | `cloud:configure {env} --only=ci` |
| `CloudDeployCommand.php` | error hint "Run `larakube cloud:configure:registry {env}` first" | `cloud:configure {env} --only=registry` |

The grep also turned up **11 more files** with stale hint text / docblocks referencing the deleted sub-commands that weren't in this table (`K9sCommand`, `ClusterRevokeCommand`, `ClusterUsersCommand`, `CloudCreateCommand`, `CloudProvisionDoksCommand`, `PlexJoinCommand`, `InteractsWithRemoteDeploy`, `InteractsWithScopedRbac`, `ResolvesEnvironmentContext`, `EnsuresRealHosts`, `CloudData`) — all fixed in the same pass. Lesson for next time this kind of rename/merge happens: grep the whole `app/` tree for the literal command string before trusting any pre-written call-site table, even one written for this exact change.

### Implementation notes — what actually shipped (2026-07-02)

- New `ConfiguresCloudEnvironment` methods: `configureHosts()` (the `--only=hosts` step — just re-runs `ensureHosts()`, no deploy-target touch), `detectCiPlatform()` (git-remote sniff, defaults to `github`), `configureCi()` (dispatches to `configureGha()`/`configureGitlab()` based on the detected platform). `configureAll()` now accepts an optional `$environment` and its final CI step goes through `configureCi()` instead of hardcoding `configureGha()` — closing a latent gap where the *guided* flow was GitHub-only even for a GitLab remote (only the standalone `cloud:configure:gitlab` reached GitLab).
- `configureBase()` picked up two more fixes bundled into the same pass (both already-known gaps from the same session, not new scope creep):
  1. **Auto-create completeness** — a brand-new environment now gets `.env.{env}` seeded, `.gitignore` updated, and its manifests generated (`orchestrateProjectScaffolding`), matching what `larakube env` does. Previously `configureBase()` only saved the blueprint DNA, leaving a new env with no generated overlays until something else (e.g. a later `cloud:deploy`) triggered it.
  2. **Deploy-target overwrite guard** — re-running `configureBase()` on an environment that already has a saved cloud target now asks before overwriting it (default: don't). Previously it silently re-prompted and replaced the target every time, the one non-idempotent step in an otherwise-idempotent flow.
- `CloudConfigureCommand` is now the only file in `app/Commands/Cloud/` matching `CloudConfigure*` besides `CloudConfigureTunnelCommand` (correctly untouched, per this section's own note).
- Tests: `tests/Feature/CloudConfigureConsolidationTest.php` — `--only` dispatch (registry/hosts/ci/invalid), the auto-create completeness fix, the overwrite guard, and `detectCiPlatform()` (the gitlab-remote-routing assertion self-skips in environments without a `git` binary, e.g. this repo's own `./php` dev container).
- Full suite (512 passed, 1 environment-skipped), Pint, PHPStan all clean at ship time.

### 7.3 Public Docker Hub option

At registry-selection time, present Docker Hub explicitly as the option for **publicly available images** (with a clear note that the image will be world-readable), independent of whether the repo is private on Gitea/GitLab/GitHub. Persist the choice on `RegistryData` per environment so `cloud:deploy` and the generated workflow agree. Render the platform/registry summary with the Laravel Prompts `table()` helper.

This cross-cutting work is a prerequisite for the Gitea registry (§A) to be useful end-to-end and should be sequenced **alongside phase 5** (Gitea-as-`RegistryProvider`).
