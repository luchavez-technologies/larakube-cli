# Feature Plan: Remove the Default "production" Environment from `larakube new` / `init`

> ### ✅ Status: SHIPPED — including the §6 command-boundary de-dup
>
> Implemented 2026-07-01/02. `new`/`init` now scaffold `local` only; `cloud:configure`'s
> `configureBase()` creates a missing environment on demand through the same
> ingress/managed-services wizard `larakube env` uses (new shared trait
> `App\Traits\GathersEnvironmentData`); `AddCommand::updateCloudConfig()` and
> `bundle:build`'s environment resolution no longer hardcode `'production'`.
> **Follow-up (2026-07-02): the §6 command-boundary de-dup (`ensureHosts()`/
> `ensureCloudTarget()`/`ensureRegistry()`) is also done now** — see §8's new
> subsection. Full test suite (505 tests), Pint, and PHPStan all clean.
>
> ### ⚠️ Original scope & risk note (kept for history)
>
> This is a **large, cross-cutting change** — `production` is currently the implicit default cloud environment, baked into config seeding, project scaffolding, infra prompts, and a long tail of methods that default `$environment = 'production'`. Treat this as its own focused work session. **No code is changed by this document; it is the blueprint for a follow-up agent.**

## 1. Objective

A freshly created/initialized project should start with **`local` only**. The `production` environment becomes **opt-in** — created the first time the user explicitly configures a cloud deploy (`cloud:configure`), not assumed at scaffold time. This stops shipping a half-configured `production` env (placeholder web host, empty cloud target, a stray `.env.production`) that every new project drags around whether or not it ever deploys.

## 2. Why it's big (current coupling)

`production` is wired in at multiple layers. Every one of these is a touch-point:

| Layer | Location | What it does today |
| :--- | :--- | :--- |
| Config default seed | `app/Data/ConfigData.php:131-137` | Constructor seeds `['local' => …, 'production' => …]` when `environments` is empty — the **root** default |
| `new` scaffolding | `app/Commands/NewCommand.php:119` | `setEnvironments(['local', 'production'])` |
| `new` env file | `app/Commands/NewCommand.php:132-134` | Copies `.env` → `.env.production` |
| `init` scaffolding | `app/Commands/InitCommand.php:88` | `setEnvironments(['local', 'production'])` |
| Infra prompts | `app/Traits/GathersInfrastructureConfig.php:277-310` | Prompts for production ingress controller + externally-managed services; writes `environments['production']` |
| Convenience accessors | `app/Data/ConfigData.php` — `getWebHost('production')` (L744), `setHost('production', …)` (L925), `getCloud*('production')` defaults (L1481-1513) | A pile of methods that **default** the env arg to `'production'` |
| `bundle:build` default arg | `app/Commands/Bundle/BundleBuildCommand.php:25` (`{environment=production}`) + `:48-67` | Defaults the bundle env to `production` AND uses it as a **sentinel** for "auto-detect the single offline env." Once `production` isn't pre-seeded, make the offline auto-detect the real default and drop the `production` sentinel (don't just leave a dangling default that points at a non-existent env). |
| Prod-env env-var baking | `app/Data/ConfigData.php:1380-1387` | `APP_ENV=production` for cloud envs (this is correct behavior — see §5, do NOT remove) |

> **Not affected (verified):** `bundle:install` / `bundle:update` read `$env` from the bundle's own `bundle.json` + bundled `.larakube.json` (the explicitly-created `--offline` env), not from the seed default — so removing the default `production` env leaves the install-side flows untouched. Only `bundle:build`'s default arg (above) needs revisiting.

There is also prior art that this is a known seam: `ConfigData.php:1253` already comments about letting users rename "production" → "main", and `:1462` notes "as 'production' used to". So the codebase half-anticipates the decoupling.

## 3. Target end-state

- `new` / `init` produce `environments = ['local' => EnvironmentData]` — **no `production`**, no `.env.production`.
- `ConfigData` constructor default seed becomes `['local']` only.
- `production` (or any cloud env) is created **on demand** the first time it's needed, via the existing `ConfigData::addEnvironment()` (`:399`) / `askForCloudEnvironment()` (`InteractsWithEnvironments.php:58`) path that `cloud:configure` already uses.
- Methods that default `$environment = 'production'` are audited: a hard-coded `'production'` default is no longer safe when production may not exist. See §4.

## 4. Implementation steps

### Step 1 — Flip the seed default
- `ConfigData` constructor (`:131-137`): seed `local` only.
- `NewCommand` (`:119`) and `InitCommand` (`:88`): `setEnvironments(['local'])`.
- `NewCommand` (`:132-134`): drop the `.env.production` copy (generate per-env `.env.{env}` at `cloud:configure` time instead — confirm where `.env.{env}` is first written today and move the responsibility there).

### Step 2 — Make production opt-in at configure time
- **Reuse the existing env-creation path — don't reimplement it.** `EnvCommand` (`larakube env`, `app/Commands/EnvCommand.php`) is already the canonical environment-creation flow: it writes `.env.{env}` (`:62-66`), gitignores `.env.*` (`:69-76`), gathers per-env `EnvironmentData` (ingress / managed / hosts / registry, `gatherEnvironmentData()` `:137-199`), calls `addEnvironment()`, and regenerates overlays (`orchestrateProjectScaffolding`). Production-opt-in should route through this same logic (extracted to a shared method), so a cloud env created at configure-time is identical to one created via `larakube env`.
- `cloud:configure` already prompts for / resolves an environment (`configureBase` → `askForCloudEnvironment`). When the chosen env is absent, create it through the shared env-creation method above rather than a second inline implementation. The infra prompts that today live in `GathersInfrastructureConfig.php:277-310` (production ingress/managed) overlap with `EnvCommand::gatherEnvironmentData` — consolidate onto one path while doing this.
- Default the prompt to suggest `production` as the name (familiar), but it's now a created env, not a pre-seeded one.

### Step 3 — Audit the `'production'` default-argument methods
Grep for `= 'production'` default args and bare `'production'` literals in `ConfigData` and traits. For each:
- **Convenience accessors** (`getWebHost()`, `getCloud()`, `getCloudIp()`, …): decide between (a) require the caller to pass an env, or (b) default to "the first/only cloud env" rather than the literal `'production'`. Option (b) is less churn but hides intent; prefer (a) where call-sites are few.
- Guard against "no cloud env exists yet": these accessors must return null/empty gracefully instead of assuming `production`.

### Step 4 — Preserve correct production *behavior*
Do **not** touch `APP_ENV=production` baking (`ConfigData.php:1380-1387`) — that's "cloud envs run in production mode," which is correct regardless of the env's *name*. This change is about not **pre-creating** an env named `production`, not about changing runtime mode.

### Step 5 — Backward compatibility / migration
- **Existing projects** already have `production` in `.larakube.json` — they must keep working untouched. The seed default only fires when `environments` is empty, so loaded configs are unaffected. Verify no code path *recreates* `production` on load.
- Consider a one-line note in `larakube doctor` / `heal` output if a project has `local` only and the user runs a deploy command, pointing them to `cloud:configure`.

### Step 6 — Tests & docs
- Pest: `new`/`init` produce `local`-only config and **no** `.env.production`; `cloud:configure` creates the cloud env on first run; loading a legacy config with `production` is unchanged.
- Update `docs/` and any quickstart that says "every project gets a production environment."
- Run `larakube php vendor/bin/pint` + the suite. Per the standing workflow, stop at the source change — the user runs `./php vendor/bin/pint && ./build`.

## 5. Open decisions (resolve before/while building)

1. **`init` too, or just `new`?** The user said "possibly `init`." Recommendation: **yes, both** — `init` (adopting an existing app) has even less business assuming a `production` env than `new`. Keep them consistent.
2. **Default-arg strategy** for the `getCloud*()` / `getWebHost()` family (§4 step 3 option a vs b).
3. **`.env.{env}` ownership — RESOLVED (with a caveat).** It is **not** single-owner today: `EnvCommand` writes it on env-creation (`EnvCommand.php:64`), and `CloudDeployCommand` lazily creates it via `syncEnvFile` (`:93`, "creating it from .env if needed"). Direction: make `EnvCommand`'s creation the **canonical** writer; keep `cloud:deploy`'s lazy creation as a **defensive fallback** (deploys must not fail just because the file is missing), but route both through one shared helper so the seed content stays consistent. When scaffold-time (`new`/`init`) stops creating `.env.production`, these two on-demand paths become the only creators — which is the desired end-state.

## 6. Related: command-boundary cleanup (env / cloud:configure / cloud:deploy)

This change rides on top of a broader de-duplication. `env` (create), `cloud:configure` (configure target + CI), and `cloud:deploy` (ship) are **three distinct verbs at three cadences** and should stay separate commands — but they each re-implement the same "ensure X is configured" prompts:

- **Hosts (web + reverb + storage):** `CloudDeployCommand.php:69-94` (deploy-time guard, web-only) ↔ `configureBase` (setup, web-only) ↔ `EnvCommand` host prompts (full set via `promptForHosts()`). Unify on `promptForHosts()` — the same wizard `cloud:configure --only=hosts` calls (paas §7.2).
- **Cloud target:** `CloudDeployCommand.php:119-123` (`captureCloudConnection`) ↔ `configureBase`.
- **Registry:** `EnvCommand::gatherEnvironmentData:169-196` ↔ `configureRegistry` (in `ConfiguresCloudEnvironment`).

Extract these into shared trait methods (`ensureHosts()` — the full `promptForHosts()` set, not web-only — `ensureCloudTarget()`, `ensureRegistry()`) so deploy-time guards and configure-time setup are the **same code** and can't drift. Tracked as a TODO; do it alongside (or just before) this production-env change since both touch the same env-creation/`.env.{env}` seams.

### Sequencing note: registry de-dup ⇄ §7 registry decoupling reinforce each other

The registry guard in `cloud:deploy` (`CloudDeployCommand.php:132-137`) — managed cluster with no registry → **hard error** pointing at `cloud:configure:registry` — gets *friendlier* under the new model, because `cloud:configure --only=registry` and the Docker Hub "public" option (paas-core-expansion §7.3) are the **same surface**. So the `ensureRegistry()` de-dup here and the §7 registry decoupling reinforce each other: doing them in the **same pass** avoids touching `cloud:deploy`'s registry path twice (once to extract the gatherer, again to rewrite the `:134` hint + provider choices). Recommended order: land §7's registry model first (or together), then have `ensureRegistry()` wrap it — so the deploy-time guard offers configure-or-pick-Docker-Hub inline instead of erroring out.

## 7. Out of scope
- Renaming `production` → `main` (separate idea hinted at `ConfigData.php:1253`).
- Any change to `APP_ENV` / runtime production-mode behavior (§4 step 4).

## 8. Implementation notes (what actually shipped)

### Deliberate deviation from Step 1: `ConfigData`'s constructor seed was left untouched
Investigation found that `NewCommand.php:119`/`InitCommand.php:88` **unconditionally overwrite**
`$config->environments` at the very end of `handle()` via `setEnvironments(...)`, regardless of
what the constructor seeded or what `gatherConfig()` did in between. So flipping the constructor's
bare-construction default (`local + production`) would have had **zero effect** on real `new`/`init`
output — the command-level override is authoritative — while breaking ~70 unrelated test files that
use `new ConfigData(name: 'x')` as a generic test convenience relying on that default (manifest
snapshot tests, `CloudConfigTest`, etc.). Verified: grepped every non-test `new ConfigData(`/
`ConfigData::from(` call site; only `new`/`init` construct a genuinely fresh config in application
code. **Decision: leave the constructor seed as a bare-construction convenience default** (comment
updated to say so), and fix the two real call sites instead:
- `NewCommand.php`: `setEnvironments(['local', 'production'])` → `setEnvironments(['local'])`; dropped the `.env.production` copy block.
- `InitCommand.php`: same `setEnvironments()` change.
- Both print a "create a cloud environment" hint (`larakube env production` / `cloud:configure`) in their post-scaffold output.

This made the "Step 6 test updates" section of this plan mostly moot — the full suite (498 tests)
passed with **zero test-fixture changes** for manifest generation, since those tests never touched
the two real call sites.

### Step 2 (production opt-in at configure time) — done via a new shared trait
Extracted `EnvCommand::gatherEnvironmentData()`/`resolveEnvComponents()` into
`App\Traits\GathersEnvironmentData`, split into composable pieces:
- `gatherEnvironmentIngress()` / `gatherEnvironmentManaged()` — standalone, pre-fill from
  `$config->getIngress($env)`/`getManaged($env)` so they work identically whether the env is
  brand-new (defaults) or existing (current value as default).
- `gatherEnvironmentData()` — composes ingress + managed + hosts (via `PromptsForHosts`) + registry,
  unchanged behavior, now shared.

`EnvCommand` now `use`s this trait instead of owning the methods. `ConfiguresCloudEnvironment::configureBase()`
calls `gatherEnvironmentIngress()`/`gatherEnvironmentManaged()` when `! $config->hasEnvironment($environment)`,
**before** the existing host-prompt block — so an environment created via `cloud:configure` gets the
same ingress/managed wizard as one created via `larakube env`, instead of silently defaulting to
Traefik + nothing.

`GathersInfrastructureConfig`'s old "14. Ingress Controller (Production)" / "15. Managed Services
(Production)" steps were **deleted outright** (not migrated) — they wrote into `environments['production']`
transiently during `gatherConfig()`, but that write was always discarded by the command-level
`setEnvironments()` override described above, so removing them is a no-op for behavior and closes an
existing (unrelated) bug where `init`'s interactive ingress/managed answers were silently thrown away.

### Step 3 (audit `'production'` default-arg methods) — went with option (a): required params
Verified zero callers relied on the `= 'production'` default for `getCloud()`, `getCloudConfig()`,
`getCloudIp()`, `getCloudUser()`, `getCloudPort()`, `getCloudKey()` — every call site already passes
an explicit environment. Dropped the defaults (now required params). Also deleted `getProductionHost()`/
`setProductionHost()` entirely — zero production callers (only one test, migrated to `getWebHost()`/`setHost()`).
`getWebHost()`/`getIngress()`/`getManaged()` already had no default arg.

### `bundle:build` — dropped the `production` sentinel (as planned)
Signature argument is now optional with no default (`{environment?}`). Resolution order: explicit
arg → single/multiple offline env → single/multiple cloud env → clear error pointing at `larakube env`.

### `AddCommand::updateCloudConfig()` — no longer hardcodes `production`
Now picks from `getCloudEnvironments()` (errors clearly if none exist), reuses
`gatherEnvironmentIngress()`/`gatherEnvironmentManaged()`.

### Bug found + fixed along the way: `askForCloudEnvironment()`'s empty-case fallback
`InteractsWithEnvironments::askForCloudEnvironment()` used to fall back to `askForEnvironment()`
(a picker over **all** environments, including `local`) when zero cloud environments existed. Under
the old always-seeded-production model this path was "defensive, shouldn't happen in practice." Under
the new opt-in model it's the **common case** for any freshly-scaffolded project — and would have
prompted the user to pick their cloud target from `['local']`, which is nonsensical, breaking the
documented zero-arg `larakube cloud:configure:base` / `cloud:configure:gha` flows. Fixed: it now
prompts for a brand-new environment name (`text()`, default `'production'`) instead. Caught by
tracing the documented onboarding flow (`docs/onboarding/full-flight-plan.md`) through the code,
not by a test — added a regression test (`OptInEnvironmentTest.php`) after the fact.

### Termwind gotcha found + fixed: bare `<name>` placeholders get silently stripped
`laraKubeError()`/`laraKubeWarn()` messages containing a literal `<name>` token (e.g. the pre-existing
`` Run `larakube env <name>` first. `` pattern used elsewhere in the codebase) render as if the
placeholder were never there — Termwind's HTML-based renderer parses `<name>` as an unrecognized tag
and drops it, and `laraKubeWarn`'s own `stripConsoleTags()` does the same via regex. Caught via
`expectsOutputToContain()` test assertions silently failing. Fixed the two new messages this plan
added (`BundleBuildCommand`, `AddCommand`) to avoid the pattern (`` Run `larakube env` first (e.g.
`larakube env production`). ``). **Not fixed:** three pre-existing occurrences elsewhere
(`ResolvesEnvironmentContext.php:307`, `ClusterUsersCommand.php:40`, `CloudExternalizeCommand.php:74`)
— out of scope for this plan, flagged here as a follow-up.

### §6 (command-boundary cleanup) — DONE (follow-up pass, 2026-07-02)
Did the ingress/managed-services consolidation in the first pass (above). The broader
`ensureHosts()`/`ensureCloudTarget()`/`ensureRegistry()` de-dup was done as an explicit follow-up
once the user asked to close it "before they drift apart" — turned out they already had:

- **Hosts (`ensureHosts()`).** New trait `App\Traits\EnsuresRealHosts` (`isLocalDomain()` +
  `ensureHosts()`), used by `ConfiguresCloudEnvironment` (`configureBase`/`configureGha`/
  `configureGitlab`) and `CloudDeployCommand`. There were actually **three** near-duplicate copies
  of this guard in `ConfiguresCloudEnvironment.php` alone (`configureBase`, `configureGha`,
  `configureGitlab`), plus a fourth in `CloudDeployCommand` — and they'd already drifted:
  - `CloudDeployCommand`'s copy was **missing the `isLocalDomain()` check entirely** — it only
    caught an empty host or the literal `{name}.com` placeholder, so a leftover `*.kube`/`*.dev.test`
    host could ship straight through `cloud:deploy` to a remote cluster. Fixed by unifying.
  - `configureGitlab`'s copy never swept promptable hosts (Reverb/S3/CDN) — only the web host.
    GitLab CI users weren't getting the same host prompts GHA users got. Fixed by unifying.
  - Persistence (`saveProjectConfig`)/`.env` sync (`syncEnvFile`/`alignEnvironmentAssetUrl`) stayed
    caller-specific — that part legitimately differs per caller (`configureBase` never touched
    `.env`; `configureGha`/`configureGitlab`/`cloud:deploy` all sync `APP_URL`/`ASSET_URL` only when
    the web host actually changed) — `ensureHosts()` only owns "is this host good, and if not,
    prompt," returning the resolved web host so callers decide what to do with it.
  - Tests: `tests/Unit/EnsuresRealHostsTest.php` — pins the local-TLD/`.dev.test`/placeholder/missing
    detection and the promptable-host sweep. (Laravel Prompts' non-interactive test mode echoes back
    whatever `default:` a prompt was given, so these tests observe "did the guard fire" via the
    printed alignment message / a thrown `NonInteractiveValidationException`, not "did the value get
    replaced" — that's unobservable without simulating real keystrokes via `Prompt::fake()`.)
- **Cloud target (`ensureCloudTarget()`).** Turned out this already existed —
  `ResolvesEnvironmentContext::resolveEnvironmentContext()` already did exactly "prompt for + persist
  a deploy target if missing, then resolve the context," and `CloudDeployCommand` already had the
  trait — it just wasn't calling the higher-level method, reimplementing the same 3 lines inline
  instead. Simplified `CloudDeployCommand::handle()` to call `resolveEnvironmentContext()` directly.
  No new method needed; not naming it `ensureCloudTarget()` since that would just be an alias.
- **Registry (`ensureRegistry()`).** New `promptRegistry(ConfigData $config, string $envName, bool
  $required)` in `GathersEnvironmentData`, replacing the near-duplicate provider+image prompt in
  `EnvCommand`'s new-env wizard and `ConfiguresCloudEnvironment::configureRegistry()`. The two
  callers keep their real semantic difference (new-env wizard: optional, blank image falls back to
  the app name later; `cloud:configure:registry`: you explicitly asked for this, so the image is
  required with git-remote-guessed default + validation) via the `$required` flag — as a bonus, the
  new-env wizard now gets the smarter git-remote-based image default it never had. `guessImageFromGitRemote()`
  moved from `ConfiguresCloudEnvironment` into `GathersEnvironmentData` alongside it.
  **Explicitly NOT done:** making `cloud:deploy`'s managed-cluster-without-registry guard
  (`CloudDeployCommand.php`, hard error → `cloud:configure:registry`) "friendlier" by offering to
  configure inline — the plan's own sequencing note (§6) ties that to `paas-core-expansion.md`'s
  unbuilt Docker Hub "public" registry model; doing it now would mean building a chunk of a
  different, unbuilt plan. Still correctly out of scope.

### Docs updated
`docs/docs/onboarding/first-app.md` (removed the ".env.production was created for you" claim),
`docs/docs/architecture/blueprint-anatomy.md` ("smallest blueprint" example), `docs/docs/deployment/journey.md`
(steps 2 and 4). Other doc mentions of `production` were already either accurate (e.g.
`how-builds-work.md` already said `larakube env production`) or illustrative example commands
(unaffected).
