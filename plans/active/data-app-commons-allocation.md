# Data apps get their Commons database, Redis and storage, then batch 1 (Planka, Metabase, Chatwoot, Resume)

**Status:** Approved 2026-12-11. Steps 1 and 2 committed to CLI `develop`; step 3 (owner check on cloud.test) is next.
**Parent plan:** [`apps-as-data.md`](apps-as-data.md) (the "Gap found" and "Batch 1" sections).
**Spans:** the LaraKube CLI (engine), the runner (release only), LaraKube Cloud (app packages). A pointer lives in `cloud/plans/active/data-app-commons-allocation.md`.

## Context

- `app:install` renders `${requires.postgres.*}` and `${requires.redis.*}` placeholders, but **nothing creates the Commons database, its login, or the Redis index**. Only the built-in `*:init` commands allocate, through `InteractsWithPlex`.
- Kuma works because it needs only a volume. **Umami, Kutt, Yopass and n8n are published on production now and would fail on install**: the pods start with no database. Their parity tests pass because they compare manifests only.
- Every app in the next batch needs Postgres, so this blocks the batch.

## Decisions

1. **One naming rule for every data app, no per-app overrides.** The database, its login and the Redis tenant are `<slug>_<instance>`, dashes as underscores (`AppSpec::commonsTenant()`). The instance comes from the address, as everywhere else. This is the canonical rule the built-in commands already use, so a data install adopts a live built-in install's data. The one exception today, Resume's upstream-named `reactiveresume_*`, is dropped. No live Resume install exists on our clusters.
2. **Database logins go through `DatabaseLogins` (ADR 0052), never a copy of the built-in SQL.**
   - OpenBao owns the login when installed, otherwise a Secret in the Commons namespace.
   - The password is delivered into the app's own credentials Secret under `db-password`, which the manifests already read. The OpenBao delivery uses an ExternalSecret with `creationPolicy: Merge`, so the Secret's other keys stay.
   - A real login proves it before the install continues. A failure stops the install with the failed step and its fix.
3. **Redis uses a numbered index on the shared Valkey login, as built-in apps do today.** `RedisLogins` keeps the shared login on while any tenant needs it. Per-app Valkey logins need each app's manifests to pass a username and password; that is a follow-up.
4. **S3 gets its own bucket and its own key, through `StorageLogins`.** This is the service `plex:join` already uses for projects (commit `995b059c`). Never the Commons admin key (`plex-admin`): built-in tools still use it, and it can read, write and delete every bucket on the Commons.
   - The bucket is `<slug>-storage-<instance>`, as the renderer already names it. It's created with `PlexService::createBucket()` and registered like a project's bucket.
   - The key is allowed on that bucket only, and checked with a signed listing before the install goes on.
   - It is delivered to its own Secret, `<name>-storage` (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`), never merged into the credentials Secret: `StorageLogins` writes the whole Secret.
   - New placeholders `${requires.s3.credentials_secret}`, `${requires.s3.access_key_key}` and `${requires.s3.secret_key_key}` let manifests read it. The host and port come from the Commons' storage driver (SeaweedFS or Garage), not a hard-coded `seaweedfs-s3`.
   - **One cost on SeaweedFS:** it loads keys only when it starts, so a **new** app's first install restarts it, and S3 pauses for a few seconds for every app on that Commons. Reinstalls and updates reuse the key, with no restart. Garage grants keys live. A SeaweedFS too old to read per-app keys stops the install with "run `plex:init` first".
   - **Yopass's package is broken today:** it generates random `s3-access-key`/`s3-secret-key` values that no storage backend knows. It switches to the new placeholders and drops those two secrets.
5. **Bindings the caller already chose win.** If Cloud (or `--inputs-file`) passes a database name or Redis index, or binds a service to an external provider, the allocator leaves it alone.
6. **Remove keeps the data** (ADR 0024). `app:remove` deletes the app's Kubernetes objects and leaves the database and Redis index, so a reinstall finds them. A purge for data apps is a follow-up.

## Steps

### 1. Allocator (LaraKube CLI): drafted, tests passing, not committed

- `app/Apps/CommonsAllocator.php`:
  - reads the Plex Commons spec;
  - for each `requires.*` with `source: commons`: Postgres or MySQL gets a `DatabaseLogins::ensure()` login and is registered in the Plex registry; Redis gets `PlexService::allocateRedisIndex()`;
  - returns the bindings with `database`/`user` or `db_index` filled in.
- **Still to add for S3** (decision 4): bucket + `StorageLogins::ensure()` + the new placeholders and driver-aware host, with tests for:
  - key delivery;
  - a reinstall that reuses the key;
  - Garage versus SeaweedFS hosts;
  - an old SeaweedFS refused;
  - a failed check reporting its fix.
  
  Then the Yopass package fix in Cloud.
- `AppLifecycleManager::install()` calls it after the credentials Secret exists and before rendering. `app:update` goes through `install()`, so an app installed before this fix gets its database on its next update.
- The bindings are saved in the install record (`meta.bindings`), so later updates reuse the same names.
- `ManifestRenderer` uses `AppSpec::commonsTenant()` for its default, so the two can't drift.
- Tests (`tests/Unit/Apps/CommonsAllocatorTest.php`, 12 passing):
  - login name, delivery Secret and key;
  - Redis index and registry write;
  - no Commons, a missing service (required or optional);
  - caller bindings and external services untouched;
  - a failed login reports its step and fix;
  - the name equals the built-in command's name for Planka, Metabase, Chatwoot, Umami, Kutt and n8n.
- `AppLifecycleCommandsTest` gets a fake Commons. The full suite still has to pass at commit.

### 2. Record the rule (LaraKube CLI docs)

- ADR 0048: add decisions 1 to 4 above as an amendment ("Commons resources for data apps").
- `docs/apps/app-yaml.md`: say what `requires.*` with `source: commons` now creates, and document the three new S3 placeholders.

### 3. Release the engine before anything uses it

The order matters, because Cloud must never offer an install the runner can't finish:
1. Commit to CLI `develop`. That publishes the canary CLI and runner.
2. Owner check on cloud.test (dev runner): install **Umami** from Cloud on a test server, open it, log in, remove it. Then install it again and confirm the data is still there.
3. Merge CLI `develop` into `main` (the owner approves) → v0.38.0 and a new `stable` runner. **Adopt now** on production.
4. Owner check on production: install Umami on `demo-server`, then remove it.

### 4. Batch 1 packages (LaraKube Cloud)

For **Planka, Metabase, Chatwoot and Resume**, in `cloud/database/data/apps/<slug>/`:
- `app.yaml` with the built-in image version, its `sha256` digest pinned, the built-in resources, host prefix and probes;
- `manifests/*.yaml` translated from the Blade views into placeholders;
- the wiring each app has today:
  - Planka: Postgres, SMTP, VPN. No OIDC: Planka moved SSO to its paid edition in v2.2.0.
  - Metabase: Postgres. The built-in `--no-plex` SQLite mode becomes an input with a SQLite alternative, as n8n does.
  - Chatwoot: Postgres, Redis, SMTP, OIDC, white label.
  - Resume: Postgres and S3 (its own key, decision 4). Its bucket becomes `resume-storage-<instance>`, replacing the built-in `reactive-storage-*`.
- In the LaraKube CLI, add each one to the real-package parity test (`PilotGoldenAdoptionDiffTest`). It renders the Blade output and the package for the same inputs and compares names, images, ports, mounts, Services and Ingress.
- Commit to Cloud. The owner pushes; the deploy's seeder signs and publishes them. This deploy must come **after** step 3's runner is adopted.
- Owner check on production: install each on `demo-server`, open it, remove it.

### 5. Follow-ups, each its own small plan

- **Move the built-in tools off the Commons admin key** onto `StorageLogins`, as data apps already are.
- **Per-app Valkey logins for data apps** (manifests pass a username and password), so the shared Valkey login can be turned off on customer Commons too.
- **Purge for data apps** (`app:remove --purge` drops the database and frees the Redis index).
- **Retire the five pilots' built-in PHP and Blade**, once each has installed live through `app:install`.
- **Vaultwarden** needs an `argon2id` secret kind; **Pocketbase** needs `DataTool` collision checks and `data:wire` metadata.

## Verification

- `composer test` in `cli/` and `php artisan test` in `cloud/` pass through the commit hooks.
- The parity test covers all five pilots plus Planka, Metabase, Chatwoot and Resume.
- Live, run by the owner:
  - Umami on cloud.test, then on production;
  - each batch-1 app on production: install, open, remove;
  - reinstall keeps the data.
- **Done when:** an app needing Postgres or Redis installs from a signed release with no built-in code involved, and adding the next such app is only a folder in `cloud/database/data/apps/`.
