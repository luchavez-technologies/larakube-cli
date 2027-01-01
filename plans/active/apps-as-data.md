# Apps are data: take the apps out of the LaraKube CLI and install them from LaraKube Cloud

**Status:** Building. Phases 0 to 2 are done and live on staging and production (2026-12-11); next is the Commons allocation gap, then batch 1. Rewritten on 2026-12-07 for Antigravity, after checking the code. This is the one plan for moving apps out of the LaraKube CLI. The older plans listed under "Supersedes" are background only.
**Spans:** mostly the LaraKube CLI, then LaraKube Cloud and the runner. Official app packages live in LaraKube Cloud (`cloud/database/data/apps/`, then Cloud Admin); the `larakube-apps` repo was dropped (decision 9). A pointer lives in `cloud/plans/active/apps-as-data.md`.

**Done means:** adding an official app is a folder in `cloud/database/data/apps/` (published by the next Cloud deploy) or a release authored in Cloud Admin. No LaraKube CLI code, no CLI release, no runner rebuild. The acceptance test is Hermes, the next app, built only this way.

**Read first:**
- `AGENTS.md` at the workspace root, especially:
  - idempotency;
  - command-driven fixes;
  - the runner allow-list section;
  - the full test suite rule.
- ADRs:
  - 0012 (tool registry and naming);
  - 0014 (apps versus projects);
  - 0036 (Apps and Projects naming);
  - 0043 (Cloud is the source for catalogs);
  - 0045 (install options in the release manifest);
  - 0046 (versioning).
- `cli/plans/active/guest-isolation-on-shared-servers.md` and `cloud/plans/active/shared-server-trials.md`, which change the same install, pause and remove paths. See "Working alongside other plans".

## Where things stand (checked in the code on 2026-12-07)

| Piece | State |
|:--|:--|
| **Template download and signing** | Built: `app/Services/TemplateStore.php`, `app/Support/Templates/*` and the `templates:*` commands.<br>Releases are signed in CI (`.github/workflows/templates.yml`, `templates:publish`) and uploaded to Cloud (`api/releases`). |
| **Signed releases in Cloud** | Built: `AppRelease`, `ReleaseFile`, `ReleaseService`, `ReleaseImage`, `ReleaseRequirement`, `SigningKey`, `AppEngine` and `CatalogApp`.<br>ADR 0045 puts each app's install options in its manifest. |
| **Are the releases used?** | **No.** `TemplateStore::ensureFor()` returns early whenever `resources/views/k8s/<folder>` exists in the binary.<br>All 36 slugs in `config('templates.downloadable')` still ship there, so downloads only ever happen in a stripped dev runner. |
| **What Cloud can install** | Cloud's list is hard-coded: `CloudAppsInstallCommand::APPS` (35 slugs).<br>`cloud:apps:install` runs `plex:init` or `tool:init`.<br>Cloud's `OperationLauncher::installInputs()` passes a fixed list of whitelisted flags. |
| **What an app is today** | **Code, not templates.** Each app has:<br>• a `ClusterTool` enum case;<br>• a vendor class (`app/Vendors/*`, `app/Tools/*`, or a case in a shared enum like `DataTool`);<br>• implementations of 48 contracts (`app/Contracts/*`);<br>• an init command of 100 to 950 lines;<br>• `:wire` commands;<br>• a Blade folder (87 folders in `resources/views/k8s/`). |
| **What every `tool:*` command keys on** | The enum. `ToolRegistry::entries()` and `register()` take a `ClusterTool`, and 37 files call `ClusterTool::from()` or `tryFrom()`.<br>An app without an enum case can't be listed, paused, updated, backed up or removed today. |

This is why the earlier plans stalled. Moving only the templates can never make adding an app a data change.

## Decisions

1. **One release format for official and community apps: data only, no PHP.**
   - Blade runs PHP on the installer's machine, so Blade stays out of releases.
   - Manifests use the placeholder syntax defined below. It can only substitute values; it never runs code.
2. **The LaraKube CLI is the engine, not the catalog.**
   - The engine knows how to:
     - provision a Commons database, Redis keys and buckets;
     - generate secrets and push them to OpenBao;
     - wire SMTP, OIDC, VPN and forward auth;
     - wait for health;
     - back up, pause, update and remove.
   - A release declares which of these it needs, and the engine does them.
   - A new capability is added to the engine once and is then available to every app.
3. **No code hooks in releases, ever.**
   - An app that needs setup the format can't express stays a **built-in app** (code in the CLI) until the engine gains a general capability for it.
   - Built-in is an explicit short list, not the default.
4. **Platform components ship as packages too** (ADR 0048 decision 3, amended 2026-12-12): ExternalDNS, Zitadel, OpenBao and the Plex Commons parts.
   - Their packages carry versions, digests and manifests; the CLI keeps one general capability per kind they `provide`, never code for a named app.
   - They are **critical**: an update is never automatic, waits for the operator's approval per cluster, and is health-checked before and after.
   - Cloud idea (to plan in `cloud/plans/active/`): an AI check that reads the new release's notes and changelog and reports risks before the operator approves a critical update.
5. **An app leaves the CLI completely when it moves.**
   - In the same change that makes its data release the source, delete its:
     - enum case;
     - vendor class or case;
     - `ToolInitSpec` entry;
     - **every command of its own:** `<app>:init`, `:show`, `:logs` and `:remove`, plus any extras such as `pocketbase:backup`, `:restore` and `:shell`, or `headlamp:trust` (see "Commands that go away");
     - Blade folder;
     - tests that only covered that code.
   - The capability commands (`mail:wire`, `sso:wire`, `vpn:wire`, `meet:wire`, `data:wire`, `secrets:wire`) stay. They take the app as an argument, and must accept data apps through `InstalledApp`.
   - No build-time stripping and no bundled fallback: each app has one source.
6. **Cloud's catalog decides what's installable.**
   - `CloudAppsInstallCommand::APPS` is retired.
   - The runner installs whichever signed release Cloud names.
   - The install form comes from the release's `inputs`.
7. **An installed data app is managed from what's on the cluster, not from Cloud.**
   - `app:install` stores the exact `app.yaml` it installed (with its version and signature) in the app's registry entry on the cluster.
   - `tool:list`, `pause`, `resume`, `remove` and backup read it from there.
   - So an installed app keeps working, and can be managed, if Cloud is unreachable or the customer leaves Cloud (the "works without Cloud" rule).
   - Only installing and updating need a release from Cloud.
8. **Moving an app must not touch running installs.** A data release has to produce exactly the same names as the Blade version for the same inputs:
   - namespace;
   - Deployments;
   - Services;
   - Secrets and their keys;
   - PVCs;
   - Ingress hosts;
   - Commons tenant.
   - Running `app:install` over an install made by the old code must change nothing that matters (see "Adopting live installs").
   - This replaces any migration code, which the "no one-time migration code" rule forbids anyway.
9. **App sources live in LaraKube Cloud, not a separate repo.** (Changed from the original `larakube-apps` repo idea.)
   - Official apps start as `cloud/database/data/apps/<slug>/app.yaml` plus `manifests/*.yaml`.
   - `DatabaseSeeder` runs `OfficialPilotReleasesSeeder` with `publish: true` on every Cloud deploy: it validates, signs with the active OpenBao key and publishes each package that isn't published yet.
   - After that, new versions and brand-new apps are authored in Cloud Admin (`AppReleaseResource`).
   - The LaraKube CLI repo keeps no app sources, so an app change never cuts a CLI release or a runner rebuild.
10. **Record decisions 1 to 9 as ADR 0048, "Apps are data".**
    - Put it in `cli/docs/decisions/` and add it to the README index.
    - The number 0047 is taken by the guest-isolation plan.

## The release format

### `app.yaml`

Derived from the contracts the vendor classes already implement, so moving an app is mostly translation.

| `app.yaml` section | Replaces today's |
|:--|:--|
| `schema` (format version, starting at `1`), `name`, `slug`, `version` (semver, ADR 0046), `category`, `icon`, `description` | the `ClusterTool` label and category, and the `CatalogAppSeeder` entry |
| `images` (name, repository, digest) | `HasImages`, `PinsImages` and `ToolImagePins` |
| `inputs` (key, label, type text / email / select / toggle / secret, required, default, options, `saves_memory_mb`, hidden) | `ToolInitSpec::fields()`, the ADR 0045 option schema and `HasToolSettings` |
| `secrets` (name, kind password / hex / base64 / rsa / uuid, length, `reuse_existing: true` by default) | generated values in `:init`, `SecretKind`, `HasOpenbaoSync`, `HasClusterSecretDbKey` and `HasRotatableDatabasePassword` |
| `requires` (postgres / mariadb / redis / s3; minimum version; where it comes from: `commons`, `own` or `external`, with a default; `sqlite_alternative`) | `HasCommonsDatabases`, `HasCommonsRedisKeys`, `HasCommonsBuckets`, `HasDbSecretRef`, `PlexProvisionable` and `HasDependencies` |
| `components` (Deployment base names, hidden, auto-used, memory and CPU requests) | `HasWorkloadComponents`, `HasDeploymentBaseName`, `HasHiddenComponents` and `HasAutoUsedComponents` |
| `hosts` (prefix, port, paths, websocket, promptable) | `HasHosts` and `HasPromptableHosts` |
| `env` (plain values and `${…}` references only) | `HasEnvironmentVariables` and `defaultEnv()` |
| `wiring.smtp`, `wiring.oidc`, `wiring.vpn`, `wiring.forward_auth`: for each, the env keys or config paths it fills | `HasSmtpWiring`, `HasOidcWiring`, `UsesCliOidc`, `HasVpnWiring`, `UsesForwardAuth` and `HasSsoLicenseCaveat` (as a `note`) |
| `white_label` (env keys for app name and logo) | `HasWhiteLabel` |
| `admin` (whether it asks for an admin email, and how the first admin is made, from a short fixed list such as `env`, `first_signup` or `none`) | `HasAdminEmailPrompt` |
| `health` (HTTP or TCP probe, the ready condition, and a presence check) | `HasPresenceProbe`, and the readiness waits in `:init` |
| `backup` (volumes, paths, databases) | `backup-per-tool-declaration.md` (build that plan's declaration here) |
| `access` (what to show the user after install: URL, user, which secret holds the password) | `HasToolAccessDetails`, and the credential capture in `CloudAppsInstallCommand` |
| `manifests/*.yaml` | `resources/views/k8s/<app>/**` |

Anything a vendor class or init command does that isn't in this table is listed in Phase 0. Each such thing either becomes an engine capability (a new `app.yaml` section, useful to more than one app) or keeps the app built-in.

### Placeholders in `manifests/*.yaml`

- **The only syntax is `${…}`.** No loops, conditionals, includes, or expressions.
- **Optional parts are whole files,** switched on by a condition in `app.yaml`, for example `manifests: [{file: realtime.yaml, when: "inputs.realtime"}]`. `when` accepts only an input key, `!` and `==` against a literal.
- **Allowed placeholders:**
  - `${app.slug}`, `${app.version}`, `${namespace}`, `${name}` (the base name from the naming rule `{component}[-{token}]-{instance}`) and `${host}` / `${hosts.<prefix>}`;
  - `${image:<name>}` (the repository and digest);
  - `${input:<key>}`;
  - `${secret:<name>}` (a reference by Secret name and key, never the value);
  - `${requires.<service>.host|port|database|user|password_secret}`;
  - `${wiring.<kind>.<key>}`;
  - `${components.<name>.memory}` and `.cpu`.
- **Errors:**
  - An unknown placeholder is a validation error at publish time and again at install time.
  - Values are YAML-escaped when substituted.
- **Built once, used by both:** a pure PHP renderer and validator, `App\Apps\ManifestRenderer` and `App\Apps\AppSchema` in the CLI. `larakube-apps` CI runs the same validator through `larakube app:validate <path>`. Cloud will use the same rules for community submissions later.

### What the validator refuses

- **In every release:**
  - images without a digest;
  - `hostPath`, `hostNetwork`, `hostPID` and `privileged: true`;
  - ClusterRole and ClusterRoleBinding;
  - a namespace other than `${namespace}`;
  - Secrets with literal data;
  - kinds outside an allow-list (Deployment, StatefulSet, Service, Ingress, ConfigMap, Secret with `${…}` data only, PersistentVolumeClaim, Job, CronJob, ServiceAccount, Role, RoleBinding, NetworkPolicy, PodDisruptionBudget, HorizontalPodAutoscaler).
- **Official exceptions:** an official app may ask for one of the refused items only through an explicit `exceptions:` list in `app.yaml`.
  - Each exception says why.
  - Cloud shows the list to staff when publishing.
  - Community releases may not use `exceptions:`.

## Commands (LaraKube CLI)

All are idempotent and safe to re-run, per `AGENTS.md`. Non-interactive runs without a required input throw `MissingFlagException`.

| Command | What it does |
|:--|:--|
| `app:install <slug> <environment> [--release=<version>] [--input=key=value …] [--inputs-file=<path>]` | Downloads and verifies the release through `TemplateStore` (never from the binary). It then:<br>• provisions `requires`;<br>• generates any missing secrets (reusing existing ones);<br>• renders and applies the manifests with `kubectl apply`;<br>• waits for `health`;<br>• records the registry entry with the stored `app.yaml`.<br>Secret inputs come only from `--inputs-file` or the environment, never from arguments, which appear in Job specs. |
| `app:update <slug> <environment> [--release=<version>]` | Like install, from a newer release. It keeps inputs and secrets from the registry entry. Paused apps stay paused, as `tool:update` already behaves. |
| `app:remove <slug> <environment> [--keep-data]` | Deletes what the stored `app.yaml` created, and the Commons tenant unless `--keep-data`. |
| `app:wire <slug> <environment> <capability>` | Runs one `wiring.*` (smtp, oidc, vpn or forward_auth) against the cluster's providers. It does the same as today's `*:wire` commands, generically. |
| `app:validate <path>` | Validates an app folder: schema, placeholders and refused kinds. Used by `larakube-apps` CI. |
| `app:render <path\|slug> --input=… [--output=dir]` | Renders manifests without applying them. Used for diffs and tests. |
| `app:export <tool>` | Writes today's vendor class plus Blade as an `app.yaml` and placeholder manifests, for moving an app. It isn't perfect; it gets close, and a human finishes it. Delete this command once the last movable app has moved. |

**Existing `tool:*` commands accept data apps.**
- Introduce one type for "an installed app": `App\Apps\InstalledApp`. It is backed either by a `ClusterTool` (built-in) or by a stored `app.yaml` (data).
- Change `ToolRegistry` to key entries by slug string. The registry Secret's format must stay readable for entries already on live clusters.
- Make `tool:list`, `tool:show`, `tool:pause`, `tool:resume`, `tool:update`, `tool:outdated`, `tool:remove`, `tool:env`, `tool:secret`, `tool:resources`, `tool:rebind` and backup work through `InstalledApp`.
- `tool:init <slug>` forwards to `app:install` when the slug is a data app, so Desktop's existing calls keep working.
- Never add a second registry.

## Commands that go away

Today each app has its own set of commands, for example `n8n:init`, `n8n:show`, `n8n:logs` and `n8n:remove` in `app/Commands/N8n/`. Some apps have extras: `pocketbase:backup`, `pocketbase:restore`, `pocketbase:shell` and `headlamp:trust`. When an app moves, all of its own commands are deleted, with its folder in `app/Commands/<App>/`. The general commands replace them:

| Per-app command | Replaced by |
|:--|:--|
| `<app>:init` | `app:install <slug>`, also reachable as `tool:init <slug>` |
| `<app>:show` | `tool:show <slug>` |
| `<app>:logs` | **a new `tool:logs [environment] --tool=<slug>`**, built in Phase 1 from `AbstractToolLogsCommand` (following the one-positional `CommandShapeTest` contract). There's no general logs command today. |
| `<app>:remove` | `app:remove <slug>`, also reachable as `tool:remove <slug>` |
| `<app>:backup` / `:restore` | `backup:run` / `backup:restore`, through the app's `backup` section |
| `<app>:shell` | `tool:shell <slug> [component]`, a new general command, if an app needs a shell. Otherwise drop it. |
| anything else (`headlamp:trust`, …) | A Phase 0 verdict for each: it becomes an engine capability used by more than one app, or the app stays built-in. Never keep a stray per-app command for a data app. |

The capability commands, `*:wire`, stay as they are (decision 5).

**For each app that moves:**
- **Find every reference to its commands and update it:**
  - `grep -rn "<app>:" cli desktop cloud docs runner`;
  - Desktop actions;
  - Cloud's `OperationLauncher`;
  - the runner allow-list;
  - `ClusterTool::initCommand()` and similar maps;
  - shell completion;
  - tests.
- **The docs at docs.larakube.app:** each app's page shows the general commands instead, with one line saying "`n8n:show` was replaced by `tool:show n8n`".
- **It's a breaking change under ADR 0025,** because it deletes commands.
  - Commit it as `feat(apps)!: move n8n to a data release`, with a `BREAKING CHANGE:` footer naming the removed commands and their replacements.
  - Before v1 this bumps the minor version, never to v1.0.0.
  - Group a batch's apps into one breaking release, not one per app.
- **The general commands must already cover everything the deleted ones did,** with tests, before the deletion lands.

**Cloud's runner verb stays `cloud:apps:install`.**
- It looks the slug up:
  - a platform component or built-in app runs today's path;
  - anything else runs `app:install` with `--release` and the inputs file Cloud mounts.
- This way the runner allow-list needs no new install verb.
- If you add any new `cloud:*` verb, follow the runner allow-list section in `AGENTS.md` in the same change:
  - `runner/entrypoint.sh`;
  - `runner/scripts/smoke.sh`;
  - `OperationLauncher`.

## Phase 0 inventory

Audited against the live codebase on 2026-12-07:
- **Catalog reality:** `ClusterTool` has **35 cases**, `config('templates.downloadable')` has **36 entries** (`plex` + all 35 `ClusterTool` cases), and `CloudAppsInstallCommand::APPS` has **35 entries** (`plex` + 34 cases; excludes `external-dns`). `office` (Collabora Online) is NOT a `ClusterTool` case — it is component `code` inside `OcisTool` (`drive:office:init`, 195 lines, `k8s/ocis/code.blade.php`).
- **Discrepancies found vs initial notes:** `OutlineInitCommand.php` is 401 lines (not 400); `headlamp`'s extra command signature is `dashboard:trust` (not `headlamp:trust`); `Supabase` and `Wordpress` have no `:logs` command (`wordpress:new` / `wp:new` scaffolds a local Bedrock *project*, not a cluster app); `metabase` and `chatwoot` prompt/store `admin-email` in Secrets without reading it in Blade; `glitchtip` generates `secret-key` dynamically via `Str::random(50)` on every render and hardcodes `admin@larakube.local`; `resume` hardcodes `/0` in `REDIS_URL` without allocating a Redis index.

| App | Init lines | Blade files | Extra cmds | Contracts / procedural steps outside basic `app.yaml` | Phase 0 verdict |
|---|---:|--:|:--|:--|:--|
| **Platform (stays in CLI):** | | | | | |
| `plex` | 647 | 1 (`commons`) | 15 `plex:*` cmds | Postgres, Redis, MySQL/MariaDB, SeaweedFS, Garage, Browserless | **Platform (PHP)** |
| `openbao` | 366 | 10 | `openbao:{seal,unseal}`, `secrets:*` | Auto-init/unseal vault, Raft, ESO CRDs, Reloader, OIDC | **Platform (PHP)** |
| `external-dns` | 508 | 1 (`zone`) | `external-dns:list` (no `:show`) | Interactive Cloudflare API token/zone verification & owner ID | **Platform (PHP)** |
| **Pilots (Phase 1 — simplest existing apps, zero extra PHP commands):** | | | | | |
| `kuma` | 104 | 2 (`ingress`, `shared`) | None | SQLite PVC only; VPN wiring; prints Uptime guide | **Pilot 1** (simplest standalone SQLite PVC app) |
| `umami` | 117 | 2 (`ingress`, `shared`) | None | Postgres only (`db-password`, `app-secret`), VPN | **Pilot 2** (simplest Postgres app) |
| `kutt` | 133 | 2 (`ingress`, `shared`) | None | Postgres, Redis, OIDC, SMTP, white label | **Pilot 3** (full Postgres+Redis+OIDC+SMTP, zero extra cmds) |
| `yopass` | 173 | 2 (`ingress`, `shared`) | None | Hard requires Redis; **optional S3** (`wireOptionalFileStorage` if Commons has SeaweedFS/Garage) | **Pilot 4** (proves `requires.optional: [s3]`) |
| `n8n` | 149 | 2 (`ingress`, `shared`) | None | `--db=postgres\|sqlite`, `HasToolSettings` defaults ConfigMap, `--custom-env[-secret]`, 2 containers (`n8n`+`runners`), SMTP, VPN | **Pilot 5** (proves 3-layer `settings`/`custom_env` + `sqlite_alternative` merge fragments) |
| **Data candidates (Phase 3+):** | | | | | |
| `planka` | 122 | 3 (`ingress`, `planka`, `shared`) | None | Postgres only (`db-password`, `secret-key`), SMTP, VPN, rotatable DB | **Data — Phase 3 wave** (simple Postgres + SMTP proof with zero CLI build) |
| `pocketbase` | 240 | 2 (`ingress`, `pocketbase`) | `pocketbase:{backup,restore,shell}` | Postgres/PVC `/pb_data`, `onBootstrap.pb.js` admin seeding, multi-instance collision check (`DataTool`), `ssoLicenseCaveat`, `data:wire`, 6 OpenBao keys | **Data — Phase 3 wave** (keep 3 operational cmds in PHP; needs `DataTool` collision + `data:wire` metadata) |
| `headlamp` | 102 | 2 (`ingress`, `headlamp`) | `dashboard:trust` | Creates 2 `ClusterRoleBinding`s; conditional OIDC secret from `sso` state; VPN; components | **Data** (with `exceptions: [ClusterRoleBinding]`; keep `dashboard:trust` in PHP) or **Built-in** |
| `windmill` | 137 | 2 (`ingress`, `shared`) | None | `--db=postgres\|sqlite`; 3 containers (`server`, `worker`, `lsp`); runs `psql` on Commons Postgres to create shared `windmill_admin`/`windmill_user` roles | **Data** (needs `requires.postgres.roles` post-DB hook) |
| `erpnext` | 139 | 2 (`ingress`, `erpnext`) | None | MariaDB + Redis + OpenBao; ConfigMap `bootstrap.sh` + `sync-wiring.py`; `bootstrap` initContainer (`bench new-site`); 5 containers (`backend` consumes `LARAKUBE_OIDC_*`/`SMTP_*`) | **Data** (needs `requires.mysql`, multi-container `sync-wiring`, ConfigMap scripts) |
| `vaultwarden` | 139 | 2 (`ingress`, `shared`) | None | Optional Postgres (`sqlite_alternative`); hashes `plain-token` with `PASSWORD_ARGON2ID` for `admin-token`; OpenBao `postgresql://` template | **Data** (needs `secrets.kind: argon2id`, optional DB, DSN secret template) |
| `metabase` | 153 | 2 (`ingress`, `shared`) | None | `--no-plex` (SQLite vs Postgres), VPN, white label (`admin-email` currently unused in Blade -> `admin: first_signup`) | **Data** |
| `resume` | 154 | 2 (`ingress`, `shared`) | None | Postgres, S3 (`STORAGE_BUCKET`), Chrome env, OpenBao (fix unused/hardcoded Redis `/0` on export) | **Data** |
| `chatwoot` | 155 | 2 (`ingress`, `shared`) | None | Postgres, Redis, S3, SMTP, white label, components (`admin-email` unused in Blade + signup disabled -> confirm `admin` setup before move) | **Data** |
| `sendrec` | 175 | 2 (`ingress`, `shared`) | None | `--allow-registration` toggle, Postgres + S3 (internal + public URLs), OpenBao, **`UsesForwardAuth`** (`sso-forwardauth` Traefik middleware on Ingress) | **Data** (needs `wiring.oidc.mode: forwardauth`) |
| `documenso` | 180 | 2 (`ingress`, `shared`) | None | Postgres + S3 + `RenderDriver::HEADLESS_CHROME`; generates 2048-bit RSA + self-signed X.509 cert + PKCS#12 binary `cert.p12` | **Data** (needs `secrets.kind: pkcs12` + `requires.headless_chrome`) |
| `twenty` | 195 | 2 (`ingress`, `shared`) | None | 2 Deployments (`server` + `worker`, shared secret), sequential rollouts, Postgres + Redis + S3 (internal + public), OpenBao | **Data** (needs ordered multi-deployment wait) |
| `teable` | 204 | 2 (`ingress`, `teable`) | None | **2 S3 buckets** (`public`, `private`), `database-url` DSN secret, OpenBao template, OIDC, SMTP, VPN | **Data** (needs multi-bucket `requires.s3` + DSN template) |
| `penpot` | 215 | 2 (`ingress`, `shared`) | None | 3 Deployments (`backend`, `frontend`, optional `exporter` via `--with-exporter`), `ReconcilesPenpotFlags::ensureDesignBaselineFlags()` (also mutated by `sso:wire` and `mail:wire`) | **Data** (needs declarative `PENPOT_FLAGS` composer) or **Built-in** |
| `directus` | 241 | 2 (`ingress`, `directus`) | None | Multi-instance (`DataTool`), collision check, 7 OpenBao secrets, `ssoLicenseCaveat`, `oidcEnv.string_cast: [client_id]`, `data:wire` | **Data** (needs `string_cast` + `DataTool` collision + `data:wire` metadata) |
| `glitchtip` | 241 | 2 (`ingress`, `shared`) | None | `--no-plex` bundles Postgres+Valkey; deletes immutable `job/migrations` before apply; sequential Job->Deployment waits; `smtp+ssl://` DSN in `MailWireCommand`; fix Blade `Str::random(50)` | **Data** (needs pre-apply Job cleanup, Job wait, `smtp` DSN format) |
| `wordpress` | 286 | 2 (`ingress`, `wordpress`) | `wordpress:new` *(project cmd; no `:logs`)* | `--db=sqlite\|mysql`, multi-instance collision check, 4 `initContainers` (downloads SQLite plugin zip from wordpress.org), `ssoLicenseCaveat`, `data:wire`, `:show` creds | **Data** (with `db_engine: [sqlite, mysql]` + `initContainers`; keep `wordpress:new` in PHP) |
| `ocis` *(+ `office`)* | 247 | 4 (`ocis`, `csp`, `code`, `ingress`) | `drive:ext:{add,remove,show}`, `drive:office:init` | `--db=postgres\|sqlite`, `CSP_CHECKSUM` ConfigMap, live `code` (Collabora) detection, `public_client` OIDC + post-logout URIs, post-rollout extension `unzip`, custom `OcisRemoveCommand` protects encryption keys | **Built-in** (stay PHP in Phases 1–4 until extension/companion hooks & key-safe remove exist) |
| `outline` | 401 | 2 (`ingress`, `shared`) | None | Cannot boot without OIDC: inline Zitadel self-wire OR interactive 5-field external OIDC prompts | **Data** (needs `wiring.oidc.required: true` + `external` OIDC provider source; moves out of Built-in once engine supports it) |
| `supabase` | 341 | 6 (`core`, `db`, `gateway`, `ingress`, `optional`, `partials/wait-for-db`) | `supabase:functions:*`, `supabase:mcp` (no `:logs`) | `SupabaseKeys` (HS256 + EC P-256 JWK + ES256 + `sb_*` keys), embedded config stubs, `--no-*` cleanup deletes, `psql` `pgvector` + read-only role | **Built-in** |
| **Built-in Cluster Services (8):** | | | | | |
| `zitadel` | 327 | 4 | `sso:*` | Core OIDC broker, `CREATEDB`, `pat-reader` sidecar PAT capture, REST SMTP | **Built-in (PHP)** |
| `forgejo` | 449 | 2 | `git:login` | 2-pass apply, `su-exec git forgejo` pod CLI (`UsesCliOidc`), SSH LB ports | **Built-in (PHP)** |
| `grafana` | 479 | 4 | None | Destructive confirm on `--no-logs`/`--no-traces` PVC, dashboard JSON sync, Promtail `DaemonSet`+`ClusterRole`, `host:port` SMTP | **Built-in (PHP)** |
| `livekit` | 144 | 3 | `meet:wire`, `meet:unwire` | `hostPort` 7881/7882, firewall ports, consumer key registry | **Built-in (PHP)** |
| `matrix` | 563 | 9 | `chat:{room,use-mas,user}` | `mas-config-gen-*` pod, `ConfiguresViaConfigFile` (`homeserver.yaml`), custom SSO/SMTP/Meet wiring | **Built-in (PHP)** |
| `stalwart` | 729 | 2 | 20+ `mail:*` | Post-rollout JMAP/REST provisioning, Cloudflare DNS checks, mail ports | **Built-in (PHP)** |
| `bulwark` | 196 | 2 | None | Requires `Stalwart`; mutates Stalwart JMAP CORS + restarts `stalwart` | **Built-in (PHP)** |
| `netbird` | 953 | 6 | `netbird:*`, `vpn:*` | Interactive TLS/DoH waits, `/api/setup`, PAT adoption, VPN client + split-DNS | **Built-in (PHP)** |

### Phase 0 findings: engine capabilities and extra command verdicts

- **Extra per-app commands verdict:** Keep operational/project commands that mutate runtime state outside manifests in PHP (`dashboard:trust`, `pocketbase:{backup,restore,shell}`, `wordpress:new`, `drive:ext:*`, `drive:office:init`, `supabase:functions:*`, `supabase:mcp`, and all built-in service commands under `chat:*`, `netbird:*`, `mail:*`, `openbao:*`, `external-dns:list`). All `:init`, `:show`, `:logs`, `:remove` commands on moved apps are deleted in favor of `app:install` / `tool:init`, `tool:show`, `tool:logs`, `app:remove` / `tool:remove`, `tool:shell` (optional generic exec), and `backup:run` / `backup:restore`.
- **New `app.yaml` capabilities required before migrating specific Data apps (not needed for the simplest Phase 1 pilots `kuma`, `umami`):**
  1. `settings` & `custom_env` 3-layer env contract (`${name}-defaults` ConfigMap → `${name}-custom` ConfigMap/Secret → LaraKube-managed inline `env:`, plus `--custom-env` / `--custom-env-secret`): needed by `n8n` (Pilot). Migrating any app requires a mandatory per-app env var audit into Layer 1 (`settings`/`env`) vs Layer 3 (inline `env:`), `AppSchema` validation ensuring `${name}-custom` is mounted in `envFrom` without Layer 1 keys shadowed inline, and exposing `tool:env` / `tool:env:set` in Cloud alongside CLI & Desktop.
  2. `secrets.kind` additions: `argon2id` (`hash_of` key, for `vaultwarden`) and `pkcs12` (2048-bit RSA + self-signed X.509 + P12 passphrase, for `documenso`).
  3. `requires` extensions: `mysql` (`erpnext`, `wordpress`), `headless_chrome` (`documenso`), `optional: [s3]` (`yopass`), multi-bucket named S3 (`teable`), internal + public S3 endpoint placeholders (`twenty`, `teable`, `sendrec`), `sqlite_alternative` (`n8n`, `windmill`, `metabase`, `vaultwarden`, `wordpress`), and PostgreSQL `roles` (`windmill_admin`/`windmill_user` for `windmill`).
  4. `wiring` extensions: provider-agnostic OIDC (`zitadel` or `external` via `/.well-known/openid-configuration` discovery + `--inputs-file`) and `wiring.oidc.required: true` (`outline`, plus Okta/Auth0/Keycloak across all OIDC apps), `wiring.oidc.mode: forwardauth` (`sendrec`), `wiring.oidc.string_cast` (`directus`), `wiring.smtp.format: email_url` (`glitchtip`), multi-container targeting (`erpnext` `backend`), and declarative flag composition (`penpot`).
  5. Workload lifecycle extensions: ordered multi-workload rollouts + pre-apply `Job` replacement (`glitchtip`, `twenty`, `erpnext`), plus `exceptions: [ClusterRoleBinding]` if `headlamp` moves.
  6. Shared data-engine metadata: `multi_instance_group: data` (namespace & slug collision check across `pocketbase`/`directus`/`wordpress` + `data:wire` URL template).
- **Schema details:** See [`cli/docs/apps/app-yaml.md`](../../docs/apps/app-yaml.md) and [ADR 0048](../../docs/decisions/0048-apps-are-data.md).

### Phase 0 guardrails (pre-Phase 1 invariants)

1. **Lean registry + per-instance ConfigMap:** Store only lean index metadata in `larakube-tools-registry`, and store the verified `app.yaml`, signature info, and applied resource ref list in `${name}-app-spec` ConfigMap inside `${namespace}` (avoids Kubernetes' 1 MiB Secret limit).
2. **Golden Adoption Diff Test:** Require a Pest test comparing old Blade vs `app:render` for both default and `--domain=` instances (matching immutable `selector.matchLabels`, PVCs, Secrets, OpenBao keys, and Commons DB/bucket names) before deleting any app's PHP/Blade code.
3. **Safe resource pruning:** On `app:update`, prune removed stateless resources (`Deployment`, `StatefulSet`, `Service`, `Ingress`, `ConfigMap`, `Job`) via `${name}-app-spec`; hard-block automatic pruning of `PersistentVolumeClaim` and `Secret`.
4. **Engine-generated Ingress & strategic-merge fragments:** Generate `Ingress` directly from `hosts:` (`vpn_only`, `proxied`, `aliasHosts`, `forward_auth`) and support `patch: true` strategic-merge fragments so variants never duplicate whole Deployments.
5. **External OIDC Redirect URI preview:** Require `wiring.oidc.redirect_path` so Cloud, Desktop, and CLI compute and show `https://<host><redirect_path>` with a copy action above `Issuer URL` / `Client ID` / `Client Secret`.
6. **Frozen JSON contracts:** Add contract tests freezing `tool:list --json`, `tool:show --json`, `tool:env --json`, and `tool:catalog --json` for Desktop (`ToolCatalog`) and Cloud (`InstallableApps`) compatibility.
7. **Hygiene, safety & local authoring:** Mount runner `--inputs-file` from a short-lived Secret/`tmpfs` (never logged, deleted on completion), add `breaking`/`upgrade_notes` for pre-upgrade backup prompts, support `app:install --path=./apps/<slug>` for local authoring, and classify custom env keys via ADR 0042.
8. **Provider-abstracted backing services:** Record active per-instance `bindings.<service>` (`commons` or `external`) in `${name}-app-spec`, ban hardcoded `*.svc.cluster.local` hostnames in manifests when `requires.<service>` is declared, and expose `${requires.<service>.ssl_mode}`, `ssl_enabled`, and `url` so apps graduate from Plex Commons to AWS RDS / external Redis / external S3 with zero manifest changes (`app:remove`, `backup:run`, and `secrets:wire` never drop or mutate external providers).

## Phases, with stopping points

Each phase ends with:
- the full test suite in each repo touched, green through the commit hooks;
- a commit;
- a short report in this file's "Progress" section.

At the points marked **STOP**, wait for the owner before going on.

### Phase 0: inventory, ADR and schema (CLI only, no behaviour change)

1. **Fill in and correct the inventory table above.** For each app, list every step in its init and wire commands that isn't in the `app.yaml` table, and give each a verdict.
2. **Write ADR 0048 and add it to the index.**
3. **Write the `app.yaml` schema** as `cli/docs/apps/app-yaml.md`, with a full example for n8n.
4. **STOP:** the owner reviews the table, the ADR and the schema.

### Phase 1: engine and pilots (CLI, plus `larakube-apps`)

1. **Add the engine:**
   - `App\Apps\AppSchema`, `ManifestRenderer` and `InstalledApp`;
   - the `app:*` commands;
   - the `ToolRegistry` change to keys by slug;
   - the new general `tool:logs` (and `tool:shell` if Phase 0 finds an app that needs it);
   - the `tool:*` changes.
2. **Add `app:export`.** For each pilot, run it, finish the output by hand, and put the result in `larakube-apps/apps/<slug>/`.
3. **Prove the export matches the Blade output.** For each pilot, a Pest test renders the Blade output and the data release for the same fixed inputs, and compares the parsed YAML documents (order-insensitive). Name differences fail the test. Label and annotation additions are allowed, and must be listed in the test.
4. **Move the pilots:**
   - publish each pilot from `larakube-apps` to **staging Cloud only**;
   - then, in one CLI change per pilot, delete its enum case, vendor code, `ToolInitSpec` entry, Blade folder and `downloadable` entry, and **all of its own commands** (see "Commands that go away"), after updating every reference to them;
   - remove it from `CloudAppsInstallCommand::APPS`.
5. **STOP:** the owner runs `./build`, then the live checks under "Verification", on their test cluster.

### Phase 2: Cloud installs from the catalog

1. **Install requests:**
   - `OperationLauncher` sends `--release=<version>` (the release Cloud picked) and an inputs file mounted from a Secret, instead of the fixed flag list;
   - built-in apps keep today's flags.
2. **The install form comes from the release's `inputs`.** `InstallableApps` and the install drawer drop the per-app hard-coding, and `AppFootprintResolver` reads `components` and `saves_memory_mb`.
3. **Credentials come from `access`,** and replace the per-app capture in `CloudAppsInstallCommand`.
4. **Delete `CloudAppsInstallCommand::APPS`** once nothing reads it.
5. **Desktop's Apps page lists data apps** from the cached catalog through `tool:catalog --json`. The CLI includes them in that output, so Desktop needs no new mechanism.
6. **STOP:** the owner tests install, pause, update and remove for one pilot on cloud.test with the dev runner.

### Phase 3: Zero-CLI-commit release proof & next simple wave (`planka`, `pocketbase`)

1. **Prove zero-CLI-commit publishing on a simple known app (`planka` / `kuma` bump):** Publish a minor image/release update (and then the simple `planka` wave) as a `larakube-apps` release + Cloud catalog update with **no LaraKube CLI commit and no runner rebuild**.
2. **Move `planka` and `pocketbase`:** Export, prove golden YAML parity against Blade + live installs, publish, then remove `planka` and `pocketbase`'s `:init`/`:show`/`:logs`/`:remove` scaffolding (keeping `pocketbase:{backup,restore,shell}` in PHP).
3. Any net-new catalog app (like Hermes later on) follows this exact verified pipeline once `larakube-apps` and Cloud publishing are battle-tested.

### Phase 4: move the rest

1. **Move apps in batches of up to five,** simplest first, following the corrected Phase 0 table.
2. **Each batch:**
   - exports;
   - proves the export matches the Blade output;
   - publishes;
   - deletes the apps from the CLI, including all of their own commands, in one breaking release;
   - gets an owner live check before the next batch.
3. **Add engine capabilities** as batches need them, each with its own tests.
4. **When the last movable app has moved:**
   - delete `app:export`;
   - delete the Blade-to-release parts of `ReleaseManifestBuilder`;
   - stop running the CLI's `templates.yml` for apps.

### Phase 5: community submissions

`community-apps-store.md` steps 1 to 3 (publisher teams, submission pipeline, review queue) build on this format unchanged. Community releases are signed with the store key and get the stricter validation: no `exceptions:`.

## Adopting live installs

Pilots and later batches are already running on live servers, for example `luchtech-vps`.

1. **Check before an app's CLI code is deleted:**
   - run `app:render` for the live install's inputs, read from its registry entry and Secrets;
   - compare with `kubectl get -o yaml` of the live objects (read-only);
   - the names and Secret keys must match.
2. **Then the owner runs `app:update` on that server.** It must:
   - replace the registry entry with a data-app entry;
   - change no Deployment spec beyond images and labels;
   - keep all data.
3. **No migration code.** If something doesn't line up, fix the release so it does.

## Release order (never break production)

Production runs the bundled templates today and stays that way until a pilot moves. For each moved app, in this order:

1. **Publish the data release** to staging, then to production Cloud.
2. **Ship Cloud** with Phase 2's catalog-driven install. The owner deploys Cloud; agents never push Cloud.
3. **Push and publish the runner** whose CLI can `app:install`.
4. **Release the LaraKube CLI** version that deletes the app's code.

Until step 4, the old built-in path keeps working, so a half-finished rollout never strands an app.

## Working alongside other plans

- **Guest isolation** (`guest-isolation-on-shared-servers.md`):
  - it resolves a guest's namespace "beside `ClusterTool::namespace()`";
  - `app:install` and `InstalledApp` must use that same resolver, so `--guest` works for data apps without extra code;
  - whichever lands second adapts to the first.
- **Shared-server trials** (`cloud/plans/active/shared-server-trials.md`): pause and resume (the LaraKube Go CLI's `app pause` and `app resume`) must work for data apps through `InstalledApp`. Add a test for each.
- **Backup by declaration** (`backup-per-tool-declaration.md`): its declaration becomes `app.yaml`'s `backup` section. Build it there, not twice.

## Rules for whoever builds this

- **`./build`:** never run it. The owner runs it.
- **Tests:**
  - the whole suite before saying a phase is done;
  - never `--no-verify`;
  - never PHPStan on a subset of files;
  - Cloud tests run on the host, never in a pod;
  - one heavy process at a time.
- **Clusters:**
  - no ad-hoc `kubectl` changes to any cluster (read-only checks are fine);
  - never hand-edit `.larakube.json`.
- **Cloud repo:**
  - commit on `develop`, then `git checkout main && git merge --ff-only develop && git checkout develop`;
  - don't push Cloud.
- **CLI and runner:** follow their own branch and release rules. Conventional Commits:
  - `feat(apps): …` for the engine;
  - `feat(apps)!: …` with a `BREAKING CHANGE:` footer for moving an app, because it deletes that app's commands.
- **Writing:**
  - no real customer or partner names in code, docs or commits;
  - Cloud's user-facing text uses plain words;
  - every labelled control gets an icon;
  - never a native `<select>`.
- **Before committing,** check `git status`: other agents may be editing the same repos.

## Verification

- **Phase 0:** the owner approves the table, the ADR and the schema.
- **Phase 1, in tests:**
  - for each pilot, the Blade output and the data release render the same;
  - `app:install` run twice changes nothing;
  - `app:validate` refuses each forbidden kind;
  - every `tool:*` command handles a data app and still handles a built-in app (regression tests);
  - for each moved app, `php larakube list` shows none of its own commands, and nothing in `cli/`, `desktop/`, `cloud/` or `runner/` still calls them;
  - non-interactive runs without a required input fail with `MissingFlagException`.
- **Phase 1, live, run by the owner on their test cluster through official commands only.** For each pilot:
  - fresh install from a runner image built without its Blade folder;
  - re-run;
  - pause and resume;
  - update;
  - backup;
  - remove;
  - adopt an existing install made by the old code.
- **Phase 2:** install, pause, update and remove for a pilot from cloud.test end to end. The install form is built from the release.
- **Phase 3:** `planka` and a pilot image bump install/update from Cloud with no LaraKube CLI commit or runner rebuild (`pocketbase` moves next in the same wave).
- **Every phase:** full suites in `cli/` and `cloud/` (and `runner/` smoke) are green.

## Supersedes

These are kept as background:
- `cluster-tool-marketplace.md`, `remote-template-registry.md` and `cloud/plans/active/cloud-catalog-and-entitlements.md`: their download and signing parts are built, and their "community apps are data" idea is decision 1 here.
- `community-apps-store.md` step 4 (the generic installer): this plan. Its steps 1 to 3 stay there.
- `handoff-cloud-template-catalog-apps.md` and `cloud-template-catalog-next-steps.md`: finished or replaced. The bundled-fallback approach ends here.

## Progress

- [x] Phase 0: inventory, ADR 0048, and `app.yaml` schema (`2026-12-07` — audited all 35 `ClusterTool` cases + `plex` + `office`, wrote `cli/docs/decisions/0048-apps-are-data.md` and `cli/docs/apps/app-yaml.md`, including external OIDC, 3-layer env contract, 7 pre-Phase-1 guardrails, and simplified pilot order `kuma`/`umami`/`kutt`/`yopass`/`n8n`, awaiting owner review before Phase 1).
- [ ] Phase 1: the engine and the pilots (`kuma`, `umami`, `kutt`, `yopass`, `n8n`) (CLI, plus `larakube-apps`)
  - [x] Phase 1A (`2026-12-08`): `AppSpec`, `AppSchema`, `ExpressionEvaluator`, `ManifestRenderer`, `AppSpecStore`, `InstalledApp`, slug-aware `ToolRegistry`, `app:validate`, `app:render`, `tool:logs`, and `kuma` Golden Adoption Diff tests (`08821fc3`).
  - [x] Phase 1B (`2026-12-08`): `AppLifecycleManager`, `AppSecretGenerator`, `OidcDiscovery`, `InputsParser`, `app:install`/`update`/`remove`/`wire`/`export`, `InstalledApp` support in `tool:*` commands, frozen JSON contracts, and 5-pilot Golden Adoption Diff tests (`4cae1a0d`).
  - [x] Phase 1C (`2026-12-08`): `tool:show`/`tool:rebind`/`tool:catalog` data-app support, self-contained `AppSpecStore` manifest storage, `cloud:apps:install` data-release delegation, real `larakube-apps` repository (`kuma`, `umami`, `kutt`, `yopass`, `n8n` + `validate.yml`), and real-package Golden Adoption Diff tests; legacy pilot PHP/Blade classes stay intact until Phase 2 lands Cloud's `app.yaml` `ReleaseImporter` and staging publish.
- [x] Phase 2 (`2026-12-08`): Cloud installs from the catalog (`4135100` in `cloud/`, `923c4821` & `04aa42f2` in `cli/`) plus Cloud Admin Filament release authoring, OpenBao signing (`0e41590`), sidebar/dashboard/tabbed authoring UX (`700701b`, `b1f3c6a`, `355de38`), OpenBao `platform/*` policy fix (`cc65995`), and Horizon `256` MB master `memory_limit` fix (`ba3bc0a`). Official app packages now live in `cloud/database/data/apps/` (`OfficialPilotReleasesSeeder` + `catalog:seed-pilots`), retiring the separate local `larakube-apps` repo. First live `kuma` install (`01m9ah8fnzr9aqze1b078fwdzn`) & remove (`01m9azn7h1mzy9m5ed1t5f41z1`) succeeded on `hello-cloud` (`cloud-local`).
- [x] Rollout (`2026-12-11`): signed pilots live on staging and production, runner trust labels, sodium-free verification (LaraKube CLI v0.37.1), Kuma installed from a signed release on production. Details in the handoff below.
- [ ] Commons allocation in `app:install`: first version committed (`30e8ab30`); handlers, per-app Valkey logins and engine choice next (see `data-app-commons-allocation.md`).
- [x] Batch 1: `planka`, `metabase`, `chatwoot`, `resume` are packages in `cloud/database/data/apps/` (see `data-app-commons-allocation.md`).
- [x] Supabase and Vaultwarden are packages in Cloud, and their built-in code is gone from `develop` (plan: `cloud/plans/active/supabase-as-data-app.md`). New engine pieces: signing secret kinds, `files:` folder sets, literal `${...}` in package files, StatefulSet volume cleanup.
- [x] `app:install` refuses a host another app, instance or project already serves, so no package needs its own collision check.
- [x] `pocketbase`, `directus`, `twenty` and `glitchtip` are packages in Cloud, and their built-in code is gone, with `data:wire`/`data:unwire` and the `pocketbase:backup`/`restore`/`shell` commands. Twenty's worker waits for the server; GlitchTip's migrations Job is named per release and removes itself. Directus ships without SSO wiring: since version 12 its SSO needs a paid licence key. `wiring.smtp` mode `email_url` now also writes the sender address.
- [x] `wordpress` is a package in Cloud, with SQLite on its volume or MySQL/MariaDB on the Commons (`requires.database.engines`). Its SQLite plugin is pinned and checked against a SHA-256 instead of downloading "latest" on every start. `wordpress:init`/`show`/`remove`, `DataTool` and the shared `DATA` slot are gone; `wordpress:new` (projects) stays.
- [x] Packages can declare several buckets under one key (`requires.s3.buckets`, optionally `public`); see `docs/apps/app-yaml.md`. `teable` is a package using it (its public bucket is now publicly readable, as Teable's docs require; the built-in never did that), and its built-in code is gone. Next to use it: `forgejo` (storage, packages, LFS).
- [x] `forgejo` is a package (16.0.7: server with a setup init container, Actions runner on rootless Podman, three buckets, HTTPS-only git), live-tested on Kiri; its built-in code is gone. Packages now declare `provides:` (`container_registry`, `git_forge`), and deploy pull secrets, `cloud:configure`'s CI login, `git:login` and `about` find the forge through it instead of the built-in. The in-pod SSO path (`forgejo admin auth add-oauth` from `sso:wire`) went with it: the package's setup step reads the SSO secret instead. Desktop's Forgejo quick-launch must move to the Cloud package before release.
- [x] `windmill` is a package (1.908.1, LSP 1.603.4), live-tested on Kiri (job ran, LSP WebSocket upgrades); its built-in code is gone. New engine pieces: `requires.database.roles` (shared NOLOGIN Postgres roles, `<slug>_` names only, never a login role) and per-path Service ports in `hosts.paths`. The built-in left Windmill's default `admin@windmill.dev` / `changeme` superadmin in place and never routed `/ws/` to its LSP; the package creates the admin from the installer's email through `SUPERADMIN_SECRET`, deletes the default account, and routes the LSP.
- [x] `sendrec` is a package (v1.98.1). Public sign-up is off; a setup sidecar (Postgres client image) adds the administrator with a pgcrypto bcrypt hash once SendRec has migrated. SendRec now has native OIDC (`/api/auth/sso/oidc/callback`), so SSO is wired in the app rather than through the forward-auth gate the built-in used. SendRec publishes **amd64 only**, so it can't run on an arm64 dev cluster such as Kiri; it was tested in Docker under emulation (migrations, admin login 200, sign-up 403, existing bucket used without CreateBucket).
- [x] `outline` is a package (1.13.0), live-tested on Kiri with a placeholder OIDC client (boot, migrations, Redis, SSO redirect to the right callback). Sign-in and uploads need a real identity provider, so they're for the user's live test. Fixed on the way: an `--inputs-file` without an `inputs:` section treated its `oidc` (and, for app:install, `bindings`) section as inputs.
- [x] `documenso` is a package (v2.22.0: v2.23.0 is released but has no image yet), live-tested on Kiri: admin sign-in with the ADMIN role, email sign-up refused, Commons Chrome reachable from the pod, Documenso's own P12Signer loads the certificate, re-install idempotent. Email sign-up is off (the built-in left it open to anyone) and telemetry is off. Engine pieces: `requires.headless_chrome` (bound by cluster IP), `well_known`/`callback_url` OIDC values for data apps, and a defaults checksum on pod templates so a changed default restarts pods. Sealing a real document is for the user's live test. Desktop's Plex topology marked Documenso as needing the renderer (`requiresRender`); data apps that need Chrome aren't marked yet.
- [x] `headlamp` is a package (v0.46.0, up from v0.29.0), live-tested on Kiri: the page loads and reaches the API in-cluster, the placeholder OIDC client switches it to single sign-on with the right callback and `groups` scope, and removal deletes both ClusterRoleBindings. Its bindings use the official `exceptions:` entry. Sign-in needs the `headlamp-admin` role (was `dashboard-admin`), bound as the group `-headlamp-admin`. `dashboard:trust` stays in the CLI and finds the app through the new `provides: kubernetes_login`. The unused `--app-name`/`--logo-url` flags are gone.
- [x] Role-gated sign-in for data apps: `wiring.oidc.rbac_roles` was documented but never applied, so Outline, Documenso and Vaultwarden from Cloud admitted everyone in the Zitadel organisation. `sso:wire` now gives such an app its own project with the role check on, and `sso:grant`/`sso:revoke`/`sso:org-grant` find its roles. Live servers: re-run `sso:wire` for those apps, then `sso:grant`.
- [x] `erpnext` is a package (v16.62.0: v16.63.0 has no arm64 image yet), tested in Docker against MariaDB 11.8 and Valkey 9.2.2 with logins scoped as the Commons scopes them (Kiri had no memory to spare): site creation, migrate on restart, Administrator sign-in, websocket, worker, scheduler, the SSO button's authorize URL and callback, mail settings, and SSO turning off when unwired. Fixed on the way: the Social Login Key's name must match its provider name (the redirect path depends on it); the SMTP login went to a field ERPNext ignores; a mail server ERPNext can't reach rolled back SSO too; RQ's worker crashed on the Commons refusing CLIENT LIST, now shimmed inside the package rather than loosening the Commons. Real Zitadel sign-in and sending mail are for the user's live test.
- [x] `penpot` is a package (v2.20.0, up from the built-in's 2.17.2), tested in Docker against Postgres, Valkey with a scoped login, SeaweedFS and Mailpit: migrations, the administrator created once through Penpot's local admin port (sign-up is closed), password sign-in, an upload stored in S3 and served back, team invitation mail, and the SSO button's discovery and callback. The start script rebuilds `PENPOT_FLAGS` from what's wired on every start, which retires ADR 0013's CLI code. Found on the way: 2.20's exporter won't start without the secret key, and its web server and app server both stop unless the new admin console is turned off. The built-in used storage and userinfo setting names Penpot had renamed. Real Zitadel sign-in is for the user's live test.
- [x] `ocis` is a package (8.2.4, up from the built-in's 8.0.6; plan: [ocis-package](ocis-package.md)), tested in Docker against SeaweedFS: upload to S3, extensions checked by SHA-256 (a tampered zip is refused and oCIS still starts), SSO wiring and CSP, and office end to end through Collabora 26.04.6. New engine pieces: a second hostname (`hosts[].subdomain`, `service`, `when`), and browser-app sign-in (`public_client`, `extra_redirect_paths`, `post_logout_redirect_paths`). Roles come from the flattened `groups` claim through oCIS's own role mapping, which retired the `flattenOcisRoles` Action and `ssoAdminRoles()` with `sso:wire --admin-email`; the roles are now `ocis-admin`, `ocis-space-admin` and `ocis-user`. Office and extensions are inputs, so `drive:*`, the `drive` suite of `cloud:suite:run` and Cloud's experimental Drive page are gone; Cloud needs a general screen to change an installed app's inputs. Real Zitadel sign-in and editing in the browser are for the user's live test.
- [x] `bulwark` is a package (1.22.2, up from the built-in's 1.7.8), tested in Docker: boots on a fresh volume with the pod's group, skips the setup wizard, admin sign-in accepts the right password and refuses a wrong one, and survives a restart. The Stalwart address is an input until Stalwart is a package with a `provides` kind. Turning on Stalwart's cross-origin setting moved into `stalwart:init`, which writes it and restarts mail only when it is off, so the package never reaches into another app. Bulwark's OAuth sign-in is left off: Stalwart would have to trust the identity provider first.
- [x] Engine gaps before the rest ([package-engine-gaps](package-engine-gaps.md), ADR 0054): one validator for Cloud and the CLI, `requires.app`, `ports:`, `setup:` steps, platform-only exceptions. LiveKit, Grafana, Matrix, Stalwart and NetBird are now packages in `cloud/database/data/apps/`, and built-in `livekit` and `grafana` are removed from the CLI (`meet:wire`/`unwire` and `LaravelFeature::MEET` resolve `provides: sfu`, while `DeploysMonitoringExporters`, `PlexService`, and `InteractsWithMonitoring` resolve `provides: monitoring`).
- [ ] Phase 3: Zero-CLI-commit release proof (Kuma image bump from Cloud Admin).
- [ ] Platform split (plan: [platform-split](platform-split.md)): Milestone 0 (critical platform update gate, headless `app:install`, shared `ClusterRole` safety, Cloud critical badge/warning) and Milestone 1 (`external-dns` signed package + operational `dns:init`/`dns:list`/`dns:remove`, removing `ClusterTool::EXTERNAL_DNS`) complete; Desktop caller update and Zitadel / OpenBao / Plex Commons next.
- [ ] Phase 4: move the rest
- [ ] Phase 5: community submissions

---

## Handoff: Current State & Remaining Steps (2026-12-11)

### Live state

- **Staging and production run the signed-release path.** The five pilots are published on both, signed with `staging-2026-12-11` / `production-2026-12-11`; the `-2026-11` keys are revoked.
- **LaraKube CLI v0.37.1** is the stable runner on production. It trusts `production-2026-11` and `production-2026-12-11`, and verifies signatures without the sodium extension.
- **Kuma** installed twice from a signed release on production (`demo-server`). It is the only pilot installed live through `app:install`.
- The "Untrusted signing key" handoff is resolved: see [`apps-as-data-untrusted-key-handoff.md`](apps-as-data-untrusted-key-handoff.md).

### Gap found: `app:install` never allocates Commons resources (blocks every app that needs Postgres, Redis or S3)

**Plan:** [`data-app-commons-allocation.md`](data-app-commons-allocation.md) covers this gap and batch 1.

- `requires.postgres|redis|s3` with `source: commons` only feeds placeholders (`${requires.postgres.database}` and so on). Nothing creates the Commons database and login, the Redis index, or the bucket.
- `AppInstallCommand` takes bindings only from `--inputs-file`, and Cloud sends none. The built-in commands allocate through `InteractsWithPlex::allocateDatabase()` / `PlexService::allocateRedisIndex()`.
- So Umami, Kutt, Yopass and n8n would install from a signed release and then fail to connect. Their parity tests pass because they compare manifests only.
- **Fix, before batch 1:**
  1. In `AppLifecycleManager` (install and update), for each `requires.*` with `source: commons`: ensure the Commons service is running, then allocate idempotently, reusing an existing database password (from the app's credentials Secret or OpenBao) before generating one, as `*:init` commands do.
  2. **Names must match the built-in commands** (`ToolInstance::database()`, e.g. `tasks_planka`, and the built-in Redis tenant), so adopting a live install made by the old code finds its data. Today the renderer defaults to `<slug>_<instance>`. Decide one rule and record it in ADR 0048: the package declares its database and tenant names (for example `requires.postgres.databases: [tasks_planka]`), and the renderer uses them.
  3. Write the resulting bindings into the install record (`meta.bindings`), so `app:update` and `app:remove` (which drops Commons tenants) use the same names.
  4. Tests: allocation is idempotent, keeps an existing password, uses the declared names, and every pilot's binding matches its built-in names.
  5. Owner live check: install Umami from Cloud on a test server, log in, remove it.

### Batch 1 (after the gap is fixed)

`planka`, `metabase`, `chatwoot`, `resume`: they need Postgres, Redis or S3 and SMTP/OIDC/VPN wiring, all of which the engine already expresses. For each:
1. Add `cloud/database/data/apps/<slug>/` (app.yaml with pinned digests, manifests with placeholders), keeping the built-in image version.
2. Add it to the CLI parity test (`PilotGoldenAdoptionDiffTest`, the real-package dataset).
3. Deploy Cloud; the seeder publishes it.
4. Owner live check on production: install, open, remove.

Notes for this batch:
- Planka has SMTP wiring and **no OIDC**: Planka moved SSO to its paid edition in v2.2.0 (see `TaskTool`).
- Vaultwarden waits for an engine capability: its admin token must be stored argon2id-hashed (`secrets.kind: argon2id`).
- Pocketbase (the plan's Phase 3 partner) waits for `DataTool` collision checks and `data:wire` metadata.

### Still open from Phases 1 and 2

- Retire the five pilots' legacy PHP and Blade code (step 3 of the earlier list): only after the Commons gap is fixed and each pilot has been installed live through `app:install`.
- Phase 3's zero-CLI-commit proof: publish a Kuma image bump from Cloud Admin with no CLI commit or runner rebuild.

### Operational reminders

- **Never run `./build`** in `cli/` (the owner builds); never `--no-verify` unless the owner asks; never ad-hoc `kubectl` changes on live clusters.
- **Full suites before done:** `composer test` in `cli/`, `php artisan test` (with Pint and PHPStan through the hook) in `cloud/`.
- Pushing the CLI's `main` cuts a stable release, and pushing the runner's `main` republishes the `stable` runner: ask the owner first. The owner pushes Cloud.
