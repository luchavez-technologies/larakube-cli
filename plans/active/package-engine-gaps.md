# Package engine gaps: ports, app dependencies, setup steps, platform exceptions

**Status:** completed. Decisions: [ADR 0054](../../docs/decisions/0054-ports-dependencies-setup-steps-and-platform-exceptions.md). Parent: [apps-as-data](apps-as-data.md).

**Why now:** LiveKit, Grafana, Matrix, Stalwart and NetBird can't become packages without these, and they all share the admin release form, so the form work is done once.

## Admin form audit (Cloud)

- **The release form** (`AppReleaseResource`) takes `app.yaml` as text plus a list of manifest files. New `app.yaml` fields therefore need **no new form fields**.
- **Validation is the gap.** `DataAppReleaseBuilder::validate()` checks only safety: resource kinds, `hostPath`, privileged pods, env order, ClusterRole exceptions. Everything else is checked by the CLI's `AppSchema` when someone installs. So a typo in `hosts`, `wiring.oidc` or any new block below is signed and published, and found only at install.
- **`exceptions:` has no approval.** Any `exceptions:` entry in the YAML is accepted as written. ADR 0054 limits exceptions to platform packages with staff approval.
- **The catalog app form** (`CatalogAppResource`) repeats some package facts: `multi_instance`, category, licence. The seeder also keeps `ONE_PER_SERVER`. Out of scope here; noted so it isn't mistaken for the source of truth.
- **The install form** (`AppInstallSchema`) reads a release's own inputs, so new inputs need nothing. Its built-in fallback branches (oCIS `db`, Penpot exporter, Grafana logs/traces) are dead once a release exists. Remove each one when its app's built-in is gone.

## Build order

### 1. One validator for Cloud and the CLI
- [x] **The package:** the rules live in [`larakube/app-schema`](https://github.com/luchavez-technologies/larakube-app-schema) (`LaraKube\AppSchema`, built on Spatie's Laravel package skeleton), installed from GitHub (no Packagist). The LaraKube CLI requires it; a rule change is a release of that repo, then a version bump here and in Cloud.
- [x] **Cloud:** require the package, validate on save in the release form, and swap the `app.yaml` textarea for Filament's code editor (YAML).
- Move `AppSchema`, `AppSpec` and their helpers into a small Composer package that both the CLI and Cloud require. The CLI is public, so the package can be too.
- Cloud's release form calls it before saving a draft and shows every error inline. Cloud's own safety checks stay as an extra layer.
- Cloud tests: every package in `database/data/apps/` validates. This also catches mistakes in seeded packages.
- **Done when:** a bad `hosts.service` value in the admin form is refused on save with the CLI's message.

### 2. `requires.app` (capability dependencies)
- [x] **Schema, CLI & Cloud (`requires.app`):** `Vocabulary::PROVIDED_CAPABILITIES`, `AppSchema::validateAppDependencies()`, `InstalledDataApps::hasCapability()`, `AppLifecycleManager::checkAppDependencies()`, `Outline` migrated from `wiring.oidc.required: true` to `requires.app`, and Cloud pre-install check + install button.
- **Schema:** `requires.app: [{ provides: oidc_provider, hard: true }]`.
  - The `provides` kinds are the ADR 0048 list plus `jmap` and `sfu`.
  - `app:validate` refuses an unknown kind.
- **CLI install:**
  - **Hard:** refuse with "needs <kind>; install <apps that provide it> first".
  - **Soft:** a note only.
  - Found by asking the cluster which installed package declares the kind. Built-ins answer through a fixed map until they are gone.
- **Cloud:**
  - Before the install starts, list what's missing and offer the apps that provide it.
  - The install button stays off until hard dependencies are met.
- **Migrate:**
  - Outline's `wiring.oidc.required: true` becomes `requires.app: [{provides: oidc_provider, hard: true}]`.
  - Bulwark's `mail_host` input becomes a soft `jmap` dependency once Stalwart is a package. Until then the input stays.
- **Done when:** installing Outline on a server without Zitadel is stopped in Cloud with an "Install Zitadel" action, and the CLI refuses the same install.

### 3. `ports:`
- [x] **Schema, CLI & Cloud (`ports:`):** `Vocabulary::CLUSTER_TYPES`/`PORT_PROTOCOLS`/`MAX_PORT_RANGE_SPAN`, `AppSchema::validatePorts()` + `hostPort` refusal in manifests, `ManifestRenderer::ensureDeclaredPorts()` (VPS `hostPort` + `ClusterIP` vs Managed `LoadBalancer` + EKS/GKE/DOKS provider annotations + `externalTrafficPolicy: Local`), `app:install`/`remove`/`update`/`render` + `cloud:apps:install` topology wiring, and Cloud `ServerPortFirewall` + `vps_only` UI/install guards.
- **Schema:** `ports: [{ name, protocol: tcp|udp, port, component, range?: "49152-49200" }]`.
  - A range is allowed only with `vps_only: true`.
  - The manifest doesn't bind ports itself; `app:validate` refuses `hostPort` in a package manifest.
- **The engine renders a Service per component, chosen by cluster type:**
  - **VPS:** `hostPort` on the container, plus a ClusterIP Service.
  - **Managed:** a `LoadBalancer` Service with the provider's annotations (AWS: the NLB annotation for UDP). `externalTrafficPolicy: Local` where the app needs the client's address (mail).
- **The cluster type comes from the install context.** Cloud passes it. The CLI reads it from the stored server record, or asks.
- **Firewall on a VPS:**
  - Cloud opens the ports through the provider's API when Cloud installs.
  - The CLI's existing `openToolPorts()` path over SSH is the fallback.
  - Removing the app closes them again.
- **Check first:** each managed provider's current docs on UDP and mixed TCP/UDP load balancers, and on outbound port 25, before Stalwart.
- **Done when:** the LiveKit package installs on the Kiri cluster (VPS path) and its rendered Services are right for a managed cluster (render test).

### 4. `setup:` steps
- [x] **Image, Schema & CLI (`setup:`):** `luchavez-technologies/larakube-http-step` (`v0.1.0` `FROM scratch` Go binary), `AppSchema::validateSetup()`, `ManifestRenderer::ensureSetupJob()`, and `Kubectl::waitForJob()` + `AppLifecycleManager::install()` Job recreation & error reporting.
- **Schema:** `setup: [{ name, method, path, body?, auth: {secret_key, scheme}, skip_when: {method, path, equals|contains} }]`.
  - The base address is the app's own Service.
- **The engine adds one Job per install or update.** It uses a small official image (curl and jq) that runs the steps in order.
  - Each step is checked against its guard first.
  - The Job fails on the first failed step, and the install reports it.
  - Re-running repeats nothing that already happened.
- Steps carrying a value from one response into the next are out of scope (ADR 0054).
- **Done when:** a test package's setup Job runs twice and the second run skips every step.

### 5. Platform exceptions
- [x] **Schema, CLI & Cloud (`exceptions:`):** `Vocabulary::PLATFORM_CAPABILITIES`/`ALLOWED_EXCEPTION_KINDS`, platform-only `DaemonSet`/read-only `hostPath`/ClusterRole validation in `AppSchema`, `AppRelease` approval tracking + migration, and Filament `ViewAppRelease` visibility + `publish` approval checklist.
- `exceptions:` may list DaemonSet, read-only `hostPath` (path prefixes, e.g. `/var/log/pods`) and ClusterRole/ClusterRoleBinding, but only in a package that provides a platform kind.
- `app:validate` refuses exceptions anywhere else.
- **Cloud:**
  - Publishing a release that lists exceptions needs a staff approval that names each exception.
  - The release page shows them.
- **Done when:** an app package asking for a DaemonSet is refused, and the monitoring package's exceptions show on its release page and need approval to publish.

### 6. Then the apps
1. - [x] **LiveKit:** ports, plus the Matrix bridge and one key inside the package. `meet:wire` only points Synapse at it.
2. - [x] **Grafana:** moves in the platform split under step 5.
3. - [x] **Matrix**, **Stalwart** (ports, setup steps, relay on managed clusters), **NetBird** (ports, then its first-account step).

## Open questions
- **Which providers get firewall calls first:** DigitalOcean is the only one with a VPS path today.
