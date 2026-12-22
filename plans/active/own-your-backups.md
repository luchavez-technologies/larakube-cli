# Own your backups: one storage account, every server

**Status:** Approved in direction by James. Phase 0 is a check; nothing is built. Written for Antigravity to build.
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
2. **Images: answered.** No official `age` image exists (community builds only), so use OpenSSL public-key encryption in the image the CronJob already runs, `alpine/openssl`. Envelope encryption: a random key per backup encrypts the archive (`openssl enc`), and the public key encrypts that random key (`openssl pkeyutl -encrypt -pubin`). Check that image's latest tag when building.
3. **Quota: not measured yet.** Needs the kiri run in Phase 1.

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

### Phase 2: one space only (CLI)

- `backup:run --guest=<token>` and `backup:restore --guest=<token>`: only that guest's namespace, its Commons tenant database (dumped with the **guest's own** database login), its bucket, and its declared volumes and secrets.
- `backup:schedule --guest=<token>` and `backup:unschedule --guest=<token>`: a CronJob inside the guest's namespace, with a Role limited to that namespace, the destination key and the public key as Secrets there.
- Must fit the guest's ResourceQuota (Phase 0 numbers).
- **Done when:** on kiri, two guests and the host each back up; each guest's restore touches only its own space; the guest CronJob has no permission outside its namespace.

### Phase 3: the host's backup leaves opted-out spaces alone (CLI)

- The host's whole-server backup and restore skip any guest namespace marked as backing up itself (a label on the namespace, set by `backup:schedule --guest` **after** its first successful run, removed by `backup:unschedule --guest`).
- `backup:status` lists those spaces as "backed up by the renter" with their last success time (time only; no access to their data).
- **Done when:** a host restore of an older backup leaves an opted-out guest's newer data untouched, and the space comes back into the host's backup after `backup:unschedule --guest`.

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
- When a rental ends, the final backup goes to the renter's storage if connected; otherwise the host keeps it 30 days as the terms say.
- Trial guests: no automatic backups; they can turn it on by upgrading.

## Decisions for James

1. Failing renter backups: who is told after how many days, and does the host's backup take the space back? (Recommended above.)
2. Which paid plan includes it.
3. Whether Cloud may keep an encrypted copy of the unlock key (convenient) or never (safer). Recommended: off by default, opt-in.

## Sources

- Cloudflare OAuth for third-party apps: https://developers.cloudflare.com/fundamentals/oauth/ and https://developers.cloudflare.com/changelog/post/2026-06-03-public-oauth-clients/
- R2 bucket-scoped API tokens: https://developers.cloudflare.com/r2/api/tokens/
