# `accounting:init` — Bigcapital

**Status:** ⛔ NOT STARTED — confirmed 2026-08-08: no `accounting:init` command and no `ClusterTool` case.

## Licensing — clear, with one thing to re-check

**AGPL-3.0.** Copyleft: free for commercial use, but network-deployed modifications
must be released under the same terms. LaraKube CLI deploys the stock image
unmodified and does not link to it, so this is distribution-neutral — same posture as
Teable. Add a line to `oss-tools-licensing-audit.md`.

⚠️ Re-check before building whether a hosted/paid tier gates any self-hosted feature.
Four tools were mis-assessed on exactly this today (Teable's admin panel, Chatwoot's
SAML, Infisical's OIDC, SendRec's OIDC). Nothing found so far suggests a paywall —
confirm it rather than inherit this sentence.

## Version — verify before pinning

Latest **tagged** release found: **v0.25.23**. The tag stream looks considerably
older than the project's activity, which usually means one of two things:

1. releases are cut rarely and `:latest` is the real channel, or
2. the summarised dates are wrong (this happened twice today).

Either way: **do not pin `:latest`**. Resolve the actual newest tag from GHCR before
writing the manifest; `scripts/check-images.php` will then verify it, and it treats a
bad tag as an outage because these Deployments are single-replica `Recreate`.

Note the images live under two registries in the docs (`bigcr.io/bigcapitalhq/server`
and `ghcr.io/bigcapitalhq/webapp`) — confirm which are canonical.

## Architecture — this does NOT fit the one-Deployment pattern

Every tool in `larakube-shared` today is one Deployment behind Traefik. Bigcapital is
a **multi-container stack**:

| container | role | Commons candidate? |
|---|---|---|
| server (API) | app | — |
| webapp (React) | UI | — |
| nginx gateway | routes /api vs / | ⚠️ probably replaceable by Traefik path rules |
| **MySQL/MariaDB** | primary store | ✅ Commons-capable, but **disabled** on our cluster |
| **MongoDB** | secondary store | ❌ **`DatabaseDriver::MONGODB->isPlexReady()` is false** |
| Redis | queues/cache | ✅ Commons Valkey + allocated index |
| migration | one-shot on upgrade | → initContainer or Job |

Sources disagree on the exact set (one lists Gotenberg for PDF rendering and Envoy
instead of nginx). **Resolve against the real `docker-compose.yml` and `.env.example`
in the repo before designing anything** — this is the single biggest unknown.

### The MongoDB decision — settle it first

MongoDB is required and is **not a Commons backend**. Three options:

1. **Bundle MongoDB in the accounting namespace.** Fastest; adds a stateful workload
   with its own PVC and backup story that nothing else in the suite has.
2. **Wire MongoDB into Plex** (`isPlexReady()` → true, tenant provisioning, dump/
   restore, `commonsTenantSql` equivalent). Correct long-term, and a second tool
   would benefit — but it is its own project, not a sub-task of this one.
3. **Drop the tool** if MongoDB turns out to be optional in current versions.

Check (3) first — it may be vestigial. If not, (1) for now with (2) noted as debt.

MySQL is Commons-capable but **not enabled** on this cluster (Postgres + Redis +
SeaweedFS only). Enabling it means a second relational engine at ~300–500Mi, or
bundling MySQL too. Prefer enabling the Commons one: `plex:init` is additive and
`allocateDatabase(DatabaseDriver::MYSQL, …)` already works.

⚠️ The docs warn that **database env vars cannot be changed after first boot**
without deleting the volume. Our `allocateDatabase()` re-asserts passwords on re-run,
which is normally harmless and here would desync the app from its database. Pin the
credential on first init and never re-assert — the `SECRET_KEY` lesson from Teable.

## `mail:wire` — schema unknown, gate it

The docs say only *"change all mail variables"* and point at `.env.example` without
listing names. **Read the real variable names out of `.env.example` (or the running
image) before writing `smtpEnv()`.** Guessing them is how Chatwoot ended up with
three env vars the app never reads.

Two things already known to matter here:

- Stalwart's submission listener is **465, implicit TLS** — there is no 587. Whatever
  the TLS variable turns out to be, it must mean *implicit*, not STARTTLS. SendRec
  shipped `SMTP_TLS=implicit` when the accepted value was `tls`, silently fell back
  to STARTTLS, and deadlocked.
- Verify by observation after wiring, not by the command's success message.

## `sso:wire` — ForwardAuth, and say so

**No OIDC/SAML support is documented.** Assume none until proven otherwise, which
means the in-app login cannot be Zitadel.

That is fine and there is an established pattern: **gate it at Traefik with the
shared SSO proxy (ADR 0006)**, exactly as `record` (SendRec) does. `oidcEnv()` gets
the ForwardAuth-shaped entry — `redirect_path` is the *proxy's* callback on
`auth.<domain>`, the `vars` are unused, and nothing is set on the pod. Copy the
comment from `ClusterTool::RECORD` so nobody later "fixes" it to match Bigcapital.

Expect the same user experience as SendRec: Zitadel decides who may reach it,
Bigcapital still keeps its own accounts. **For an accounting system that separation
is a feature** — you want an explicit, auditable user list, not JIT provisioning.

Check whether Bigcapital has an admin API or a first-run admin, so `accounting:init`
can create the first account instead of shipping an install nobody can log into —
`record:init` shipped exactly that bug (`REGISTRATION_ENABLED=false`, zero users).

## Resource fit — the heaviest tool proposed so far

Node today: **7.75 GiB allocatable, 70% used, ~2.2 GiB free.**

Upstream says 512MB minimum / 1GB recommended, but that assumes MySQL, MongoDB and
Redis in the same box. Realistically, on top of the Commons:

- server + webapp + nginx: ~300–500Mi
- MongoDB (if bundled): ~200–400Mi
- MySQL (if the Commons enables it): ~300–500Mi

**~0.8–1.4 GiB**, i.e. most of the free headroom, and that is before the other three
active plans. Sequence deliberately:

1. `infisical-to-openbao.md` — frees ~700Mi
2. `commons-connection-pooling.md` — +30Mi, removes the 72/100 connection cliff
3. `matrix-voice-video-calls.md` — +300Mi
4. this — +0.8–1.4 GiB ← **does not fit without (1), and is tight even with it**

Also: it adds Commons connections at a time when Postgres is at 72/100 — though it
lands on MySQL, so it pressures a different engine. Confirm before assuming relief.

## Phases

1. **Resolve reality**: real `docker-compose.yml` + `.env.example`; is MongoDB
   required; canonical registry + newest tag; mail var names; any paid tier.
2. **Commons decision**: enable Commons MySQL vs bundle; MongoDB bundled vs wired.
3. `ClusterTool::ACCOUNTING` + `SharedClusterService::ACCOUNTING` — label,
   namespace, presence probe, `commonsDatabases()`, `commonsRedisKeys()`.
4. Manifests: server + webapp (+ gateway if Traefik can't replace it), migration as a
   Job/initContainer, PVCs for anything bundled.
5. `accounting:init` following `NotesInitCommand` — the reference shape for Commons
   credentials, bucket allocation and Redis index.
6. `smtpEnv()` from the verified names; wire; confirm by observing the app's own logs.
7. ForwardAuth gating via the existing `sso:wire` path.
8. `accounting:show` / `accounting:remove` from the abstract bases.

## Verification

- Manifest renders as valid multi-document YAML (test, as `sheets` now has).
- Pinned tags resolve via `check-images.php`.
- Re-run is idempotent and does **not** re-assert DB credentials.
- Mail: a real invoice email delivered through Stalwart, verified in the app's logs.
- **Backups.** This is a financial system — losing it is materially worse than losing
  a wiki. Confirm the MySQL tenant is covered by `plex` backup paths, and that
  anything bundled (MongoDB) has its own. Do not ship without this.
