# Apps are data: install any app from its signed release

**Status:** PLANNED. This is the one plan for "add an app without a LaraKube CLI release". It replaces the scattered pieces listed under "Supersedes"; read this one first.

**Done means:** adding an official app is a Cloud catalog entry plus a signed release. No LaraKube CLI code, no CLI release, no runner rebuild. The acceptance test is Hermes, the next app, built only this way.

## Why this keeps coming back

Each earlier plan built one layer and stopped:
- `cluster-tool-marketplace.md` and `cloud-catalog-and-entitlements.md` moved **templates** to Cloud (download, verify, sign, cache) and kept bundled templates "as the fallback until every tool has moved".
- `cloud-template-catalog-next-steps.md` and the Antigravity handoff published 36 apps as signed releases but were told not to touch `resources/views/k8s/**`. Downloads were only ever tested in a stripped dev runner.
- `community-apps-store.md` named the missing piece ("a generic catalog-driven installer… retires `CloudAppsInstallCommand::APPS`") as step 4 and went on hold.

The result, checked on 2026-12-04:
- All 36 apps on `config('templates.downloadable')` still ship inside the binary, and `TemplateStore::ensureFor()` never downloads when a bundled folder exists. Signed releases are published but unused.
- More importantly, **an app is code, not templates:** a `ClusterTool` case, a vendor class (`app/Tools`, `app/Vendors`), a `ToolInitSpec`, `:init`/`:wire` steps, the Blade folder, and Cloud's `CloudAppsInstallCommand::APPS` slot. Moving only the templates out can never make adding an app a data change.

## Decisions

1. **One release format for official and community apps:** data only, no PHP. Blade runs code on the installer's machine, so it stays out of releases. Manifests use the placeholder syntax from `cloud-catalog-and-entitlements.md` (`${host}`, `${namespace}`, `${secret:NAME}`, `${input:NAME}`, `${commons.postgres.host}` …), which can only substitute values.
2. **The LaraKube CLI is the engine, not the catalog.** It knows how to provision a Commons database, generate and store secrets, push to OpenBao, wire SMTP, SSO and VPN, wait for health, back up and remove. A release declares which of these it needs; the engine does them. New capabilities are added to the engine once and are then available to every app.
3. **No code hooks in releases, ever.** An app that needs procedural setup the format can't express stays a **built-in app** (code in the CLI) until the engine gains a general capability for it. Built-in is an explicit, short list, not the default.
4. **Platform components stay in the CLI:** OpenBao, ExternalDNS and Plex Commons are part of `cloud:init` and the engine itself. They come off the `downloadable` list and stop being "apps".
5. **An app leaves the CLI completely when it moves:** its enum case, vendor class, `ToolInitSpec` and Blade folder are deleted in the same change that makes its data release the source. No build-time stripping and no bundled fallback; one source per app.
6. **Cloud's catalog decides what's installable.** `CloudAppsInstallCommand::APPS` is retired; the runner installs whatever signed release Cloud hands it. Install options come from the release (ADR 0045 already puts the option schema in the manifest).

## The release format (`app.yaml` inside the signed release)

Derived from the contracts the vendor classes already implement, so moving an app is mostly a translation:

| `app.yaml` section | Replaces today's |
|---|---|
| `name`, `slug`, `version`, `category`, `icon` | `ClusterTool` label/category, `CatalogAppSeeder` entry |
| `images` (by digest) | `HasImages`, `PinsImages`, `ToolImagePins` |
| `inputs` (key, label, type, required, default, secret) | `ToolInitSpec::fields()`, ADR 0045 option schema, `HasToolSettings` |
| `secrets` (name, kind: password / hex / base64 / rsa / reuse-existing) | generated passwords in `:init`, `SecretKind`, `HasOpenbaoSync`, `HasRotatableDatabasePassword` |
| `requires` (postgres / redis / s3 / mariadb, min version; own pod, Commons or external) | `HasCommonsDatabases`, `HasCommonsRedisKeys`, `HasCommonsBuckets`, `PlexProvisionable`, `HasDependencies` |
| `components` (deployments, base names, hidden/auto-used) | `HasWorkloadComponents`, `HasDeploymentBaseName`, `HasHiddenComponents`, `HasAutoUsedComponents` |
| `hosts` (prefix, ports, paths, websocket) | `HasHosts`, `HasPromptableHosts` |
| `env` | `HasEnvironmentVariables`, `defaultEnv()` |
| `wiring.smtp`, `wiring.oidc`, `wiring.vpn`, `wiring.forward_auth` | `HasSmtpWiring`, `HasOidcWiring`, `HasVpnWiring`, `UsesForwardAuth` |
| `health` (probe, ready condition, presence check) | `HasPresenceProbe`, readiness waits in `:init` |
| `backup` (volumes, paths, databases) | `backup-per-tool-declaration.md` |
| `access` (what to show the user after install) | `HasToolAccessDetails` |
| `manifests/` (placeholder YAML) | `resources/views/k8s/<app>/**` |

Anything a vendor class does that isn't on this list is found in Phase 0 and either becomes an engine capability or keeps the app built-in.

## Phases

### Phase 0. Inventory and decision record
- An ADR "Apps are data" (next number, `cli/docs/decisions/`) recording decisions 1 to 6.
- For each of the 36 apps: which contracts it implements, what its `:init`/`:wire` do beyond them, and a verdict: **data now**, **data after engine capability X**, or **built-in**. The table lives in this plan.
- Expected built-in (to confirm): OpenBao, ExternalDNS, Plex (platform); Stalwart (JMAP config, DKIM), Bulwark, Matrix (MAS cutover), NetBird (account birth, embedded Dex), Zitadel (it is the SSO the others wire to). Everything else starts as a candidate.

### Phase 1. Format and engine, on four pilot apps
- `app.yaml` schema with validation (the same validator Cloud runs on submissions later).
- Engine commands, idempotent per AGENTS.md: `app:install <slug> <environment>`, `app:update`, `app:remove`, `app:wire <capability>`. They read a verified release from `TemplateStore`, never from the binary.
- `app:export <tool>`: renders today's vendor class + Blade into an `app.yaml` + placeholder manifests, so moving an app is mechanical and diffable (rendered output of old and new must match for the same inputs).
- Pilots: **n8n** (Commons Postgres, SMTP, VPN, settings: covers the most), **Uptime Kuma**, **Umami**, **PocketBase**.
- For each pilot, in one change: publish the data release, delete its enum case, vendor class, spec and Blade folder, remove it from `CloudAppsInstallCommand::APPS`.

### Phase 2. Cloud reads the catalog
- The runner calls `app:install` with the release Cloud picked; Cloud's install sheet builds its form from the release's `inputs`.
- `CloudAppsInstallCommand::APPS` deleted once no app needs it.
- Desktop's Apps page lists from the same catalog.

### Phase 3. Hermes
Hermes is built only as a data release + catalog entry. If it needs anything the format can't express, that becomes an engine capability, not a Hermes special case.

### Phase 4. Move the rest
In batches from the Phase 0 table, simplest first. Each batch deletes its apps from the CLI. Engine capabilities are added as batches need them.

### Phase 5. Community submissions
`community-apps-store.md` steps 1 to 3 (publisher teams, submission pipeline, review queue) build on this format unchanged; community releases are signed with the store key and get the stricter validation (allowed kinds, no host access, digests only).

## What does not change for the production launch
Production ships with bundled templates (they install correctly today). Nothing is stripped at build time. The `templates` workflow stays optional until Phase 1 lands.

## Supersedes
- `cluster-tool-marketplace.md` and `cloud/plans/active/cloud-catalog-and-entitlements.md`: their template download/sign parts are built; their "community apps are data" section is decision 1 here.
- `community-apps-store.md` step 4 (generic installer): this plan. Its steps 1 to 3 stay there.
- `cloud-template-catalog-next-steps.md`, `handoff-cloud-template-catalog-apps.md` (+ `.report.md`): finished or replaced; the bundled-fallback approach ends here.

## Verification
- Phase 1: for each pilot, `app:export` output renders identically to the old Blade for the same inputs; a fresh install and a re-run (idempotency) from a stripped runner on a real server; Cloud install and remove end to end.
- Phase 3: Hermes installs from Cloud with no LaraKube CLI commit.
- Every phase: full test suites in `cli/` and `cloud/`.
