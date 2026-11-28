# Handoff: LaraKube Cloud to production

**Status:** staging deployed and partly tested; production not started. Written 2026-11-29 by Claude for Antigravity (and James), who continue while Claude is unavailable for about 5 days.

**Read first:** the workspace `AGENTS.md`, this file top to bottom, then ADRs 0039 (Google connect by impersonation), 0040 (environments share a server safely), 0041 (runtime settings come only from dotenv push), 0042 (one env-key classifier, HIGH priority), 0043 (Cloud is the source for provider catalogs), 0044 (Cloud keeps server state by default).

Anything marked **UNVERIFIED** was not checked; confirm it before acting on it.

---

## 1. Where everything stands

| Repo | Branch | Head | Pushed |
|---|---|---|---|
| Cloud (`cloud/`, Forgejo `git.luchtech.dev/luchaveztech/larakube-cloud`) | `develop` | `7a9655c` refactor(seo): sitemap with spatie/laravel-sitemap | yes (James pushes Cloud; agents cannot) |
| LaraKube CLI (`cli/`, worktree `cli-sync-wt/`, GitHub) | `develop` | `a8e0d538` fix(config): AI provider name | yes |
| Runner (`runner/`, GitHub `larakube-runner`) | `main` | `f64b26f` fix(ci): smoke test key | yes; canary image rebuilt and passing |

- **CLI canary release** = `a8e0d538` (has every fix below). **Latest stable CLI = `v0.34.0` (July 2026)**, which has none of the Cloud/DigitalOcean work. This matters for production (section 3, step 1).
- Cloud's test suite: 430 passing. CLI: 4,190 passing (4 skipped). The pre-commit hooks run the full suite plus PHPStan in both; never skip them.

### What shipped in Cloud this session (all on `develop`)
- **Cloud keeps server records by default** (ADR 0044): `PlatformState`, nullable `servers.state_backend_id`, "Move to my own storage" on a server's Access tab (`ServerStateStore`), team owner "Download recovery details" (`TeamRecoveryExportController`, password-confirmed, audited).
- **App store:** public `/apps`, categories, app pages with screenshots/video carousel (Embla, same as the docs site), placeholders when no media, install sheet on the app page (`app/Support/Store/InstallSheet.php`, `store-install-sheet.tsx`), image version + registry link (Docker Hub etc., mapping copied from Desktop's `image-ref.tsx` into `resources/js/lib/image-source.ts`).
- **Light public site** with a sun/moon switch (`pub-*` colour tokens in `resources/css/app.css`, `public_theme` cookie, `usePublicTheme()` in `public-layout.tsx`).
- **Several copies of an app per server** (one row per address, ADR 0012); Cloud's per-app `multi_instance` setting (admin toggle "More than one per server") is the source, published as `app.multi_instance` in `GET /api/v1/apps/{app}/releases/latest`.
- **Credentials page in tabs** (Google Cloud / DigitalOcean / DNS & SSL); least-access DigitalOcean custom scopes listed in the help box.
- **Stop a running operation** (`CloudOperationStopController`, `stop()` on `ProvisioningEngine`), and the reconciler ends operations whose runner Job failed or vanished (needs `get` on jobs, now in `deploy/engine/rbac.template.yaml`).
- **Vault refusal** shows a plain toast (`App\Exceptions\VaultWriteRefused`, handled in `bootstrap/app.php`).
- **Public catalog cache** (`app/Support/Store/StoreCache.php`): versioned, 10 minutes, flushed on any save/delete of `CatalogApp`, `AppMedia`, `AppRelease`, `ReleaseImage`, `ReleaseService`, `ReleaseRequirement`, `Publisher`, Spatie `Media` (registered in `AppServiceProvider::boot`).
- **Sitemap** via `spatie/laravel-sitemap` 8.2 with screenshot image entries; URLs built from `APP_URL`; only when `SEARCH_INDEXING=true`.
- **Privacy and terms pages** (`/privacy`, `/terms`), public layout, contact `operations@luchtech.dev`. **James must read both before production.**
- **Landing page** links into the store (buttons, every app tile, "Browse all apps").

### What shipped in the LaraKube CLI
- `.env` read through `Dotenv\Dotenv::parse()` (`ReadsEnvSources::parseDotenvVars`): `${APP_NAME}` expands; was writing the literal text to the cluster.
- `cloud:destroy` from remote state supports `--provider=do` (`resources/views/tofu/do/destroy-from-state.blade.php`).
- `larakube config` no longer crashes printing the AI provider enum (this broke every Cloud server create at "the admin email could not be saved").

### What shipped in the runner
- `scripts/dev.sh build` works on macOS Bash 3.2 without `--without`.
- Smoke test's fake key made readable, so releases publish again.

---

## 2. Staging: finish testing before production

Staging = `https://cloud-staging.larakube.app`, kube context `larakube-35.236.161.146`, namespace `cloud-staging`, runner Jobs in `cloud-staging-jobs`. Verified on 2026-11-29:
- pods healthy, no pending migrations, pages 200 and `noindex`;
- Google + GitHub sign-in enabled, Connect with Google available, Cloud keeps state (R2 bucket `larakube-cloud-staging-state`), DigitalOcean prices refreshed (5/5);
- vault signs in through Kubernetes (`larakube-cloud-cloud-staging`), engine role has `create,get,delete` on jobs; no obsolete `OPENBAO_TOKEN`/`LARAKUBE_K8S_TOKEN`/`LARAKUBE_JOBS_NAMESPACE`.

**Still to test on staging (in this order), after the latest push deploys:**
1. `/privacy` and `/terms` signed out (a guest crash was fixed in `1203ba0`; confirm in a private window).
2. Sign in with Google; sign out; sign in with GitHub.
3. Credentials → Connect with Google (James is a test user; the app is in Testing).
4. Create a DigitalOcean server with James's custom-scoped token. Watch its Job:
   `kubectl --context larakube-35.236.161.146 -n cloud-staging-jobs get jobs,pods` and `kubectl … logs <pod>`.
   Expected scopes (section 6). If a 403 names a missing scope, a new token is needed (scopes cannot be edited).
5. Install an app from a store page (install sheet), then "Deploy another" copy on the server's Apps tab.
6. Stop a running operation; Destroy the test server; confirm the droplet is gone in DigitalOcean.

Any failure: read the operation (`failure_code`, `failure_message`, `log` on `cloud_operations`), fix in code, redeploy. **Never patch live resources by hand.**

---

## 3. Production: step by step

Production Cloud = `https://cloud.larakube.app`. Namespace will be `cloud-production` (ADR 0040). **UNVERIFIED:** which server/kube context hosts it (ADR 0040 lets environments share one server; ask James).

### Step 1. A stable LaraKube CLI release (blocker)
A canary CLI fetches templates from **staging** (`CloudEndpoint::url()`: stable → `cloud.larakube.app`, canary/dev → `cloud-staging.larakube.app`). Production's runner must carry a **stable** CLI.
- Stable releases come from merging `develop` into `main` on GitHub; CI (`ci.yml`) computes the next version from Conventional Commits (`scripts/calculate-next-version.php`) and publishes it. The stable path also runs the slow image-tag checker.
- **Never create v1.0.0** (ADR 0025); pre-v1 breaking changes bump minor. Expect `v0.35.0`.
- Get James's go-ahead before merging to `main`.

### Step 2. A stable runner image, pinned by digest
- Runner repo → Actions → `release` → Run workflow → channel `stable`. It builds a dated, immutable tag with the CLI's latest stable release.
- Production must use the image **digest**, not a tag: `LARAKUBE_RUNNER_IMAGE=ghcr.io/luchavez-technologies/larakube-runner@sha256:…`. Production refuses development runner settings (`OperationLauncher` throws if `LARAKUBE_RUNNER_DEV_TEMPLATE_KEY`/`LARAKUBE_RUNNER_CLOUD_URL` are set).

### Step 3. Engine and vault setup for production
James runs (or approves) once, on production's kube context:
`deploy/engine/install.sh <context> cloud-production`
It needs OpenBao with Kubernetes sign-in (turned on by Plex Commons setup, `plex:init`). Safe to re-run.

### Step 4. Google (one Google project for both environments)
- Branding (shared by every client in the project): home `https://cloud.larakube.app`, privacy `https://cloud.larakube.app/privacy`, terms `https://cloud.larakube.app/terms`, authorized domain `larakube.app`. **Check:** the logo was a PayMongo icon; if another app uses this project's consent screen, move LaraKube Cloud's clients to their own project.
- New Web clients for production:
  - sign-in: redirect `https://cloud.larakube.app/auth/google/callback` → `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET`
  - connect: redirect `https://cloud.larakube.app/credentials/google/callback` → `GOOGLE_CONNECT_CLIENT_ID` / `GOOGLE_CONNECT_CLIENT_SECRET`
- APIs enabled in the project: Cloud Resource Manager, Cloud Billing, Service Usage, IAM, IAM Service Account Credentials, Compute Engine.
- `LARAKUBE_GOOGLE_PLATFORM_CREDENTIALS` (platform service account key JSON) must be set, or Connect stays hidden.
- Publishing beyond test users needs Google verification (the `cloud-platform` scope is sensitive; `larakube.app` verified in Search Console).

### Step 5. GitHub
New OAuth App "LaraKube Cloud": homepage `https://cloud.larakube.app`, callback `https://cloud.larakube.app/auth/github/callback`, wildcard off, device flow off, "expire user access tokens" on → `GITHUB_CLIENT_ID` / `GITHUB_CLIENT_SECRET`.

### Step 6. Production settings (Desktop → cloud → Production environment, then Push to Cluster)
Run the CLI `./build` first (James does this) so `${APP_NAME}` expands. Never hand-edit `.larakube.json`.
- `APP_URL=https://cloud.larakube.app`
- `SEARCH_INDEXING=true` (production only)
- the six OAuth values above, `LARAKUBE_GOOGLE_PLATFORM_CREDENTIALS`
- `LARAKUBE_CATALOG_DO_TOKEN` (a read-only DigitalOcean token: regions read, sizes read)
- platform state: `LARAKUBE_PLATFORM_STATE_BUCKET`, `_ENDPOINT`, `_ACCESS_KEY_ID`, `_SECRET_ACCESS_KEY` — a **separate** R2 bucket (e.g. `larakube-cloud-production-state`) with a token created under **R2 → Manage API tokens**, Object Read & Write, that bucket only. Not the general Cloudflare API tokens page (it can't scope to a bucket).
- `LARAKUBE_RUNNER_IMAGE` = the stable digest (step 2)
- `LARAKUBE_RELEASE_UPLOAD_TOKEN_HASH` (SHA-256 of the token the CLI's `templates.yml` uses for production)
- do **not** set `OPENBAO_TOKEN`, `LARAKUBE_K8S_TOKEN`, `LARAKUBE_JOBS_NAMESPACE`, `LARAKUBE_CALLBACK_BASE_URL` (install.sh makes them unnecessary)

### Step 7. Templates into production's catalog
Production starts with no published template releases. Publish them with the CLI repo's `templates.yml` workflow (`workflow_dispatch`, `environment: production`, app slugs), whose GitHub environment holds `LARAKUBE_TEMPLATE_SIGNING_KEY`, `LARAKUBE_RELEASE_UPLOAD_TOKEN` and the variable `LARAKUBE_CLOUD_URL`. **UNVERIFIED:** whether the `production` GitHub environment exists with those secrets.

### Step 8. Deploy, then check
Deploy from Desktop. Then, read-only:
- pods healthy, `php artisan migrate:status` has nothing pending;
- `/`, `/apps`, `/privacy`, `/terms`, `/robots.txt`, `/sitemap.xml` return 200; `robots.txt` allows indexing and points at the sitemap; responses do **not** carry `X-Robots-Tag: noindex`;
- `php artisan catalog:refresh-providers` once, so prices show without waiting a day;
- the same feature tests as staging (section 2).

---

## 4. After production (not blockers)

1. **Cloudflare proxy for Cloud** (not on today). First make Cloud trust Cloudflare's IP ranges and read `CF-Connecting-IP`, or every visitor shares Cloudflare's IPs and the per-IP rate limits lock everyone out together; set SSL "Full (strict)". Turn proxying on through the LaraKube CLI/Desktop DNS setting, not by hand. Then edge-cache `/api/v1` and add a rate-limit rule. Plans: `cloud-shield-origin-lockdown.md`.
2. **CLI and Desktop read `multi_instance` from Cloud** (drop the CLI's `ClusterTool::supportsMultipleInstances()` list as the source; "Cloud is the template source", no built-in lists).
3. **Two media systems in Cloud:** the store's `app_media` table and Antigravity's Spatie media library (`media` table). Pick one.
4. **Pricing tiers** (Free / Pro / Premium apps, priced by value; check each paid app's license first: n8n is source-available, not open-source). Draft: `cloud-pricing-tiers-draft.md`.
5. **Mail on DigitalOcean servers:** the CLI's mail setup opens ports in the DigitalOcean firewall with the token, but Cloud never gives app installs the token. Decide how Cloud opens mail ports.
6. **ADR 0042 env-key classifier:** Antigravity's branches `refactor/env-key-classifier` and `feat/env-key-overrides` are unmerged; they need intended changes 4 and 5 before merging. `ReadsEnvSources.php` changed on develop since (the Dotenv parser); rebase carefully.
7. **Local dev cleanup:** James's local Cloud still uses `LARAKUBE_JOBS_NAMESPACE=larakube-jobs` and `LARAKUBE_K8S_TOKEN`; remove both in Desktop's Local Dev env so it uses `cloud-local-jobs` (whose role has `get` on jobs). OrbStack's disk is near full: the kubelet keeps deleting the unused local runner image (`larakube-runner:dev`); rebuild with `runner/scripts/dev.sh build --cli=../cli-sync-wt` when a local Job shows `ErrImageNeverPull`. ~27 GB of reclaimable Docker volumes are James's call (they hold databases).
8. **Flaky tests:** Cloud tests that call helpers defined in other test files fail when run alone (pass in the full suite); CLI `GarageBootstrapIntegrationTest` failed once in a full run and passed alone.
9. **Edge caching of public HTML** for guests only, after the Cloudflare work (session cookies make it unsafe otherwise).

---

## 5. Rules that bit us (do not repeat)

- **Test as a guest in a real browser** before calling a public page done: the legal pages passed server tests but crashed in the browser for guests.
- **Check a runner end to end** in a Job-shaped container (`--read-only --user 10001`, `/tmp` and `/home/runner` tmpfs), not just that commands exist.
- **Never run PHPStan on a subset of files** (wipes its cache; the hook goes from seconds to minutes). Run the whole thing or let the hook do it.
- One heavy process at a time (no PHPStan alongside the test suite).
- Look for a maintained package before hand-writing one (the sitemap).
- Never write the client company's name (see James's rules), real partner domains, or fake prices. Always say "LaraKube CLI", never "LaraKube" alone.
- Desktop runs project commands (`cloud:configure`, deploys, dotenv push): tell James which button; don't run them.
- Don't handle James's real secrets in chat; they go into Desktop's settings.
- Commit messages: Conventional Commits, body says why, plus the co-author trailer used in this repo. Commit when a feature is done, not per tweak.

---

## 6. Reference

- **DigitalOcean custom scopes** (Cloud's help box lists them): account read; droplet create, read, delete; ssh_key create, read, delete; firewall create, read, update, delete; tag create, read; regions, sizes, actions, image, snapshot, vpc read. Delete/update entries are inferred from scope names (DigitalOcean doesn't publish per-endpoint scopes).
- **Contexts:** staging `larakube-35.236.161.146`; local `orbstack` (namespace `cloud-local`, OpenBao `openbao-openbao-test` in `larakube-secrets`).
- **Local dev Cloud:** `https://cloud.test` (never ad-hoc localhost servers). Front-end checks run in the node pod: `kubectl --context orbstack -n cloud-local exec deploy/node -c node -- sh -c 'cd /var/www/html && npm run check && npm run types:check'`.
- **Local secrets migration done:** the local Cloud's five old-folder secrets were copied to `secret/data/cloud-local/teams/…` and repointed; old copies remain in `secret/data/teams/…` as a fallback.
