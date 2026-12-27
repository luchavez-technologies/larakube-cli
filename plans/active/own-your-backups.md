# Own your backups: one storage account, every server

**Status:** Approved in direction by James. Phases 1, 1b, 2 and 3 are built and proven on kiri (object storage in Phase 3 is open). Phase 4 is next.
**Spans:** the LaraKube CLI (Phases 1–3), then LaraKube Cloud (Phases 4–5). A pointer lives in `cloud/plans/active/own-your-backups.md`.
**Replaces:** `backup-volume-discovery.md` and `backup-per-tool-declaration.md` (Phase 1 here is their goal, done through app packages).
**Builds on:** `portable-backups-and-cloud-jump.md` (format, scoped runs). Don't redo its decisions; where this plan needs one of its scopes early, build that scope the way that plan describes.

**Read first:**
- `AGENTS.md`;
- `cli/plans/active/guest-isolation-on-shared-servers.md` (guest namespaces; its status line is stale, it is built);
- `cloud/plans/active/shared-server-rent.md` and `shared-server-trials.md`;
- `cli/app/Traits/InteractsWithBackup.php`, `cli/app/Commands/Backup/*`, `cli/resources/views/k8s/backup/cronjob.blade.php`;
- `cloud/database/data/apps/n8n/app.yaml` (the first test app).

## Why

A person running n8n in a rented space on someone else's server has no backup they control. Today:
- the host's nightly backup covers the whole server, guests included, into the **host's** storage;
- the guest can't get their own copy;
- the host's whole-server restore can overwrite a guest's newer data;
- and app packages' `backup: volumes:` declarations are ignored by every backup command, so n8n's files aren't backed up even for owners.

## The idea

A person connects **one** storage account to LaraKube Cloud ("Connect with Cloudflare"). Cloud then keeps a nightly backup of everything that is theirs, on every server they touch:

- **servers they own:** a whole-server backup, as today;
- **spaces they rent:** a backup of their own space only (`larakube-guest-<token>`).

It is a **paid LaraKube Cloud feature** (convenience). Storage is billed to the person's own Cloudflare account, never to LuchTech.

## Rules (don't break these)

1. **Works without Cloud.** Every backup is an ordinary CronJob on the server, using official images. If the person leaves Cloud, backups keep running; only automatic setup on new servers stops.
2. **No LaraKube software on servers.** Same images as the existing backup CronJob.
3. **One bucket and one key per server.** A host has root on their server and can read anything on it, including the key. With a per-server key, a host can reach only the backup of their own server, never the person's other servers.
4. **Encrypt with a public key.** The server holds only a key that can lock backups. The key that unlocks them stays with the person (a recovery card, shown once; Cloud keeps an encrypted copy only if the person opts in). Use `age` recipients or OpenSSL public-key encryption, whichever has a maintained official image; check before choosing.
5. **Be honest about root.** Never say the host *can't* back up or read a renter's data. Say: "LaraKube's own backups leave your space out."
6. **Never GitHub- or Cloudflare-only.** R2 gets the one-click button; any S3-compatible storage works by pasting a key for one bucket.
7. Idempotent everything; standalone commands, no hidden flags; Laravel Prompts.

## Who is responsible: tell both sides

When a renter turns on their own backups, **both** the renter and the host are told, in Cloud and by email, so the host isn't held liable for the renter's data.

- **The switch happens only after the renter's first backup succeeds**, not when they connect storage. Until then the host's backup still covers the space.
- **Renter is told:** "Your space is now left out of the host's backups. You're responsible for your own copies. Last successful backup: …"
- **Host is told:** "<Renter> now keeps their own backups of their space on <server>. From <date>, your LaraKube backups leave that space out, and restoring it is no longer your responsibility."
- **The renter accepts this once**, when turning it on. Store who accepted and when; the host's notice records the date too.
- **When the renter turns it off, stops paying, or disconnects storage:** both are told, and the host's backup covers the space again from its next run.
- **Failing backups:** the renter is told after the first failure. Decision for James: if they keep failing for N days, does the host get told too, and does the host's backup take the space back? (Recommended: tell both after 3 days; the host's backup does **not** take it back unless the renter turns their own backup off. Otherwise "left out" isn't a promise.)
- Update the rent terms (`shared-server-rent.md`) with this split of responsibility.

## Phases

### Phase 0: checks (read-only, no code)

1. **Connect with Cloudflare.** Cloudflare offers self-managed OAuth for third-party apps (changelog 2026-06-03). Confirm, from Cloudflare's docs:
   - which OAuth scopes let Cloud create an R2 bucket and create an API token limited to one bucket (Object Read & Write, bucket-scoped access policy);
   - whether the client can be public (any Cloudflare user), and what the consent screen shows;
   - token lifetimes and refresh.
   If OAuth can't create bucket-scoped tokens, fall back to: the person creates one account token with the needed permissions, and Cloud uses it the same way. Write the answer into this plan before Phase 4.
2. **Images.** Confirm a maintained official image for the chosen public-key encryption.
3. **Quota.** Measure the backup Job's memory and disk on n8n with 1 GB of data, and check it fits a guest's ResourceQuota and LimitRange. If it doesn't, propose the headroom to add to slot sizes.

**Answers so far:**
1. **Connect with Cloudflare: partly answered.**
   - **Public client: yes.** A client starts private (only the creating account can use it). Made public, any Cloudflare user can authorize it. Going public needs a name, logo, client URL, scopes and a verified domain (DNS TXT `cloudflare_oauth_client_publisher=`). There is no Cloudflare review. **Public is permanent**, so test with a private client first.
   - **Grant type:** Authorization Code only (with or without PKCE).
   - **Consent screen:** lists the requested scopes. Verified domains get a badge. Optional scopes can be declined, so Cloud must handle a missing one.
   - **Scope names:** these match API token permission names, but the docs list them only through `GET /client/v4/oauth/scopes`, which needs an API token. **Still open:** whether an OAuth grant may create buckets and mint a bucket-scoped token. One third-party project asks for `workers-r2.write` and an optional `account-api-tokens.write`; that's unconfirmed. Settle it by calling the scopes endpoint and trying a private test client.
   - **Token lifetime and refresh:** not documented. Find out with the test client.
   - **Note:** R2's "Object Read & Write" works through the S3-compatible API only, which is what the backup Job uses.
2. **Images: answered, then changed.** No official `age` image exists, which first pointed at OpenSSL envelope encryption. Since then every backup step runs LaraKube's own backup-tools image, built on Alpine, and Alpine's own package `age` is 1.4.0 in Alpine 3.25, the same as upstream's latest (2026-12-01). So backup-tools v1.1.0 adds `age`, and renters' backups use it: its secret key is one 74-character line a person can keep on a recovery card (an RSA private key is thousands), and it authenticates what it decrypts, which `openssl enc -aes-256-cbc` does not.
3. **Quota: measured, and decided.** On kiri, n8n alone took a guest's whole limit (2 CPU / 2Gi limits from a 1 CPU / 1Gi slot), so the backup Job was refused. James decided the backup's room is the server owner's to give, while the storage and the key stay the renter's. Backup pods run under the `larakube-backup` PriorityClass (value 0, never preempts). The renter's `guest-quota` leaves that class out, and a small `guest-backup` quota covers only it (2 pods, 100m / 128Mi requests, 1 CPU / 512Mi limits), so the class buys nothing else. Disk moved to its own `guest-storage` quota, because a quota scoped by priority class can only count CPU, memory and pods. Proven on kiri: with the renter's quota full, the backup ran and completed. Existing spaces pick this up the next time their quota is applied.

### Phase 1: back up what app packages declare (CLI) — built, not yet run on kiri

What was built (differs from the first draft in two places, marked):
- `backupVolumeTargets()` also returns every installed package's `backup: volumes:` entries, guest spaces included (`InstalledDataApps::all()`). Each claim is found on the live workload (`findClaimMount()`), so the archive comes from the container that really mounts it; StatefulSets work too.
- **Changed:** `backup: volumes:` also sets each volume's size, so a volume marked `rebuildable: true` is sized but not backed up. Grafana's Prometheus, Loki and Tempo are marked.
- **Changed:** no `backup: secrets:` in the schema. Every package with `secrets:` has its credentials Secret (values generated at install time, such as n8n's encryption key) backed up as a third item type, `secret` ("app keys"). Publishers can't forget to declare it.
- Paused apps (0 replicas) are skipped and named (`paused` in the manifest) instead of failing the whole backup.
- The nightly CronJob is refreshed after every app install and removal (`BackupSchedule::refreshIfScheduled()`), keeping its schedule, timezone and pruning, so apps installed from Cloud are covered from the next night.
- The CronJob reads app keys through a ClusterRole limited to those Secret names, bound only in their namespaces; `backup:unschedule` removes every backup binding by label.
- `backup:restore --secret=<name>` puts the keys back; `cloud:migrate` and Cloud's suite runner pass app keys through.
- SecretTool's `backupVolume: true` path still works.
- **Still to do:** run it on kiri — n8n installed from the package (Postgres and SQLite), `backup:run`, then `backup:restore` of the database, the volume and the keys, and a saved credential still works. Also a later follow-up: archive paused apps' volumes through a helper pod so long pauses stay covered after old backups are pruned.

**Run on kiri:** n8n on Postgres and on SQLite both restored, from R2, with a saved credential still opening (database, volume and app keys). Bugs found and fixed on the way: the catalog download never asked for the `app.yaml` format; an install on SQLite still created a Commons database and login; `tool:pause` took each `app.yaml` component for its own Deployment.

### Phase 1b: consistent SQLite copies (CLI, app-schema, Cloud catalog)

A volume is archived with `tar` inside the running app. A SQLite database is two files that must match (`x.db` and `x.db-wal`); a write or checkpoint during `tar` leaves a pair that may not open or loses recent changes. The kiri test passed only because n8n was idle.

- **Package:** `backup.volumes[].sqlite: [<absolute paths>]`, each under one of that volume's `paths`. Additive: older LaraKube CLIs ignore it and keep using `tar`. A listed file that doesn't exist (the app runs on Postgres) is skipped. app-schema validates the key (absolute, under the volume's paths, no `..`).
- **Copy:** for a volume that lists SQLite files, the archive comes from a helper pod instead of the app's container. The pod runs on the app's node (`nodeName` from the app's pod; RWO allows pods on one node), mounts the same claim at the same path, runs `sqlite3 <db> ".backup '/tmp/snap/<name>'"` (SQLite's online backup: consistent while the app keeps writing, no downtime), then streams `tar` of the volume leaving out each listed file and its `-wal`, `-shm` and `-journal`, with the snapshots added under the original names (GNU tar `--transform`). The archive layout is the same as today, so `backup:restore` is unchanged. The pod is deleted afterwards, also on failure.
- **Permissions:** the CronJob's Role gains `pods` create/get/delete, only in namespaces holding such a volume, and only pods it labels `larakube.app/backup-helper`.
- **Image:** `ghcr.io/luchavez-technologies/larakube-backup-tools`, from its own repo (`luchavez-technologies/larakube-backup-tools`): kubectl, openssl, AWS CLI v2, sqlite3 and GNU tar on Alpine, multi-arch, released by `vX.Y.Z` tags. The CLI pins one in `App\Support\BackupTools`. Every step of the nightly CronJob runs it, replacing the three outside images it used.
- **Paused apps:** the same helper pod archives a paused app's volume, closing the follow-up above.
- **Packages first:** n8n. Then Grafana, Metabase, NetBird, PocketBase, Vaultwarden and WordPress, each checked for its real database path.
- **Done when:** on kiri, n8n on SQLite is backed up while a workflow writes every few seconds, and a restore opens with the last writes present; a paused app's volume is archived.

### Phase 2: one space only (CLI) — built, proven on kiri

**Proven on kiri:** two rented spaces, n8n on Postgres (`bkpa`) and n8n on SQLite (`bkpb`), each with its own key pair, backed up to R2 and restored. Restoring one changed nothing in the other, the restored space matched its backup exactly (a table and a file made after the backup were gone), and both apps came back serving.

**Found while testing, fixed:**
- backup-tools was still pinned at v1.0.0, which has no `age`; now v1.1.0.
- A restore only added back: a Postgres table or a file created after the backup survived it. Now a database restore first drops what the app's login owns (on Postgres in the same transaction as the load, so a failed restore changes nothing), and a volume restore empties what the archive covers before unpacking it, after reading the whole archive so a damaged one clears nothing. The volume part is shared with the server-wide restore, which had the same gap.
- A renter's backups shared the server's `larakube/` folder when both used one bucket, so one side's pruning could delete the other's runs. A renter's backups now live under `larakube-guest-<token>/`.

**Design:**

- **No Kubernetes API from the renter's Job.** The guest NetworkPolicy blocks private addresses, the API server included, and that stays. So the renter's backup never uses `kubectl exec`; everything it reads, it reaches directly:
  - **databases:** `pg_dump` / `mysqldump` over the network to the Commons (ports the guest policy already allows), as each app's **own** login, from its binding (`host`, `port`, `database`, `user`, `password_secret_name` / `password_secret_key`). The dump step runs the Commons' own database image, read from the running Commons at schedule time, so client and server versions always match. Postgres dumps use `--clean --if-exists --no-owner --no-privileges`, so the same login can restore them into its own database.
  - **buckets:** `aws s3 sync` from the Commons object store with the app's own storage key (`credentials_secret`), then `tar`.
  - **volumes:** mounted read-only into the Job (RWO allows a second pod on the same node; local-path volumes already pin the Job to that node). A volume listing SQLite files is copied with `sqlite3 .backup` in the Job itself, so no helper pod is needed.
  - **app keys:** the credentials Secret mounted into the Job, saved in the same JSON shape as the server-wide backup.
- **Encryption:** `age`, to a public key (recipient) kept in the renter's `larakube-backup-config` Secret. `age` 1.4.0 comes from Alpine's own package in the backup-tools image (v1.1.0). The CLI makes the key pair itself (X25519 through libsodium, Bech32 encoding), prints the secret key once as the recovery card, and never stores it. The server can only lock backups.
- **Fits the quota:** every step is an init container except a small upload container, so the pod's request is the largest single step, not their sum. `automountServiceAccountToken: false`.
- **Manifest:** same layout as the server-wide backup, plus `"encryption": "age"`, `"scope": "guest:<token>"`, and `bucket` items (`bkt-<name>.tar.gz`).
- **Commands:**
  - `backup:init <env> --guest=<token>`: destination Secret in the renter's namespace, key pair made and the secret key shown once (`--recipient=age1…` to bring your own).
  - `backup:schedule` / `backup:unschedule <env> --guest=<token>`: the CronJob `larakube-backup` in the renter's namespace. It's re-rendered after an app is installed or removed in that space.
  - `backup:run <env> --guest=<token>`: a one-off Job from the same template, waited for.
  - `backup:status` / `backup:list <env> --guest=<token>`.
  - `backup:restore <env> --guest=<token> --identity=<file>`: downloads and decrypts on the operator's machine with a local `age` (the secret key never reaches the cluster; asked for when `--identity` is omitted), then restores a database as the app's own login, a volume with the app scaled down, a bucket (`--storage=<bucket>`) with the app's storage key from a short-lived pod in the space, or app keys.
- The renter's Job has no Kubernetes access at all: no ServiceAccount token, no Role.

### Phase 3: the host's backup leaves opted-out spaces alone (CLI) — built, proven on kiri

- A space is marked with the namespace label `larakube.app/backed-up-by: renter`. The renter's Job has no API access, so the CLI sets the mark: after any renter backup that lands while the space has a schedule. `backup:schedule --guest` takes the first backup at once, so the mark follows straight away; if that backup fails, the server's backup keeps covering the space. `backup:unschedule --guest` removes the mark. Each change re-renders the server's CronJob.
- The server-wide backup (CronJob and `backup:run`) leaves out marked spaces' volumes, app keys and Commons databases (a skip list, since the database list is read live).
- The server's `backup:status` lists marked spaces with the time of their last renter backup, and nothing else of theirs.
- **Proven on kiri:** scheduling `bkpa` took its first backup and marked it; the server backup then skipped its database, volume and keys and still covered the unmarked `bkpb`; unscheduling put `bkpa` back.
- **Still open: object storage.** SeaweedFS is archived whole, so a renter's buckets are still in the server's backup, and restoring an older SeaweedFS archive would roll their buckets back too. Fixing it means copying buckets one by one instead of the whole store (James to decide).

### Phase 4: Connect with Cloudflare (Cloud)

- Account setting **Backups → Connect with Cloudflare**; also **Use other S3 storage** (paste endpoint, bucket and key).
- On connect, and whenever the person gets a new server or rented space, Cloud creates the bucket and bucket-scoped key for that server and runs the right command through the runner (`backup:schedule` or `backup:schedule --guest`). Add new verbs to the runner allow-list (see `AGENTS.md`).
- Recovery card with the unlock key, shown once, with a "save this" step before continuing.
- Store the OAuth tokens encrypted; ask for the smallest scopes Phase 0 found.
- Gate behind a paid plan; which plan is James's decision. No prices in this plan.
- **Done when:** on cloud.test with the dev runner, connecting a test Cloudflare account sets up a bucket and CronJob for a kiri server and a guest space, and disconnecting removes the CronJob but **never** deletes the bucket or its backups.

### Phase 5: notices, history and restore (Cloud)

- The notices in "Who is responsible", to both sides, with the acceptance record.
- Per server and per rented space: last backups, sizes, failures.
- Restore into the same space, or onto the person's own server (ties into "Move to your own server" and `portable-backups-and-cloud-jump.md`).
- **Built, not yet run on a server: history and restore for a rented space.** `backup:status --json` lists what each kept backup holds (`contents`: databases, volumes, storage, keys). `cloud:suite:run backups restore` accepts a rented space: the renter's secret key arrives in the payload, is written to a file only that run can read, passed as `--identity`, and deleted when the run ends. LaraKube Cloud checks the key against the stored public key before it starts the job, never saves it, and shows the history and a Restore dialog on the space page. The runner image carries `age` for the decrypt. This changes one earlier line: for a restore started from LaraKube Cloud, the secret key does reach LaraKube Cloud's own runner Job for that one run. It still never reaches the server being restored.
- When a rental ends, the final backup goes to the renter's storage if connected; otherwise the host keeps it 30 days as the terms say.
- Trial guests: no automatic backups; they can turn it on by upgrading.

## Decisions for James

1. Failing renter backups: who is told after how many days, and does the host's backup take the space back? (Recommended above.)
2. Which paid plan includes it.
3. Whether Cloud may keep an encrypted copy of the unlock key (convenient) or never (safer). Recommended: off by default, opt-in.

## Sources

- Cloudflare OAuth for third-party apps: https://developers.cloudflare.com/fundamentals/oauth/ and https://developers.cloudflare.com/changelog/post/2026-06-03-public-oauth-clients/
- R2 bucket-scoped API tokens: https://developers.cloudflare.com/r2/api/tokens/
