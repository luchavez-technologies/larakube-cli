# Handoff: fix "Untrusted signing key 'local-2026-12-08'" (blocks Cloud app installs)

**Status:** RESOLVED (2026-12-11). Kept for the record; nothing here is left to do.

## Resolution

- **Bug 1 (old dev key):** an environment issue on cloud.test; the pods picked up the new key after a restart.
- **Bug 2 (`--release` ignored):** `CloudAppsInstallCommand::isDataAppRequest()` now treats a `ClusterTool` app as a data app only when `--release`, `--path` or `--inputs-file` is given (CLI `af829e6b`). Cloud's `latest` endpoint filters by format (`templates` or `app-yaml`), so legacy template fetches never get a data release (Cloud `b8e5681`).
- **Bug 3 (legacy fetches):** covered by the format filter above.
- **Found while rolling out:**
  - Releases must pin image digests. The pilots were pinned, and Cloud refuses to sign an unpinned image (Cloud `4891fcd`).
  - The PHP packaged into the LaraKube CLI binary has no sodium extension. `ReleaseVerifier` now uses `paragonie/sodium_compat` (CLI `2f885b13`, v0.37.1).
  - Cloud only sends `--release` to a runner whose `app.larakube.cli.trusted-keys` label lists the release's key (Cloud `ce2dfa9`, runner `3dccffa`/`8af1e19`).
- **Verified:** Kuma installed from a signed release on production, through the stable runner with LaraKube CLI v0.37.1.
**Parent plan:** [`apps-as-data.md`](apps-as-data.md), section "Handoff: Current State & Remaining Steps".
**Written:** 2026-12-11, for the next agent (Claude Code / OpenCode).

## Symptom

On `https://cloud.test`, server `hello-cloud`, installing **Uptime Kuma** fails within seconds:

```
Ensuring namespace larakube-shared...: ✓
LARAKUBE  Untrusted signing key 'local-2026-12-08'.
```

This happens with the stripped runner image `LARAKUBE_RUNNER_IMAGE=larakube-runner:dev-no-kuma`, built by `runner/scripts/dev.sh build --without=kuma`. That image has no built-in `kuma` templates, so the CLI has to download the release from Cloud.

The owner reports that Cloud's app installs are broken until this is fixed. Treat it as a regression, not just a dev-environment problem: see bug 3.

## What happened, in order

1. Cloud Admin made a new signing key, `local-2026-12-08`. Its private half is in OpenBao at `secret/data/cloud-local/platform/signing-keys/local-2026-12-08`. Its public key is `rxNq5Mvq1iY3twc+GjVUn+n615NfSZOvaxxT7tcEcSA=`.
2. `php artisan catalog:seed-pilots --publish` published `kuma`, `umami`, `kutt`, `yopass` and `n8n` signed with that key. For `kuma` this is release `2.5.12`, id `01m9adqhs7apt48y6fvkq884er`, `is_data_app: true`, files `app.yaml` and `manifests/shared.yaml`. These are now the **latest published releases** for those 5 apps.
3. The owner set `LARAKUBE_RUNNER_DEV_TEMPLATE_KEY=local-2026-12-08:rxNq5Mvq1iY3twc+GjVUn+n615NfSZOvaxxT7tcEcSA=` in `cloud/.env` (line 159).
4. **The running Horizon pod still reports the old value.** Checked with `kubectl --context kiri -n cloud-local exec deploy/horizon -c php -- php artisan tinker`:
   - `config('larakube.provisioning.dev.template_key')` gives `dev-store:+tMR3GHloZ8+tZTAoDEj+DJ4yb+QMFAwvl0gF8OBkqA=` (the OLD key);
   - `config('larakube.provisioning.image')` gives `larakube-runner:dev-no-kuma` (new, correct).
5. `OperationLauncher::developmentEnv()` (`cloud/app/Services/Provisioning/OperationLauncher.php` ~L596) passes that value to the runner Job as `LARAKUBE_TEMPLATE_DEV_KEY`. The runner's CLI (`cli/app/Support/Templates/TrustedKeys.php`) therefore trusts only `dev-store`, plus the production/staging keys in `cli/config/templates.php`. It rejects anything signed by `local-2026-12-08`.

## Bugs to fix

### Bug 1: Cloud runs with the old dev key (environment/config, local only)
- The image change took effect but the key change didn't. The env reload is partial or stale. Find out how `cloud/.env` reaches the `cloud-local` pods (a mounted file, a ConfigMap/Secret built from it, or `config:cache` at boot) and why one key updated and the other didn't. Check web too, not only Horizon: `OperationLauncher` runs in whichever process launches the Job.
- **Rules:** no ad-hoc `kubectl` patches (AGENTS.md "Command-Driven Fixes Only"). Use the project's official path (the LaraKube Desktop / `larakube` CLI env sync, or a normal pod restart that the owner runs) and tell the owner which command to run. A `php artisan config:clear` inside the pod followed by the owner restarting `horizon` and `web` is the likely remedy. Confirm before and after with the tinker command above.
- Don't commit `cloud/.env`.

### Bug 2: `cloud:apps:install` ignores `--release` for apps still in `ClusterTool` (CLI code bug)
`cli/app/Commands/Cloud/CloudAppsInstallCommand.php`, `isDataAppRequest()` (~L370):

```php
if (in_array($app, ['plex', 'openbao', 'external-dns'], true) || ClusterTool::tryFrom($app) !== null) {
    return false;   // <- runs before --release/--path/--inputs-file are checked
}
```

`kuma`, `umami`, `kutt`, `yopass` and `n8n` are still `ClusterTool` cases, so Cloud's `--release=2.5.12 --inputs-file=/secrets/inputs.json` is ignored. The command goes down the legacy `tool:init` path. That path then fetches the legacy *template* from Cloud (`kuma` is listed in `cli/config/templates.php` `downloadable`), which is what produces the key error.

Proof that the data path was never used: `deploy/web` logs in `cloud-local` show **zero** `GET /api/v1/apps/kuma/releases/...` requests. The earlier "successful" kuma install, `01m9ah8fnzr9aqze1b078fwdzn`, used the built-in Blade templates from the old `larakube-runner:dev` image, not Cloud.

**Fix:**
- If `--release`, `--path` or `--inputs-file` is given and the app isn't `plex`, `openbao` or `external-dns`, treat it as a data-app request even when `ClusterTool::tryFrom($app)` matches.
- Keep the plain no-flag `ClusterTool` path on legacy `tool:init`, so old Cloud versions and Desktop keep working.
- Add the release version to the JSON result, for example `result['release']`, so Cloud's Activity can show where an install came from.
- Tests:
  - extend `cli/tests/Feature/CloudAppsInstallCommandTest.php` / `cli/tests/Feature/App/DataAppCloudReleasePhase2Test.php`: `cloud:apps:install kuma --release=2.5.12 --inputs-file=...` must call `app:install`, never `tool:init`;
  - `cloud:apps:install kuma` with no flags must still call `tool:init`.

### Bug 3: legacy template fetches may now get releases signed by the new key (check, likely the "Cloud is broken" part)
- Seeding published data-app releases as the *latest* release for 5 apps that the legacy path also downloads (`downloadable` in `cli/config/templates.php`).
- Check what the legacy template endpoint (`templates:fetch` / `TemplatesFetchCommand`, `TemplateStore`) serves for `kuma` now.
  - If it now serves the data-app release (signed by `local-2026-12-08`), every runner or CLI that doesn't trust that key fails, including the normal `larakube-runner:dev` image as soon as built-in templates are missing.
  - Legacy template releases and data-app releases must not be mixed up. Either filter data-app releases (those with an `app.yaml` file, `AppRelease::isDataApp()`) out of the legacy template endpoint, or confirm it's already separate and document that.
- Also check Cloud's own app pages and install forms for the 5 pilots (`AppInstallSchema::latestReleaseFor`, `InstallableApps`, `AppFootprintResolver`) on `cloud.test`, and fix any page that errors.

## How to verify the fix (all three must hold)

1. The tinker check in Horizon **and** web returns `local-2026-12-08:rxNq5Mvq1iY3twc+GjVUn+n615NfSZOvaxxT7tcEcSA=`.
2. Installing Uptime Kuma from `cloud.test` with `larakube-runner:dev-no-kuma` succeeds.
3. `kubectl --context kiri -n cloud-local logs deploy/web -c php --tail=300 | grep api/v1/apps` shows `GET /api/v1/apps/kuma/releases/2.5.12` with status 200. Without that line the install did not come from Cloud.

Then remove kuma, switch back to `larakube-runner:dev`, and check that a plain non-data app (for example `pocketbase`) still installs through the legacy path.

## Building after the CLI fix
- The runner bakes in the `cli/` **checkout**, so the owner doesn't need `./build` for this. Never run `./build` yourself.
- Rebuild the stripped image: `cd runner && ./scripts/dev.sh build --without=kuma`. It imports into the current kube context, `kiri`.
- Check the image has the fix: `docker run --rm --entrypoint grep larakube-runner:dev-no-kuma -c "release" /opt/larakube-cli/app/Commands/Cloud/CloudAppsInstallCommand.php`.

## Repo state at handoff (2026-12-11)

**Other agents' work is uncommitted in these trees. Don't stage it, revert it or bundle it.**
- **`cli/`**
  - `develop` @ `1d671785`. Apps-as-data commits run up to `04aa42f2`.
  - Uncommitted WIP from another agent (the Redis/storage logins work): `app/Services/Redis/`, `StorageLogins`, Plex join/leave/evict, k8s blade/snapshot changes, `plans/active/one-database-login-service.md`. Leave it alone.
  - Ours, uncommitted: `plans/active/apps-as-data.md` (handoff section) and this file.
- **`cloud/`**
  - `develop` @ `ba3bc0a`, `main` @ `355de38` (needs a fast-forward). Nothing pushed.
  - Uncommitted changes that aren't ours: `.infrastructure/k8s/base/{horizon-deployment,laravel,reverb-deployment}.yaml`. Leave them alone.
  - Ours, uncommitted: `plans/active/cloud-admin-app-releases.md`.
  - `plans/active/github-app-onboarding.md`: never touch.
- **`runner/`:** `develop` @ `5be9286`, clean.
- **Local cluster:** context `kiri`, namespaces `cloud-local` / `cloud-local-jobs`. `orbstack` is not running. OpenBao policy already includes `platform/*`, applied by `./deploy/engine/install.sh kiri cloud-local`.

## Rules (from AGENTS.md)

- **Never:** run `./build`, use `--no-verify`, push, patch the cluster with `kubectl`, or hand-edit `.larakube.json`.
- **Before calling it done:**
  - in `cli/`: run the full `composer test` + `composer format` + `composer analyse`;
  - in `cloud/`: run the full `php artisan test` + `vendor/bin/pint` + `composer types:check`.
- **Sandbox workarounds:**
  - PHPStan and the `cloud` pre-commit hook fail inside the sandbox with `EPERM` / `~/.kube/config`; rerun unsandboxed.
  - Cloud tests run on the host, never in a pod.
- **Commits:** Conventional Commits, for example `fix(apps): honour --release for ClusterTool slugs in cloud:apps:install`.
- **Cloud branches:** commit on `develop`, then `git checkout main && git merge --ff-only develop && git checkout develop`.
