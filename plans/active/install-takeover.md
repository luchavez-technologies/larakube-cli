# Install takeover: a team's own CI deploys its app, without LaraKube Cloud

**Status:** ready for handoff. Not started.

**Decision record:** Cloud ADR 0005 (`cloud/docs/decisions/0005-auto-update-is-a-paid-convenience-with-a-free-exit.md`). The parent plan is `cloud/plans/active/auto-update-paid-and-takeover.md` (this is its Phase 3).

**Repos and branches:**
- **cli:** most of the work. Use branch `feat/app-takeover` from `develop`. The owner opens and merges the pull request.
- **desktop:** Phase D. Use branch `feat/app-takeover`.
- **cloud:** Phase C, on `develop`. Never push `cloud`; the owner does.

---

## Read before starting

- **Read these first:**
  - the workspace `AGENTS.md`;
  - `cli/CLAUDE.md` (how tests fake Process and Http, one test file per command, Conventional Commits);
  - CLI ADRs 0014, 0018, 0019, 0025, 0048, 0054 and 0059.
- **Hard rules for this work:**
  - **Never run `./build`.** The owner does.
  - **Never touch a live cluster except the local `kiri` context,** and there only through LaraKube CLI commands, not hand-made `kubectl` patches.
  - **Run the full suite before calling a phase done:** `composer test` in `cli`. Run `composer analyse` on its own, never at the same time as the suite, and never on a subset of files.
  - **Use Laravel Prompts for every prompt and table.** A command needing input must use `RequiresFlagsWhenNonInteractive::flagOrPrompt()` and throw `MissingFlagException` when it runs non-interactively without the flag.
  - **Every command is idempotent:** running it again updates in place and never duplicates.
  - **Run `git status --porcelain` before each commit.** Other agents edit these repos; commit only your own files.
  - **Write no dates or history in code comments.** Never write a real customer or company domain; use `example.com`.
  - **Say "LaraKube CLI", "LaraKube Cloud" or "LaraKube Desktop",** never "LaraKube" alone, in user-facing text.
- **At each STOP:** write what you did, what you found, and the test results into "Progress" at the bottom of this file. Then stop and wait for the owner.

## What already exists (verify, don't rebuild)

| Need | Existing piece |
|:--|:--|
| Update an existing install from a local package, keeping its saved answers and bindings | `app:update {environment} --path=<dir> --domain=<host> --context=<ctx> --no-interaction` (`app/Commands/App/AppUpdateCommand.php`) |
| Find an install by its address | `ToolRegistry::on($kubectl)->entriesBySlug($slug)`: each entry has `host`, `namespace`, `instance`, `version` and `spec_configmap` |
| Make a package (app.yaml and manifests) for a version | `cloud:app:package --repo-file= --release-file=` (`CloudAppPackageCommand`, `Services/Onboarding/AppPackage.php`, `ReleaseListing.php`) |
| Namespace-scoped access with a kubeconfig | `cluster:grant --edit --namespaces=<ns> --name=<id> --output=<path>` (`ClusterGrantCommand`) |
| Store CI secrets with the user's own login | `PushesBuildEnvToCi`: `detectCiPlatform()`, `setGithubSecret()` (`gh`), `setTeaSecret()` (`tea`, Forgejo), `resolveGlabCommand()` (GitLab) |
| The publish workflow LaraKube Cloud's setup pull request writes | `resources/views/k8s/ci/publish-image.blade.php`, rendered by `CloudRepoFilesCommand::writeWorkflow()` into `.github/workflows/larakube-publish.yml` |
| Proven deploy steps (rollout wait, smoke test, rollback when no migrations changed) | `resources/views/k8s/cloud-pilot-deploy*.blade.php` |
| Waiting until every Deployment of an install runs the new version | `CloudAppsUpdateCommand::started()` |

## The goal

A team whose app LaraKube Cloud installed on their own server runs one LaraKube CLI command, or clicks one Desktop action. After that:
- every push to their branch builds the image (as today) **and deploys it to that same install** from their own CI: GitHub Actions, Forgejo Actions or GitLab CI;
- LaraKube Cloud is not needed, and stops updating that install by itself;
- the install keeps its namespace, data, address and saved answers.

**Out of scope:**
- free trials on the shared demo server;
- store installs of other teams' apps;
- plan gating (Phase 1 of the parent plan).

---

## Phase 0: settle three design points (no feature code)

Answer each in "Progress" with evidence: file and line, or a test run on `kiri`.

**1. Where CI gets the listing.**
- `ReleaseListing` needs `slug`, `name`, `description`, `category`, `prefix` and `env` choices. Today they come from Cloud.
- **Expected answer:** at takeover time, read them from the install's saved spec (the ConfigMap named by the registry entry's `spec_configmap`, loaded with `AppSpecStore`). Write them into the repo as `.larakube/release.json`, without `repository` and `tag`, which CI fills in for each version.
- **Check that the saved spec really has every field.** If one is missing, list it and propose where it comes from. **STOP** if no source without Cloud exists.

**2. Exactly which permissions `app:update --path` needs.**
- It touches more than the app's namespace: at least the registry ConfigMap in `larakube-shared`, and possibly Plex Commons bindings and storage classes.
- Find every API call it makes by running it on `kiri` against a test install, with a kubeconfig from `cluster:grant --edit --namespaces=<install ns>`. Record each "forbidden" error and the smallest Role or ClusterRole rule that fixes it.
- **The result must not include:** Secrets outside the app's namespace, `exec`, or anything cluster-wide beyond `get` on what it reads.

**3. How CI runs the LaraKube CLI.**
- Install a pinned version with the official `install.sh` (checksum checked) in the workflow. The LaraKube CLI runs in CI, never on the server.
- Record the install line and how long it takes.

**STOP.** Report all three.

## Phase A: the deploy-only credential (CLI)

- **Add `cluster:grant --deployer`,** a new role preset beside `--read`, `--edit` and `--admin`, built from the Phase 0 permissions. It:
  - binds a dedicated ServiceAccount, `larakube-deployer-<instance>`, in the install's namespace;
  - adds only the extra rules Phase 0 proved are needed (for example `get` and `update` on the registry ConfigMap by name);
  - returns a kubeconfig like the other presets.
- **Idempotent:** a second run keeps the same ServiceAccount and token. `--rotate` makes a new token.
- **Revoking:** check that `cluster:revoke` removes it cleanly, and extend it if not.
- **Tests:**
  - the generated RBAC has exactly the allowed rules;
  - a second run changes nothing;
  - revoke removes the ServiceAccount and its bindings.

**STOP.**

## Phase B: the takeover and hand-back commands (CLI)

- **New command: `app:takeover {host}`.** Run it inside the app's repo checkout, from the operator's machine, with flags for non-interactive use (`--context=`, `--branch=`, `--yes`, `--json`). It:
  1. finds the install by `host` in the registry, and refuses if there's no match or the slug doesn't match the repo's `.larakube.json`;
  2. writes `.larakube/release.json` from the saved spec (Phase 0, point 1);
  3. mints the deployer credential (Phase A);
  4. stores it as the CI secret `LARAKUBE_DEPLOY_KUBECONFIG` (base64) with the existing helpers, on whichever host `detectCiPlatform()` finds (GitHub, Forgejo or GitLab);
  5. records the takeover in `.larakube.json`, under the publish environment's `release` (for example `deploy: { host, branch }`), so that **regenerating the workflow keeps the deploy job**, including when Cloud's `cloud:repo:files` rewrites it;
  6. writes the deploy job into the workflow (see "The workflow"), and for GitLab a `.gitlab-ci.yml` equivalent;
  7. marks the install as deploying from CI on the cluster: `deploys_from: ci` in its own spec ConfigMap's meta (`AppSpecStore::DEPLOYS_FROM`), which the deploy-only credential can read, and on its registry entry with the existing `ToolRegistry` API. `app:update --path` on a cluster that isn't local accepts only an install with this mark (ADR 0060), and the install lifecycle already carries it forward on every update;
  8. prints a summary table (Laravel Prompts `table()`) and the next step: commit and push the changed files. **Don't push for the user.**
- **New command: `app:handback {host}`.** It:
  - removes the deployer credential;
  - deletes the CI secret where the helper can;
  - removes the deploy job and the `deploy` setting;
  - clears `deploys_from` on the registry entry and in the spec ConfigMap's meta.

  LaraKube Cloud can then update the install again.
- **Both are idempotent.** Running either twice is safe, and a partly finished run is completed.

**Guard against two updaters:**
- `cloud:apps:update` and `app:update` **without** `--path` refuse an install whose registry entry says `deploys_from: ci`, with the message: "This install deploys from its own CI. Run app:handback to let LaraKube Cloud update it again."
- `app:update --path` (the CI path) is allowed.

**Tests** (`AppTakeoverCommandTest.php`, `AppHandbackCommandTest.php`; fake every Process call and every Http call):
- each git host stores its secret through the right tool;
- a second run changes nothing;
- the refusal in `cloud:apps:update`;
- regenerating the workflow keeps the deploy job.

**STOP.**

## Phase B2: the workflow (CLI templates)

- **Extend `publish-image.blade.php`** with an optional `deploy` job, rendered only when the takeover setting exists. It runs after the image is published (`needs:` the publish job), and:
  1. checks out the repo at the same commit;
  2. installs the pinned LaraKube CLI (Phase 0, point 3);
  3. writes the kubeconfig from `LARAKUBE_DEPLOY_KUBECONFIG` to a temporary file, never printed;
  4. builds the repo snapshot and release files, and runs `cloud:app:package` with the image `repository`, the new `tag` and its digest. If Phase 0 shows packaging straight from a checkout is cleaner, add a non-cloud `app:package` command instead, and say why in Progress;
  5. runs `app:update production --path=<package> --domain=<host> --context=<ctx> --no-interaction --json`;
  6. waits for every Deployment to roll out (reuse `started()`'s logic, or call a small command for it), then runs the smoke test from `cloud-pilot-deploy*.blade.php` against `https://<host>/up`;
  7. **on failure:**
     - roll back to the previous version only when the release changes no migrations, using the same rule as `cloud-pilot-deploy`;
     - otherwise fail loudly, and say how to roll back by hand.
- **The same deploy steps for GitLab** in the GitLab pipeline template.
- **Tests:**
  - render snapshots with and without a takeover, for GitHub and GitLab;
  - the kubeconfig is never echoed;
  - the job needs the publish job.

**STOP.**

## Phase C: LaraKube Cloud (cloud repo, `develop`)

- **When an update fails with the refusal message,** set the install's `follows_branch` to false. Show **"Deploys from your own CI"** on the install, and stop offering Update there.
- **On the Project's Installs tab, a "Deploy without LaraKube Cloud" section,** with:
  - the LaraKube CLI install line;
  - `larakube app:takeover <host>`, with a copy button;
  - the Desktop download link;
  - an **Open in Desktop** button with `larakube://apps/takeover?host=<host>`. It carries no secrets or codes, since Desktop asks before doing anything.
- **Follow `cloud` rules:**
  - `<Choice>`, never a native select;
  - a Lucide icon on every button;
  - plain words for non-developers;
  - tests in Pest, run on the host, never in a pod.
- **Tests:**
  - the refusal turns `follows_branch` off;
  - the section renders with the host.

**STOP.**

## Phase D: LaraKube Desktop

- **Handle `larakube://apps/takeover?host=…`,** like `app/Listeners/OpenCloudAttachLink.php` and `app/Support/CloudAttachLink.php` do:
  - find the local project whose repo matches;
  - confirm with the user;
  - run `app:takeover <host>` as a Run, streamed like other Runs.
- **Add a "Deploy from your own CI" action** on an installed app that belongs to a local project.
- Run `php artisan native:migrate` too if you add a migration.

**STOP.**

## Phase E: prove it (with the owner)

On `kiri` first, then the owner's own server once the owner approves. Never on someone else's server.

1. Take over a test install whose repo is on GitHub, and one on the Forgejo at `git.luchtech.dev`.
2. Push a change: CI builds and deploys it, and the page shows the change.
3. Push a broken change: CI fails, and the site keeps serving the previous version (rolled back when no migrations changed).
4. **Disconnect the server from LaraKube Cloud, push again, and see it still deploy.**
5. Run `app:handback`: LaraKube Cloud can update the install again.

Write the "Deploy without LaraKube Cloud" docs page from what actually ran.

---

## Progress

- [x] **Phase 0** — completed (no feature code written; ready for owner sign-off on the open choices below).

### Phase 0 findings

#### 1. Where CI gets the listing

- **Verified source (`AppSpecStore::load()`):** The saved spec ConfigMap (`{component}-app-spec-{instance}`, loaded at `cli/app/Apps/AppSpecStore.php:83-120`) stores `spec.yaml`, `meta.json`, and `manifests.json`. Comparing every field `ReleaseListing` (`cli/app/Services/Onboarding/ReleaseListing.php:15-60`) needs against `AppPackage::appYaml()` (`cli/app/Services/Onboarding/AppPackage.php:130-182`) and `EnvExamplePlan` (`cli/app/Services/Onboarding/EnvExamplePlan.php:51-155`):
  - `slug` ← `$spec->slug` (`AppPackage.php:135`) — exact.
  - `name` ← `$spec->name` (`AppPackage.php:134`) — exact.
  - `description` ← `$spec->description` (`AppPackage.php:138`) — exact.
  - `category` ← `$spec->category` (`AppPackage.php:137`) — exact.
  - `prefix` ← `$spec->hosts[0]['prefix']` (`AppPackage.php:170`; fallback `$spec->slug`) — exact.
  - `env` choices:
    - `setting` ← `$spec->settings[]` (`key`, `label`, `help`; `EnvExamplePlan.php:102-120`) — exact.
    - `ask` ← `$spec->inputs[]` with `env` (`env`, `label`, `description` → `help`, `required`; `EnvExamplePlan.php:123-138`) — exact.
    - `generate` ← `$spec->secrets[]` (excluding `app-key`, `AppPackage.php:164`) with `length`; exact uppercase key comes from `manifests/app.yaml` (`manifests.json`, matching `env[].valueFrom.secretKeyRef.key === $secret['name']`, `AppPackage.php:288-290`) or `strtoupper(str_replace('-', '_', $secret['name']))` — exact.
    - `skip` (recovered with `.env.example` at takeover time): `app.yaml` does not list skipped keys, so a non-secret, non-empty `.env.example` key that the publisher explicitly set to `skip` would otherwise default back to `fixed` (`EnvExamplePlan.php:59-70`). Because `app:takeover` runs inside the repo checkout, comparing `.env.example` (after filtering out `managed` / `packageKeys`) against `$spec->settings`, `$spec->inputs`, `$spec->secrets`, and `$spec->env` recovers explicit `skip` entries cleanly.
    - `fixed` ← keys in `$spec->env` (minus `AppPackage::defaults()` and `unlistedSuggestions`), plus default for remaining non-secret non-empty `.env.example` keys.
    - Non-impacting omission: `required: true` on `setting`/`fixed`/`generate` is only a publish-time validation check (`EnvExamplePlan.php:83-89`) and is not emitted into `app.yaml`.
- **Two packaging gaps found (no Cloud dependency needed, small CLI additions in Phase B/B2):**
  1. **Digest support:** `AppUpdateCommand` enforces `requireDigests: true` (`cli/app/Commands/App/AppUpdateCommand.php:175, 185`; `AppSchema.php:922-938` requires `images.app.digest` matching `/^sha256:[a-f0-9]{64}$/`). Today `AppPackage::appYaml()` (`AppPackage.php:139-141`) emits only `repository` and `tag`, while LaraKube Cloud injects `digest` later (`cloud/app/Services/Catalog/DataAppReleaseBuilder.php:34, 101`). Adding an optional `digest` field to `ReleaseListing` and writing `images.app.digest` in `AppPackage` lets CI pass `steps.build.outputs.digest` (`publish-image.blade.php:144`).
  2. **Packaging directly from checkout (`app:package`):** `cloud:app:package` (`cli/app/Commands/Cloud/CloudAppPackageCommand.php:25-56`) expects synthetic `--repo-file=` (`RepoSnapshot`) and `--release-file=` JSON files. Adding a non-cloud `app:package` command (reading `.larakube.json`, `.env.example`, and `.larakube/release.json` directly from the checkout, plus `--repository=`, `--tag=`, `--digest=`, `--output=`) avoids building JSON snapshots in shell across GitHub, Forgejo, and GitLab workflows.

#### 2. Exactly which permissions `app:update --path` needs (measured on `kiri` + code trace)

- **Live test on `kiri`:**
  1. Generated a realistic `laravel-go` package (`p0-probe` v0.0.1 and v0.0.2) via `cloud:app:package` with `database: postgres`, `cacheDriver: redis`, `objectStorage: seaweedfs`, `settings`, `secrets`, and `env`.
  2. Installed v0.0.1 onto `kiri` via `larakube app:install local --path=... --domain=p0-probe.dev.test --context=kiri --allow-undigested --no-interaction --json` → created namespace `larakube-p0-probe`, allocated Plex Commons Postgres/Redis/SeaweedFS bindings and saved them in `ConfigMap/p0-probe-app-spec-p0-probe-dev-test` (`meta.json`), and registered the install in `Secret/larakube-tools-registry` (`larakube-shared`).
  3. Minted an `edit`-scoped kubeconfig via `larakube cluster:grant --edit --namespaces=larakube-p0-probe --name=p0-probe --context=kiri`.
  4. Ran `app:update local --path=.../v2 --domain=p0-probe.dev.test --context=larakube-larakube-p0-probe --allow-undigested --no-interaction --json` with that kubeconfig → **failed immediately** with `App 'p0-probe' is not registered on this cluster.`
  5. Probed each Kubernetes API call with the scoped kubeconfig, then cleaned up completely using `app:remove` and `cluster:revoke`.
- **Forbidden errors & code findings:**
  1. **Hard blocker — `ToolRegistry` is a `Secret`, not a `ConfigMap` (`cli/app/Services/ToolRegistry.php:24-26, 332, 348, 375`):**
     - Verbatim `kiri` error: `Error from server (Forbidden): secrets "larakube-tools-registry" is forbidden: User "system:serviceaccount:larakube-access:p0-probe" cannot get resource "secrets" in API group "" in the namespace "larakube-shared"`.
     - `AppUpdateCommand.php:78-79` reads `Secret/larakube-tools-registry` in `larakube-shared` (fatal if forbidden). `AppLifecycleManager.php:219` writes back to it (return value ignored, but registry `version` goes stale). While `larakube-tools-registry` contains only metadata (no credentials), `larakube-shared` also holds other apps' `*-database-*`/`*-redis-*`/`*-storage-*` Secrets, and the Phase 0 rule forbids **any Secrets outside the app's namespace**.
     - **Recommended design (decision needed before Phase A):** Allow `app:update --path --domain=<host>` to fall back to loading `{component}-app-spec-{instance}` directly inside the app's own namespace when `ToolRegistry` cannot be read, and skip `ToolRegistry::registerSlug()` when registry access is absent. That keeps the deployer credential **100% confined to the app's own namespace** (zero Secrets outside the namespace, zero ClusterRoles, and a compromised CI cannot alter other apps' registry rows or clear its own `deploys_from: ci` guard). Trade-off: `larakube-tools-registry`'s cached `version` field is not updated by CI (live version lives in `spec_configmap`'s `meta.json.version` and the Deployment image; `tool:list`/`tool:show` can prefer `spec_configmap` when `deploys_from: ci`).
     - **Alternative:** Grant a namespaced `Role` in `larakube-shared` pinned to `resourceNames: ["larakube-tools-registry"]` (`get`, `patch`, `update`), or migrate `ToolRegistry` from `Secret` to `ConfigMap` first.
  2. **`HostClaims::assertFree` (`cli/app/Apps/HostClaims.php:32`):**
     - Verbatim `kiri` error: `Error from server (Forbidden): ingresses.networking.k8s.io is forbidden: ... cannot list resource "ingresses" in API group "networking.k8s.io" at the cluster scope`.
     - Non-fatal: `HostClaims.php:33-36` ignores `! $result->ok` and continues. No cluster-wide rule needed.
  3. **`assertTraefikMiddlewaresSupported` (`cli/app/Apps/AppLifecycleManager.php:910`):**
     - Verbatim `kiri` error: `Error from server (Forbidden): customresourcedefinitions.apiextensions.k8s.io "middlewares.traefik.io" is forbidden: ... cannot get resource "customresourcedefinitions" in API group "apiextensions.k8s.io" at the cluster scope`.
     - Never triggered for `AppPackage` apps (they emit no `Middleware`, and `AppLifecycleManager.php:904` skips the `vpn-only` `Middleware`). No cluster-wide rule needed.
  4. **`Namespace` apply (`cli/app/Apps/AppLifecycleManager.php:87`):**
     - `can-i patch namespaces` is `no`; `apply --dry-run=server` returned `unchanged`, and line 87 ignores the return value. No cluster-wide rule needed.
  5. **Plex Commons & StorageClasses:**
     - **Plex Commons:** Confirmed on `kiri` — `meta.json` stores `database`, `db_index`, and `bucket`; `CommonsAllocator::wanted()` (`cli/app/Apps/CommonsAllocator.php:138-140`) skips all already-allocated bindings, so `PlexService` is never called and **no `larakube-plex` or `exec` permissions are needed**. (Adding a brand-new backing service later still requires an operator run with admin context.)
     - **StorageClasses:** Never read anywhere in `AppUpdateCommand`, `AppLifecycleManager`, or `ManifestRenderer`.
  6. **Built-in `ClusterRole/edit` is too broad:** Verified on `kiri` that `kubectl auth can-i create pods/exec -n larakube-p0-probe` is `yes` under `--edit`, violating the no-`exec` rule. `--deployer` must therefore use a dedicated namespaced `Role` (in the install's namespace) with **no `pods/exec`**, **no `serviceaccounts`**, and **no RBAC**:
     - `apps`: `deployments`, `statefulsets` → `get`, `list`, `watch`, `create`, `update`, `patch`, `delete`
     - `apps`: `deployments/status`, `statefulsets/status`, `replicasets` → `get`, `list`, `watch` (needed for rollout wait `CloudAppsUpdateCommand::started()` and `kubectl rollout undo`)
     - `""` (core): `services`, `configmaps` → `get`, `list`, `watch`, `create`, `update`, `patch`, `delete`
     - `""` (core): `secrets`, `persistentvolumeclaims` → `get`, `list`, `watch`, `create`, `update`, `patch` (in-namespace only; no `delete` since `AppSpecStore::PROTECTED_KINDS` never deletes them)
     - `""` (core): `pods`, `pods/log`, `events` → `get`, `list`, `watch` (no `pods/exec`)
     - `batch`: `jobs` → `get`, `list`, `watch`, `create`, `update`, `patch`, `delete`
     - `networking.k8s.io`: `ingresses` → `get`, `list`, `watch`, `create`, `update`, `patch`, `delete`
     - `traefik.io`: `middlewares` → `get`, `list`, `watch`, `create`, `update`, `patch`, `delete` (for `--vpn-only` installs, `ManifestRenderer.php:273`)
  7. **Operational catch for CI kubeconfig path (`cli/app/Services/Kubectl.php:153, 174`):** `Kubectl::forContext()` hardcodes `KUBECONFIG=~/.kube/config` and ignores ambient `$KUBECONFIG`. In CI, either write the decoded kubeconfig to `~/.kube/config` (`chmod 600`), or add `--kubeconfig=` / ambient `$KUBECONFIG` support.

#### 3. How CI runs the LaraKube CLI

- **Current state of `cli/install.sh` (`cli/install.sh:15-97`, mirrored at `docs/static/install.sh`):**
  - Only supports `--stable` and `--canary` (no `--version <vX.Y.Z>`).
  - Performs **no checksum verification**; `cli/.github/workflows/ci.yml:217-257` does not upload a `SHA256SUMS` asset yet (though GitHub's Releases API exposes per-asset SHA-256 digests on `.assets[].digest`, e.g. `v0.48.0` `larakube-linux-x64` = `60,954,089` bytes, `sha256:e385df7a1f2a8c88b085d69e60da559731459c0a096018fbe9e51638bfe9e0ef`).
  - Uses unconditional `sudo install` (lines 96-97), which fails in root-only minimal CI containers lacking `sudo`.
- **Measured download time:** Downloading `v0.48.0/larakube-linux-x64` (58.1 MiB) from GitHub Releases took **4.83s**, and `sha256sum` matched GitHub's API digest (`e385df7a1f2a8c88b085d69e60da559731459c0a096018fbe9e51638bfe9e0ef`).
- **Proposed CI install mechanism:**
  1. Add `sha256sum artifacts/* > artifacts/SHA256SUMS` to `cli/.github/workflows/ci.yml:226` so every release publishes a checksums manifest.
  2. Extend `cli/install.sh` (and `docs/static/install.sh`) with `--version <vX.Y.Z>`, `--sha256 <hex>` (or automatic `SHA256SUMS` verification), and `sudo`-free execution when already root (or `--install-dir`).
  3. Resulting CI install line (~5s):
     ```bash
     curl -fsSL https://docs.larakube.app/install.sh | bash -s -- --version vX.Y.Z --sha256 <sha256>
     ```
     (Alternatively, download directly from `https://github.com/luchavez-technologies/larakube-cli/releases/download/vX.Y.Z/larakube-linux-x64` + `sha256sum -c` if the workflow should avoid depending on `docs.larakube.app`.)

### Owner decisions on Phase 0 (approved by James)

1. **Registry:** the deployer never reads or writes `larakube-tools-registry` or anything else in `larakube-shared`. `app:update --path --domain=<host>` loads `{component}-app-spec-{instance}` from the app's own namespace when the registry can't be read, and skips `ToolRegistry::registerSlug()` then. `tool:list` / `tool:show` read the version from `spec_configmap` for entries with `deploys_from: ci`.
2. **Role:** `--deployer` uses the dedicated namespaced Role listed in finding 6 (no `pods/exec`, no ServiceAccounts, no RBAC, no Secrets outside the namespace), not `ClusterRole/edit`.
3. **Packaging:** add a non-cloud `app:package` command that reads the checkout, and an optional `digest` on `ReleaseListing` written to `images.app.digest`. The workflow uses it.
4. **CLI in CI:** releases publish `SHA256SUMS`; `install.sh` (and `docs/static/install.sh`) gains `--version` and `--sha256` and skips `sudo` when already root. The workflow writes the kubeconfig to `~/.kube/config` with mode 600.

- [x] Phase A (code and tests on `feat/app-takeover`; not yet run on `kiri`)
- [ ] Phase B
- [ ] Phase B2
- [ ] Phase C
- [ ] Phase D
- [ ] Phase E

### Phase A: what was built

- **`cluster:grant --deployer --name=<install> --namespaces=<ns> --context=<ctx>`** mints `larakube-deployer-<install>` (ServiceAccount, Role, RoleBinding and bound-token Secret) in the install's own namespace, with exactly the finding 6 rules (`InteractsWithScopedRbac::appDeployerManifest()`). It writes a kubeconfig like the other presets (and returns it under `--json`).
  - Covers exactly one namespace; refuses `--cluster`, `--read`, `--edit` and `--admin`; never creates a missing namespace (a missing one means the wrong cluster or name).
  - Idempotent: everything is `kubectl apply`, and the token Secret is kept, so a second run hands back the same token. `--rotate` deletes the token Secret first, so the next apply issues a new one (also works for teammates).
- **`cluster:revoke <ns> --deployer --name=<install>`** deletes the RoleBinding, Role, token Secret and ServiceAccount by name. Nothing in `larakube-access` or cluster scope is touched. Deleting the app's namespace also removes it.
- **Decision 1:** when the registry lists no install, `app:update --path --domain=<host>` rebuilds the row from `{component}-app-spec-{instance}` in the app's namespace (`AppNamespace::for()`, so guest spaces work). It then passes `register: false` to `AppLifecycleManager::install()`, which skips `registerSlug()` and the cluster-wide backup refresh. Without `--domain` it still refuses.
- **Not done yet (Phase B):** `tool:list` / `tool:show` reading the version from `spec_configmap` for `deploys_from: ci` entries. That flag doesn't exist until `app:takeover` writes it.
- **Tests:** `ScopedRbacTest` (exact rules, nothing outside the namespace, safe names), `ClusterGrantNonInteractiveTest` (mint, guards, rotate order), `ClusterRevokeCommandTest` (revoke removes the four pieces only), `AppLifecycleCommandsTest` (update with an empty registry succeeds and writes nothing to it; no host still refused).
- **Still to prove on `kiri`** (after `./build`): mint the credential for an installed app, run `app:update --path` with it, and confirm `kubectl auth can-i create pods/exec` is `no`.
