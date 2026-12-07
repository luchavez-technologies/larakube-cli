# Apps are data: take the apps out of the LaraKube CLI and install them from LaraKube Cloud

**Status:** Approved for building. Not started. Rewritten on 2026-12-07 for Antigravity, after checking the code. This is the one plan for moving apps out of the LaraKube CLI. The older plans listed under "Supersedes" are background only.
**Spans:** mostly the LaraKube CLI, then LaraKube Cloud, the runner and a new `larakube-apps` repo. A pointer lives in `cloud/plans/active/apps-as-data.md`.

**Done means:** adding an official app is a release in `larakube-apps` plus a Cloud catalog entry. No LaraKube CLI code, no CLI release, no runner rebuild. The acceptance test is Hermes, the next app, built only this way.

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
4. **Platform components stay in the CLI:** OpenBao, ExternalDNS and Plex Commons.
   - They are part of `cloud:init` and of the engine itself.
   - They come off the `downloadable` list and stop being "apps" in this sense.
   - Cloud still installs Plex and OpenBao on request, through `cloud:apps:install`.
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
9. **App sources live in a new repo, `larakube-apps` (private, GitHub, branch `main`).**
   - Layout: one folder per app, `apps/<slug>/app.yaml` plus `apps/<slug>/manifests/*.yaml`.
   - Its CI validates and signs releases, then uploads them to Cloud. This replaces the CLI's `templates.yml` for moved apps.
   - The CLI repo keeps no app sources, so its Conventional Commits never cut a CLI release for an app change.
   - **The owner creates the repo** and its secrets (`LARAKUBE_TEMPLATE_SIGNING_KEY`, `LARAKUBE_RELEASE_UPLOAD_TOKEN`, and the `LARAKUBE_TEMPLATE_SIGNING_KEY_ID` variable). They then add it to the mother repo's `repos.json`. Antigravity doesn't create repos or secrets.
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
| `<app>:logs` | **a new `tool:logs <slug> [component]`**, built in Phase 1 from `AbstractToolLogsCommand`. There's no general logs command today. |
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

Gathered from the code on 2026-12-07:
- **Contracts:** the interfaces each vendor implements.
- **Init lines:** the length of its init command, a rough measure of procedural setup.

Phase 0's job is to check every row by reading the init and wire commands, list what falls outside the `app.yaml` table, and fix the verdicts.

| App | Init lines | Blade files | Contracts beyond images and base name | Proposed verdict |
|:--|--:|--:|:--|:--|
| **Platform:** | | | | |
| plex | 647 | — | (own enum, `PlexProvisionable`) | Platform, stays |
| openbao | 366 | 10 | Commons DB, OIDC, VPN, presence, access | Platform, stays |
| external-dns | 508 | — | — | Platform, stays |
| **Pilots (Phase 1):** | | | | |
| n8n | 149 | 2 | Commons DB, SMTP, VPN, settings | **Pilot** |
| kuma | 104 | 2 | VPN | **Pilot** |
| umami | 117 | 2 | Commons DB, DB secret, rotatable password, VPN | **Pilot** |
| pocketbase | 240 | 2 | Commons DB and bucket, OIDC, SMTP, SSO caveat, rotatable password | **Pilot** |
| **Data candidates:** | | | | |
| headlamp | 102 | 2 | OIDC, VPN, components | Data |
| planka | 122 | 3 | Commons DB, SMTP, VPN, rotatable password | Data |
| kutt | 133 | 2 | Commons DB and Redis, OIDC, SMTP, white label | Data |
| windmill | 137 | 2 | Commons DB, SMTP, VPN | Data |
| erpnext | 139 | 2 | Commons DB and Redis, OIDC, SMTP, VPN, OpenBao | Data; check its site-creation Job |
| vaultwarden | 139 | 2 | Commons DB, OIDC, SMTP, VPN, OpenBao, presence, access | Data |
| metabase | 153 | 2 | Commons DB, admin email, VPN, white label | Data; check first-admin setup |
| resume | 154 | 2 | Commons DB, Redis and bucket, OIDC, SMTP, VPN, OpenBao, access | Data |
| chatwoot | 155 | 2 | Commons DB and Redis, admin email, SMTP, white label, components | Data; check first-admin setup |
| yopass | 173 | 2 | Commons Redis and bucket, VPN | Data |
| sendrec | 175 | 2 | Commons DB and bucket, cluster DB key, OIDC, SMTP, VPN, forward auth | Data |
| documenso | 180 | 2 | Commons DB and bucket, cluster DB key, OIDC, SMTP, VPN | Data; check signing certificate generation |
| twenty | 195 | 2 | Commons DB, Redis and bucket, admin email, SMTP, VPN, components | Data |
| teable | 204 | 2 | Commons DB, Redis and bucket, OIDC, SMTP, VPN, OpenBao | Data |
| penpot | 215 | 2 | Commons DB, Redis and bucket, baseline flags, OIDC, SMTP, VPN, OpenBao | Data |
| directus | 241 | 2 | Commons DB and bucket, OIDC, SMTP, SSO caveat | Data |
| glitchtip | 241 | 2 | Commons DB and Redis, admin email, SMTP, VPN, white label | Data |
| ocis | 247 | 4 | Commons bucket, OIDC, SMTP, VPN, access, components | Data; check its config generation |
| wordpress | 286 | 2 | Commons DB and bucket, OIDC, SMTP, SSO caveat, `db` select | Data |
| outline | 400 | 2 | Commons DB, Redis and bucket, admin email, OIDC, SMTP, VPN, OpenBao | Data after checking its 400 lines |
| supabase | 341 | 6 | Commons bucket, SMTP, VPN, components, many toggles | Data after checking the JWT key generation (likely a `secrets` kind: `jwt`) |
| **Expected built-in (confirm in Phase 0):** | | | | |
| zitadel | 327 | 4 | Commons DB, admin email, access | Built-in: it's the OIDC provider the others wire to |
| forgejo | 449 | 2 | almost all, plus `UsesCliOidc` | Probably built-in (runners, registry, CLI OIDC) |
| grafana | 479 | 4 | almost all | Probably built-in (the monitoring tier is cluster infrastructure) |
| livekit | 144 | 3 | components | Built-in until host ports are handled (`hostPort` isn't safe to run twice on a node) |
| matrix | 563 | 9 | config file, meet bridge, almost all | Built-in (MAS cut-over, config files) |
| stalwart | 729 | 2 | almost all | Built-in (JMAP configuration, DKIM) |
| bulwark | 196 | 2 | VPN, components | Built-in while it depends on Stalwart's OIDC trust |
| netbird | 953 | 6 | almost all | Built-in (account birth, embedded Dex) |

Apps on the `downloadable` list that Cloud can't install today (`external-dns`) and engines like `office` stay as they are until Phase 0 says otherwise.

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

### Phase 3: Hermes

1. **Confirm which "Hermes" the owner means, and check it first:** its official image, licence and memory needs, with a web search, per `AGENTS.md`.
2. **Build it only as a `larakube-apps` release plus a catalog entry.** If it needs something the format can't express, add an engine capability; never a Hermes special case.
3. **There must be no LaraKube CLI commit** for Hermes itself. That is the acceptance test.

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
- **Shared-server trials** (`cloud/plans/active/shared-server-trials.md`): pause and resume (`cloud:apps:pause`, `cloud:apps:resume`) must work for data apps through `InstalledApp`. Add a test for each.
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
- **Phase 3:** Hermes installs from Cloud with no LaraKube CLI commit.
- **Every phase:** full suites in `cli/` and `cloud/` (and `runner/` smoke) are green.

## Supersedes

These are kept as background:
- `cluster-tool-marketplace.md`, `remote-template-registry.md` and `cloud/plans/active/cloud-catalog-and-entitlements.md`: their download and signing parts are built, and their "community apps are data" idea is decision 1 here.
- `community-apps-store.md` step 4 (the generic installer): this plan. Its steps 1 to 3 stay there.
- `handoff-cloud-template-catalog-apps.md` and `cloud-template-catalog-next-steps.md`: finished or replaced. The bundled-fallback approach ends here.

## Progress

(Each phase adds a dated line here: what was done, its commits, and anything the owner must run.)
