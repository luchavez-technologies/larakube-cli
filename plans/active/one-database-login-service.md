# One service for database logins

Status: proposed, not started. ADR to write first: `docs/decisions/0052-one-owner-per-database-login.md`.

## The problem

Every database login (a project on Plex Commons, or a tool such as Forgejo or Zitadel) has one password that lives in up to four places: Postgres/MySQL, OpenBao, the app's Kubernetes Secret, and `.env`. About 30 commands each run their own copy of "create role, set password, register with OpenBao, read back, set up the sync":
- 29 `*:init` commands;
- `plex:join`, `plex:migrate`, `plex:provision` and `plex:rotate`;
- `secrets:wire` and `secrets:rotate`.

Any step that fails partway leaves the copies disagreeing. Fallbacks then hide the failure, and nothing ever logs in to check. This has caused incidents in Zitadel, Forgejo, Vaultwarden, Chat, Stalwart and now `plex:join`.

Two of these gaps are in the code today:
- **`plex:join` doesn't read the password back.** It registers the OpenBao static role, which immediately changes the Postgres password, but never reads the new one back. When the ExternalSecret then fails, it falls back to its own, now-wrong password.
- **A failed OpenBao read counts as "OpenBao isn't in charge".** `resolveManagedDbPassword()` then treats the request as a brand-new password. If OpenBao is sealed or the port-forward drops, the command overwrites the password that OpenBao owns.

## The rules

1. **Each login has exactly one owner, and only the owner writes the password.**
   - **OpenBao**, when it's installed. LaraKube never runs `ALTER ROLE ... PASSWORD` for these. It asks OpenBao to rotate, which sets Postgres itself.
   - **The cluster**, when OpenBao isn't installed. The owner is a Secret in the database's namespace. LaraKube sets Postgres from it, and only from it.
2. **The owner is recorded, not guessed.** A ConfigMap `larakube-database-logins`, in the namespace of the database it belongs to, lists each login with:
   - engine, role and owner;
   - where it's delivered: namespace, Secret and keys.

   A failed API call never changes the owner.
3. **No silent fallback.** OpenBao owns the login but is sealed, unreachable, or the sync can't be set up? The command stops and says which step failed and which command fixes it.
4. **The password goes only into Kubernetes Secrets, never into `.env`.**
   - `.env` keeps host, port, database and username.
   - `DATABASE_URL` comes from the Secret, built from a template where OpenBao is the owner.
5. **Every change ends with a real login.** A one-shot pod in the app's namespace loads the delivered Secret and connects, using the Commons database image, which is already pulled. If OpenBao owns the login, it first forces the ExternalSecret to sync and waits for it. Only a successful login counts as done.
6. **Running it again repairs it.** The service reads the current state and fixes only what differs, so a half-finished run is fixed by running the same command again.

## The service

`App\Services\Databases\DatabaseLogins`. Everything above goes through one method:

```php
$logins->ensure(new DatabaseLogin(
    engine: DatabaseDriver::POSTGRESQL,
    database: 'go_high_local',
    role: 'go_high_local',
    deliverTo: new LoginDelivery(namespace: 'go-high-local', secret: 'laravel-secrets',
        passwordKey: 'DB_PASSWORD', databaseUrl: true),
));
// returns LoginResult: ok, or the failed step + the command that fixes it
```

Also `check()` (read-only: compare the record, the owner and a real login) and `rotate()`. `ensure()` runs in this order:
1. Read the record. If there is none, pick the owner from what's installed now: OpenBao if it's installed, initialized and has the database engine mounted, otherwise the cluster.
2. Create the database and role if they're missing.
   - **Cluster owner:** set the password from the owner Secret, generating one only if that Secret doesn't exist.
   - **OpenBao owner:** create the role with no password, register the static role, then ask OpenBao to rotate it.
3. Deliver: an ExternalSecret if OpenBao is the owner, otherwise a plain Secret copied by the CLI. It always uses the delivery keys the caller asked for.
4. Check with a real login. Save the record.

## Where it runs (making it seamless)

- **`plex:join`, `plex:provision`, `plex:migrate`, `plex:rotate` and every `*:init`** call `ensure()` and drop their own copies of the steps.
- **`larakube up`** calls `ensure()` for the project's logins before "Waiting for the app to be ready". A broken login is repaired there, or `up` stops with the exact reason instead of "failed". Desktop's Up button gets this for free.
- **`secrets:status`** lists every login: owner, last rotation and "login works" yes/no. Desktop shows the same.
- **`heal` stays as it is,** for regenerating manifests. The repair lives in `ensure()`, so `up` and re-running `plex:join` or `*:init` are the repair.

## When OpenBao isn't installed

The cluster is the owner, and everything else is the same:
- logins work and are checked;
- `plex:rotate` changes a password on demand;
- nothing rotates on a schedule.

**Installing OpenBao later:** `secrets:wire` hands each recorded login over to OpenBao through `ensure()`. That means registering the role, rotating it, switching delivery to an ExternalSecret, then checking. The cluster-owned Secret is deleted only after the check passes.

## Rotation

- **Production:** OpenBao rotates on a schedule. 30 days is proposed as the default; it's 168h today.
- **Local:** no scheduled rotation. The rotation period is set to a year, so a sleeping laptop never wakes to a rotated password.
- **On demand:** `plex:rotate` and `secrets:rotate` call `rotate()`, which is the same code locally and in production, and it ends with the login check. That's how the OpenBao path gets tested on a local cluster: run the rotation on purpose and watch it pass, instead of waiting a week for it to happen by surprise.

### Zero-downtime rotation in production (phase 4)

OpenBao's static roles replace the password at once. Running pods keep working connections, but new connections fail until the ExternalSecret syncs (`refreshInterval: 5m`) and Reloader restarts the pods. For Laravel PHP, every request opens a new connection, so that's up to five minutes of errors on every rotation.

The fix is **alternating logins**:
- Each app gets two login roles, `<role>_a` and `<role>_b`, both members of one owner role. Each login is set to act as the owner role, so tables stay owned by the owner role whichever login ran the migration.
- A rotation changes the login the app is *not* using, points the Secret at it, and lets the restart roll out.
- The old login keeps working until the next rotation.

For MySQL and MariaDB this needs no owner role, because their tables have no owner.

## Local OpenBao must be boring

- **Phase 0:** find out why `openbao-openbao-test` on Kiri restarted 97 times in 7 days, when ESO, the cert controller and Reloader restarted 10 times each.
  - Suspects: the 1-second liveness timeout on a busy laptop, or memory (64Mi requested, no limit set).
  - Fix it in the OpenBao manifest, not by hand.
- **Auto-unseal already exists (ADR 0016).** Add a check that `ensure()` runs first: if OpenBao is sealed, unseal it automatically, or stop with `secrets:unseal`.

## Testing

**Pest, with every process and HTTP call faked:**
- each owner (OpenBao, cluster);
- OpenBao sealed: must stop, must not fall back;
- the sync fails: stops with a clear reason;
- the record is missing but the role exists: adopt it, don't overwrite;
- `up` repairs a broken login;
- `secrets:wire` hands logins over;
- MySQL and MariaDB versions of the above.

**A live script, `scripts/e2e/database-logins.sh`, on Kiri:**
1. `new` with Plex, then check the login;
2. `plex:rotate`, then check;
3. delete the OpenBao pod, wait for it to come back, then `up` and check;
4. a cluster without OpenBao: `new`, check, `plex:rotate`, check.

The user runs it after `./build`.

## Phases

0. ADR 0052, plus the OpenBao restart investigation.
1. The `DatabaseLogins` service and its tests, then `plex:join`, `plex:provision`, `plex:migrate`, `plex:rotate` and `up` on it. Projects work end to end, with OpenBao and without.
2. The 5 tools with OpenBao static roles move onto it: Zitadel, Grafana, Stalwart, Forgejo and Vaultwarden, plus `secrets:wire`, `secrets:rotate` and `secrets:status`.
3. The remaining `*:init` commands move onto it. Delete `resolveManagedDbPassword()`, `wireTenantDbSecret()`'s fallback callers, and the per-command copies.
4. Alternating logins for zero-downtime production rotation, plus the 30-day default.
5. Per-app credentials for the other Commons services, using the same owner, deliver and check steps:
   - **Garage:** a key per app, allowed only on its bucket (`garage bucket allow --read --write <bucket> --key <key>`).
   - **SeaweedFS:** an identity per app with `Read:<bucket>`, `Write:<bucket>` and `List:<bucket>`.
   - **Redis/Valkey:** an ACL user per app limited to its index with `db=<index>`. It must also allow DB 0, because a connection starts there. Valkey 9.1 added these rules; the Commons was moved to Valkey 9.2.2 for it.

   Apps lose the shared Commons S3 admin key and the shared Redis password.

   **Found before starting phase 5:**
   - **The Commons Valkey has no password at all.** Per-app users only isolate anything once the `default` user is switched off, and about 15 tools connect without a login today: CRM, ERPNext, errors, links, mail, notes, résumé, sheets, support, Yopass, design, git forge, Stalwart and others. So Redis goes in three steps:
     1. per-app users exist next to the open `default` user;
     2. every app and tool moves to its own user;
     3. `default` is switched off.
   - **SeaweedFS reads its identities from a file** that an init container builds from `plex-admin`, so adding an app's identity restarts the pod. Check whether `weed shell` `s3.configure` (identities kept in the filer, applied without a restart) fits better before building.
   - **Garage** needs no restart: `garage key create` and `garage bucket allow` run against the live server.
   - **Laravel Rust's S3 disk needs the crate's `s3` feature.** Done: scaffolding now turns on the `laravel-rust` features the blueprint needs (the database engine, `redis` and `s3`), adding but never removing any. The official skeleton (`laravel/rust`) ships `database-postgres`, `redis` and `sqs`.

No one-time migration code (pre-release rule). Existing tools are adopted by step 1 of `ensure()` (the role exists, OpenBao already owns it) the next time their `*:init` runs.

## Progress

- **Phase 0 done:**
  - ADR 0052;
  - OpenBao's health checks now wait 5 seconds, and liveness allows 6 failures before restarting it.
- **Phase 1 code-complete, not yet tried on a real cluster:**
  - `DatabaseLogins` exists.
  - `plex:join` creates its login through it.
  - `up` repairs the local login before deploying.
  - `plex:rotate` rotates recorded logins through it.
  - Every project workload loads a `database-login` Secret last, so it wins over anything stale.
  - `plex:migrate` and `plex:provision` still set a password directly. That's harmless: `plex:migrate` finishes with `plex:join`, which puts the owner's password back. `plex:provision` hands out a login for outside use and moves in phase 3.
- **Phase 5, S3 part, code-complete, not yet tried on a real cluster:**
  - `App\Services\Storage\StorageLogins` gives each project an S3 key of its own.
    - The owner is the `plex-s3-keys` Secret in `larakube-plex`, holding `<bucket>.access` and `<bucket>.secret`.
    - It's delivered to the app's `storage-login` Secret, which every workload loads last. `.env` no longer holds S3 keys.
    - It's checked with a signed bucket listing from a one-shot `curlimages/curl` pod, with the keys on stdin.
  - **Garage:** `key import` plus `bucket allow --read --write`, live. Checked against the v2.1.0 and v2.6.0 CLIs.
    - Garage's image has no shell, so the secret is passed as an argument to `kubectl exec`.
  - **SeaweedFS:** the init container adds an identity per key with `Read`, `Write`, `List` and `Tagging` on its own bucket. A new key needs one restart, which happens only when the check fails.
    - A SIGHUP also reloads the file (tested on 4.56) and could replace that restart later.
    - Tested on 4.56: a scoped key can't read, write or list another bucket, and can't create buckets.
    - An older Commons without the `plex-s3-keys` mount stops with "run `plex:init`".
  - `plex:leave` and `plex:evict` revoke the key. `plex:leave` also deletes the app's `database-login` and `storage-login` Secrets; before this, a leftover `database-login` kept overriding the self-hosted password.
  - The Commons tools still use the shared `plex-admin` key. Moving them is the next S3 step.
- **Phase 5, Redis steps 1 and 2 for projects, code-complete, not yet tried on a real cluster:**
  - `App\Services\Redis\RedisLogins` gives each project a Valkey login of its own.
    - The owner is the `plex-redis-users` Secret, holding `<user>.password` and `<user>.db`.
    - The rule is `~* &* +@all -@admin db=<index>`.
    - It's applied live with `ACL SETUSER … reset`, with commands on stdin, so nothing restarts.
    - It's delivered to the app's `redis-login` Secret: `REDIS_USERNAME` and `REDIS_PASSWORD` for Laravel PHP, or `REDIS_URL` with the credentials inside for Go and Rust. Both Go and Rust read only `REDIS_URL`, and their `.env` never overrides the process environment.
    - It's checked by logging in, selecting the index and writing a key that expires.
  - **Valkey's init container builds `/acl/users.acl` from the owner Secret** (SHA-256 hashes), and Valkey starts with `--aclfile`, so logins survive restarts.
    - Tested on 9.2.2: a `db=3` user can `PING` and `SELECT 3`, but gets `NOPERM` on any other index and on `FLUSHALL`, `SWAPDB`, `MOVE` and `CONFIG`. So no user needs index 0, contrary to the note above.
    - The `default` login is switched off on its own once every tenant with a Redis index has a login (see below).
    - An older Commons without the mount stops with "run `plex:init`".
  - `plex:leave` and `plex:evict` delete the login, and `plex:leave` deletes the app's `redis-login` Secret.
- **Phase 5, Redis next:**
  - **Move each Commons tool to its own login:** CRM, ERPNext, errors, links, mail, notes, résumé, sheets, support, Yopass, design and git forge. Each builds its Redis URL differently (URL, host/port, a command-line flag), and résumé uses index 0. Check each tool's support for usernames.
  - **Admin login and default off: built.**
    - The `larakube` admin login's password is `REDIS_ADMIN_PASSWORD` in `plex-admin`, added whenever a Commons with Redis is applied and never rotated. The init container writes it into the ACL file, and the metrics exporter logs in with it.
    - Every LaraKube CLI call to Valkey (logins, flush, key count) runs `valkey-cli` with commands on stdin and logs in as the admin first. Until Valkey has loaded the admin login, that first login fails and the open default is used.
    - `RedisLogins::syncDefault()` turns `default` off only when the admin password exists, every registry tenant with a `redis_index` has a login in `plex-redis-users`, and the admin login is created live and proven first. Otherwise it turns `default` back on. It records `_default: off` in the owner Secret, so a restart keeps it off.
    - A tenant counts as logged in only when its pods run with the login: every running pod in its namespace that loads `laravel-secrets` also loads `redis-login` and started after that Secret was created, and CronJob templates load it. The Secret is optional in the workloads, so a pod started while it was missing runs without a password. Found live: `larakube down` deletes the namespace, `up` brought back only `database-login`, and the default went off while Cloud's pods had no Valkey login. `up` now re-delivers the Valkey login and S3 key before deploying, through the same builders plex:join uses. The owner Secret records `<user>.namespace` for this. Found live on Kiri: `plex:join` switched default off before Cloud's pods had the login, and Cloud lost Valkey until `larakube up`.
    - It runs after a login is created or revoked, when a tool gets or releases an index, and at the end of a local `larakube up` once the pods are ready. So today, any Commons tool on the Commons Redis keeps `default` open, and the move above is what lets it close everywhere.
    - Tested on Valkey 9.2.2: the admin is created and proven, `default off` gives `NOAUTH` without a login, and `default on` restores it.

## Found while building phase 1 (not fixed yet)

- **One shared slot for every project's password.** The old `pushClusterSecret()` wrote every project's database password to one OpenBao key per environment, `secret/<env>/DB_PASSWORD`, so local projects overwrote each other. Nothing writes that key any more, but old values may still be there. `plex:join` also pushed the S3 keys to `secret/<env>/<SERVICE>_KEY_ID`, which nothing read; that push is removed. Leftover keys from both are harmless and can be deleted in OpenBao's UI.
- **Per-app credentials for S3 and Redis:** approved as phase 5 (see Phases).
- **Checked and ruled out: other projects' secrets in `laravel-secrets`.** `go-high-local` had `TELNYX_KEY`, `SLACK_*` and `RESEND_API_KEY`, but they came from the Laravel Go starter app's own `.env.example`, with empty values. The OpenBao sync is scoped per app (`dotenv:push` uses the app prefix).