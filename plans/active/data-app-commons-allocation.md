# Data apps get their own Commons resources and logins, then batch 1 (Planka, Metabase, Chatwoot, Resume)

**Status:** Approved 2026-12-11. Steps 1 to 3 are on CLI `develop` (not pushed): first allocator `30e8ab30`, then handlers, per-app Valkey logins and engine choice. The Yopass `14.8.1` fix is in the Cloud working tree. Next: step 5 (Cloud), then the release in step 6.
**Parent plan:** [`apps-as-data.md`](apps-as-data.md) (the "Gap found" and "Batch 1" sections).
**Spans:** the LaraKube CLI (engine), the runner (release only), LaraKube Cloud (requirement kinds and app packages). A pointer lives in `cloud/plans/active/data-app-commons-allocation.md`.

## Context

- `app:install` rendered `${requires.postgres.*}` and similar placeholders, but **nothing created the Commons database, its login, the Redis index or a bucket**. Only the built-in `*:init` commands allocate, through `InteractsWithPlex`.
- Kuma works because it needs only a volume. **Umami, Kutt, Yopass and n8n are published on staging and production and would fail on install**: the pods start with no database. Their parity tests pass because they compare manifests only.
- Apps differ in what they need:
  - Some support several database engines (Postgres, MySQL, MariaDB, SQLite).
  - Some need other Commons services, such as Meilisearch for search.
  
  A fix per service or per app would repeat for every new app, so the engine is generalized once.

## Goal

**Every data app gets its own resource and its own login for each Commons service it uses.** Never a shared or admin credential. Adding an app, or a new kind of Commons service, needs no change to the allocator or the renderer.

## Decisions

1. **One naming rule for every data app, no per-app overrides.**
   - Database, database login, Redis login and Redis tenant: `<slug>_<instance>`, dashes as underscores (`AppSpec::commonsTenant()`).
   - Bucket: `<slug>-storage-<instance>` (`AppSpec::commonsBucket()`).
   - Search index prefix: `<slug>_<instance>_`.
   - The instance comes from the address, as everywhere else. The database rule is the one the built-in commands use. Resume's built-in `reactiveresume_*` / `reactive-storage-*` names are dropped; no live Resume install exists on our clusters.
2. **Each Commons service kind has one handler,** in `App\Apps\Commons\`, implementing one contract. For one app the handler:
   1. creates the resource (database, index, bucket, search key scope);
   2. creates the app's own login through the existing login service;
   3. delivers the login to the app's own Secret, `<name>-<kind>`;
   4. proves the login works, and on failure stops the install with the failed step and its fix;
   5. returns the binding (names, host, port, URL, Secret name).

   `CommonsAllocator` only loops over the handlers. **A new Commons service kind is one handler class plus its tests.**

   | Kind | Handler uses | Login | Delivered keys |
   |---|---|---|---|
   | `database` (Postgres, MySQL, MariaDB) | `DatabaseLogins` (ADR 0052) | Own role on its own database | `DB_USERNAME`, `DB_PASSWORD` |
   | `redis` | `PlexService::allocateRedisIndex()` + `RedisLogins` | Own Valkey login on its own index, applied live | `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_URL` |
   | `s3` | `PlexService::createBucket()` + `StorageLogins` | Own key on its own bucket | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` |
   | `search` (Meilisearch) | New, small: the Meilisearch keys API | API key limited to `<slug>_<instance>_*` indexes | `MEILI_KEY` |

3. **One placeholder set for every kind:** `${requires.<kind>.host|port|url|credentials_secret}` plus kind-specific names:
   - `database`, `user`, `engine` for databases;
   - `db_index` for Redis;
   - `bucket`, `region`, `internal_url`, `public_url` for S3;
   - `index_prefix` for search.

   The delivered key names are fixed (table above), so manifests write them directly. `${requires.<kind>.url}` never holds a password. An app that reads only a URL gets it from the Secret's `REDIS_URL` (or similar) through `$(VAR)` in its args.
4. **Apps list the database engines they support, in order of preference:**

   ```yaml
   requires:
     database:
       engines: [postgres, mysql, mariadb, sqlite]
   ```

   - Install uses the engine the user picked, if any, else the first one the Commons offers.
   - **SQLite** needs no Commons; the app gets a volume instead.
   - Manifests choose their variant with `when: requires.database.engine == 'mysql'`.
   - This replaces `sqlite_alternative` and n8n's own database input.
5. **The existing keys keep working.** Signed releases can't change, so `requires.postgres`, `requires.mysql` and `requires.redis` stay readable as aliases for `database` (one engine) and `redis`. So do their current placeholders, including `password_secret_name` / `db-password`, which is delivered into the credentials Secret as step 1 does today. New packages use the new format.
6. **Bindings the caller already chose win.** If Cloud (or `--inputs-file`) passes names, or binds a service to an external provider, the handler leaves it alone.
7. **Remove keeps the data** (ADR 0024). A purge for data apps is a follow-up.

## What it costs on a server's Commons

- **Postgres, MySQL, MariaDB:** a new role and database; nothing else is touched.
- **Valkey:** logins are applied live, with no restart.
  - Valkey's shared default login stays on while any tenant still uses it (built-in tools do).
  - `RedisLogins` turns it off by itself once every tenant has its own login.
- **SeaweedFS:** loads keys only when it starts.
  - The **first** install of each S3 app restarts it, and storage pauses for a few seconds for every app on that Commons.
  - Reinstalls and updates reuse the key, with no restart. Garage grants keys live.
  - A SeaweedFS too old to read per-app keys stops the install with "run `plex:init` first".
- **Meilisearch:** a key is created through its API, with no restart.

## Steps

### 1. Allocator, first version (LaraKube CLI): done, `30e8ab30` on `develop`

- `CommonsAllocator` runs in `AppLifecycleManager::install()`; `app:update` goes through it too.
- It creates:
  - a database login through `DatabaseLogins`;
  - a Redis index on the shared login;
  - a bucket and its own key through `StorageLogins`.
- The default Commons S3 host is now the `seaweedfs` Service. It was `seaweedfs-s3`, which exists only when the Commons has a public S3 host.
- Also in this step:
  - ADR 0048 amendment;
  - `app-yaml.md` table;
  - 17 allocator tests;
  - full suite passing.
- The Yopass package fix (own S3 key, package `14.8.1`) is in the Cloud working tree, not committed.

### 2. Generalize into handlers, with per-app Valkey logins (LaraKube CLI): done

- Add the `CommonsHandler` contract and the `DatabaseHandler`, `RedisHandler` and `StorageHandler` classes. They move step 1's code into the handlers.
- `RedisHandler` adds a `RedisLogins` login (decision 2). `RedisLogin` gained `podSelector`: data apps share `larakube-shared`, so `RedisLogins` finds a data app's pods by its tool and instance labels (not by the namespace's `laravel-secrets`) before it turns the shared login off. A data app's Secret holds `REDIS_USERNAME`, `REDIS_PASSWORD` and `REDIS_URL` (index included).
- Found on the way: `app:update` deep-merged a saved Commons binding into a new external one, so a rebind to RDS kept the Commons Secret name. A service whose `source` changes now starts from the new binding alone.
- Found on the way: `app:install` never set cluster facts, so Yopass's `when: cluster.has_s3` was always false. The renderer now sets `cluster.has_<key>` and `requires.<key>.enabled|engine|source` from the bindings.
- The renderer reads the binding a handler returns, and keeps the old aliases (decision 5).
- `AppSchema` accepts `database`, `search` and `engines`.
- Tests:
  - each handler: create, reuse on reinstall, failed check with its fix, caller bindings untouched;
  - the old keys still render the same manifests (the five pilots' parity test stays green with no package change).

### 3. Database engine choice (LaraKube CLI): done

- `requires.database.engines`, picked as in decision 4.
- SQLite gets a volume.
- `${requires.database.engine}` is available in `when:`.
- Tests:
  - the engine pick (user choice, Commons order, SQLite fallback);
  - a MySQL package rendering;
  - n8n's current package still rendering unchanged.

### 4. Search handler (LaraKube CLI), when the first data app needs it

- Before building, check Meilisearch's documentation (AGENTS.md rule) that keys limited to index patterns are in the free edition and work on the Commons' pinned version.
- Then `SearchHandler`, with tests. No app in batch 1 needs search, so this waits for the first one that does.

### 5. Cloud understands the new format (LaraKube Cloud)

- `DataAppReleaseBuilder::canonicalRequirements()` knows only `postgres`, `redis` and `s3`. Add:
  - `database` with its engines;
  - `mysql`;
  - `search`.
- Add the matching `RequirementKind` values and the "this server offers it" check on the install page (`InstallableApps`).
- A database requirement is met when the server's Commons offers **any** listed engine, or when SQLite is listed.
- Commit the Yopass `14.8.1` fix here too: its Redis address moves to `$(REDIS_URL)` from its Secret, since its login now has a password.

### 6. Release, in this order

Cloud must never offer an install the runner can't finish:
1. Commit steps 2 and 3 to CLI `develop`; the canary CLI and runner publish.
2. Owner check on cloud.test (dev runner). Install **Umami** from Cloud on a test server, then:
   - open it and log in;
   - remove it;
   - install it again, and confirm the data is still there.
   
   Then install **Yopass** and upload a file, which proves its S3 key.
3. Merge CLI `develop` into `main` (the owner approves) → v0.38.0 and a new `stable` runner. The owner adopts it on **staging**, then **production**. Until it's adopted, nothing changes live: Cloud keeps using v0.37.1.
4. Then commit step 5 and the batch-1 packages to Cloud. The owner pushes; the seeder signs and publishes on deploy.

   If this went before the runner, v0.37.1 would reject the new placeholders when it verifies the release. The install would fail cleanly before touching anything, but it would waste a run.
5. Owner check on production: install Umami on `demo-server`, then remove it.

**What stays the same on staging and production:**
- **Kuma on `demo-server`** has no requirements, so an update only re-renders it.
- **Built-in installs** are untouched by steps 1 to 7. Step 8 then removes the built-in code for every packaged app.
- **Releases already published** stay valid (decision 5).

### 7. Batch 1 packages (LaraKube Cloud)

For **Planka, Metabase, Chatwoot and Resume**, in `cloud/database/data/apps/<slug>/`:
- `app.yaml` with:
  - the built-in image version, its `sha256` digest pinned;
  - the built-in resources, host prefix and probes;
  - the new `database` / `redis` / `s3` format.
- No `db-password` secret: the handler delivers the login.
- `manifests/*.yaml` translated from the Blade views.
- The wiring each app has today:
  - **Planka:** Postgres, SMTP, VPN. No OIDC: Planka moved SSO to its paid edition in v2.2.0.
  - **Metabase:** `engines: [postgres, mysql, sqlite]`. Its built-in `--no-plex` mode becomes the SQLite engine.
  - **Chatwoot:** Postgres, Redis, SMTP, OIDC, white label.
  - **Resume:** Postgres and S3.
- In the LaraKube CLI, add each one to the real-package parity test (`PilotGoldenAdoptionDiffTest`). It compares names, images, ports, mounts, Services and Ingress with the Blade output.
- The translation is mechanical, so a cheaper model (Sonnet) drafts it. Claude reviews the diff and runs the parity test.
- Owner check on production: install each on `demo-server`, open it, remove it.

### 8. Extract, leave nothing in the LaraKube CLI

An app that ships as a Cloud package has no other copy. Owner's rule: no backup copy in the CLI, no fallback.

- **Cloud never falls back.** A data release the runner doesn't trust stops the install with `ReleaseNotInstallable`; the failed operation shows that reason. Done in Cloud.
- **Delete the nine apps' built-in code** (Kuma, Umami, Kutt, Yopass, n8n, Planka, Metabase, Chatwoot, Resume), in one commit:
  - `app/Commands/<Name>/*` (`init`, `logs`, `remove`, `show`);
  - `resources/views/k8s/<slug>/*`;
  - their vendor classes, `ClusterTool` cases and every match arm on them, traits used only by them, and their entries in `SharedClusterService`, `ToolFootprint` and `ToolInitCommands`;
  - their runner allow-list and smoke entries, and anything in Desktop that calls their verbs;
  - their built-in tests. `PilotGoldenAdoptionDiffTest` goes: it only compared against the Blade. Each package keeps a render test of its own output instead.
- **Every other app follows in batches:** package it and delete its CLI code in the same commit, never one without the other.
- **Until the local cache exists,** a CLI-only or Desktop-only user can't install these apps. Installed apps keep running.
- **Order:** lands after the runner adopted in step 6, since staging and production use the built-in path until then.

### 9. Infrastructure leaves too

"Everything" includes infrastructure: OpenBao, Zitadel, NetBird, Plex Commons, monitoring, Traefik and the rest.
- **To Cloud:** every manifest, image pin and piece of install logic.
- **Stays in the LaraKube CLI:** only generic engine code that reveals no template, such as the OpenBao API client behind `pushClusterSecret()` / `secrets:wire`, the Zitadel API calls `sso:wire` makes, and the VPN middleware it applies.
- **Same rule as apps:** package and delete in one commit, in batches, after the apps.
- **Cost, accepted:** building a cluster's base then needs Cloud's packages too, until the local cache exists.

### 10. One set of wire commands for every app: built, on `develop`

`mail:wire`, `sso:wire` and `vpn:wire` are the only wiring verbs, for built-in and data apps alike. `app:wire` goes.
- **The command does the provider side:**
  - `sso:wire` creates the Zitadel OIDC client;
  - `mail:wire` gets the sender's login;
  - `vpn:wire` creates the VPN middleware.
- **The package's `wiring:` section says the app side:** env names, the OIDC redirect path, the middleware name, which Deployments to restart. `AppLifecycleManager::wireSmtp()` / `wireOidc()` apply it, and a new `wireVpn()` joins them.
- **Data apps are found** by their spec ConfigMap (`<slug>-app-spec-<instance>`), with `--domain` picking the instance like everywhere else.
- **Also:** restart every Deployment of the app, not only the primary (the Chatwoot worker misses SMTP today), and make `app:install` with `vpn_only` and a later `vpn:wire` produce the same middleware.

Found and fixed on the way:
- a VPN-only data install pointed its Ingress at a Middleware nothing created (Traefik refuses such a route); the app now renders its own, and updates prune it;
- `app:update` dropped `vpn_only` and `proxied`, so an update made a VPN-only app public; both are now saved inputs.

Not built: wiring a data app to a non-Zitadel identity provider after install (the old `app:wire --provider=external`, which nothing called). `app:install` still takes external OIDC credentials.

### 11. VPN-only paths on a project: built, on `develop`

`vpn:wire <env> --path=/admin` (inside the project folder) saves the path on the environment (`vpnOnlyPaths`); `vpn:unwire <env> --path=/admin` removes it. The next deploy renders `overlays/<env>/vpn-paths-ingress.yaml`: a Middleware plus a second Ingress on the same hosts for just those paths, sharing the main Ingress's certificate. Removing the last path deletes the live Ingress and Middleware at once, since a deploy only applies what's rendered. For Filament, `/livewire` is a separate path; restrict it too if its requests must be VPN-only.

Original note:

`vpn:wire` restricts a whole tool. LaraKube Cloud's `/admin` needs one path of a project restricted while the rest stays public: a second Ingress for that path carrying the VPN middleware, set through a command and saved in the environment's config, never by hand-editing `.larakube.json`.

### 12. Follow-ups, each its own small plan

- **Built-in tools onto per-app logins.** Move them off the Commons admin S3 key and the shared Valkey login, as data apps already are.
- **Purge for data apps:** `app:remove --purge` drops the database, frees the Redis index and login, deletes the bucket and key.
- **Data install over a live built-in install** of the same app reuses its database. Before Cloud offers that, check what `DatabaseLogins` does to the built-in's password.
- **Engine picker in Cloud's install form.** Cloud sends no engine yet, so the LaraKube CLI takes the first engine the server's Commons offers. A picker sends `bindings.database.engine`, and could default to SQLite on small servers.
- **Vaultwarden** needs an `argon2id` secret kind.
- **Pocketbase** needs `DataTool` collision checks and `data:wire` metadata.

## Verification

- `composer test` in `cli/` and `php artisan test` in `cloud/` pass through the commit hooks.
- The parity test covers the five pilots and batch 1, and the five pilots render unchanged after step 2.
- Live, run by the owner:
  - Umami and Yopass on cloud.test, then Umami on production;
  - each batch-1 app on production: install, open, remove;
  - a reinstall keeps the data;
  - a second app on the same Commons can't read the first app's database, Redis index or bucket with its own login.
- **Done when:** an app needing any Commons service installs from a signed release with its own logins and no built-in code. Adding the next app is only a folder in `cloud/database/data/apps/`.
