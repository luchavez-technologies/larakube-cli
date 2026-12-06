# Connection pooling for the Commons (PgBouncer + siblings)

**Status:** ⛔ NOT STARTED — confirmed 2026-08-08: no pgbouncer/pgpool reference anywhere in `app/` or `resources/`.

## Why — measured, not theoretical

On `larakube-159.89.205.239` today:

```
connections   72 / 100      ← 72% of max_connections
memory       587Mi / 1Gi    ← 57%
cpu           83m / 500m    ← 17%
```

```
windmill        21     zitadel     7
chat_matrix     10     stalwart    7
sign_documenso   9     vaultwarden 6
```

Every tool sizes its own pool with no awareness of the shared ceiling, so
**connection use grows linearly with tools installed**. `support:init`, `drive:init`
and the voice/video stack are all queued; at ~28 connections of headroom, the next
two or three tools exhaust it.

The failure mode is the bad one: when Postgres hits `max_connections`, **every
dependent tool fails at once** — mail, SSO, chat, sign, wiki — and new connections
are refused, so recovery needs a human. This is the single biggest availability risk
on the cluster today, and it is not visible in CPU or memory graphs.

Raising `max_connections` is not the fix: Postgres costs ~5–10MB per connection, so
200 connections is ~1GB more RAM against a 1Gi limit and ~2.2GiB of node headroom.
That buys a little time and makes the eventual failure worse.

## Where it belongs

The pooler is an **attribute of a database service, not a Commons service of its
own** — it is meaningless without its engine and must be enabled, scaled and removed
with it. So the spec grows a sub-key rather than a new top-level entry:

```json
"services": {
  "postgres": {
    "enabled": true, "image": "postgres:17.9", "port": 5432, "memory": "1Gi",
    "pooler": { "enabled": true, "mode": "transaction", "poolSize": 20, "maxClients": 400 }
  }
}
```

`enabledCommonsServices()` stays untouched. `plex:init` renders it in
`k8s.plex.commons` alongside the engine, and `plex:resources` gains the pool
knobs next to memory/storage.

### Routing: keep the Service name, move the workload

Tenants connect to `postgres.larakube-plex.svc.cluster.local:5432` — that string is
baked into ~20 tools, `getPublicEnvironmentVariables()`, and every
`allocateDatabase()` consumer. **Do not introduce a new hostname.**

Instead: point the existing `postgres` Service at the pooler pods, and give the real
engine a new internal name (`postgres-primary`). Every tenant keeps its connection
string and transparently starts being pooled; `commonsAdminClient()` and the
dump/restore paths target `postgres-primary` directly so admin work bypasses the
pool. This makes adoption a Commons-side change with **zero tool edits**.

## Enum shape — follow `exporterImage()`

`DatabaseDriver` already owns per-engine sidecar concerns (`exporterImage()`,
`exporterPort()`). A pooler is the same shape, so it belongs there and `plex:init`
stays a loop rather than a switch — the repo's "maximize the enums" rule:

```php
public function supportsPooling(): bool;
public function poolerImage(): ?string;       // pinned; check-images.php verifies
public function poolerPort(): int;            // the port the Service exposes
public function poolerPrimaryServiceName(): ?string;  // 'postgres-primary'
public function poolerConfigView(): ?string;  // blade for the engine's config file
```

Per engine:

| driver | pooler | notes |
|---|---|---|
| `POSTGRESQL` | **PgBouncer** | the reason this plan exists |
| `MYSQL` | **ProxySQL** | GPLv3. Heavier config than PgBouncer |
| `MARIADB` | **ProxySQL** | ⚠️ MaxScale is the obvious alternative but is **BSL** — do not reach for it without re-reading `oss-tools-licensing-audit.md` |
| `MONGODB` | **none** | drivers pool client-side; `max_connections` is not the same constraint. Return null and say why |
| `SQLITE` | **none** | a local file |

Only Postgres is wired in phase 1. The others get the methods returning null so the
shape exists and the next engine is an enum case, not a redesign.

## PgBouncer specifics that will bite

**1. Transaction mode breaks session state.** It is what collapses 72 client
connections into ~10 server ones, but in transaction mode a client does not keep a
server connection between statements, so these stop working: `SET`, advisory locks,
`LISTEN/NOTIFY`, temp tables, and session-level prepared statements.

- PgBouncer ≥1.21 supports protocol-level prepared statements in transaction mode via
  `max_prepared_statements` — set it, do not leave it at 0.
- **Audit `LISTEN/NOTIFY` first.** Windmill (21 connections, the largest consumer)
  is the most likely user. If a tool needs session semantics, it must keep a direct
  `postgres-primary` route rather than being forced through the pool. Establish that
  before cutover, not after.

**2. Auth must be `auth_query`, not `userlist.txt`.** Tenants are created
*dynamically* by `allocateDatabase()` — a static user list would mean regenerating
PgBouncer config and restarting it on every `plex:join` and every `{tool}:init`.
`auth_query` against the engine makes new tenants work with no pooler change. This is
non-negotiable given how tenants are provisioned here.

**3. Sizing.** PgBouncer itself is ~20–30Mi — trivial against the ~2.2GiB free.
Start `default_pool_size=20`, `max_client_conn=400`. Then `max_connections` on the
engine can come *down*, freeing Postgres RAM rather than consuming more.

## Phases

1. **Enum + spec shape.** Methods on `DatabaseDriver` (Postgres real, others null),
   `pooler` sub-key in the spec, normalizer defaults. No deploy yet. Unit-testable.
2. **Render + deploy.** PgBouncer Deployment + config Secret in `k8s.plex.commons`,
   gated on `pooler.enabled`, default **off**. Rename engine Service to
   `postgres-primary`, point `postgres` at the pooler. `plex:resources` gains the knobs.
3. **Admin paths bypass the pool.** `commonsAdminClient()`, `commonsBackupCommand()`,
   `commonsRestoreCommand()`, `selfHosted*` → `postgres-primary`. Dumps and DDL
   through a transaction pooler are a bad idea.
4. **Enable on the live Commons, measure.** The number to beat is 72.
5. **Lower engine `max_connections`** once server-side use is provably low, returning
   the RAM.
6. Siblings (ProxySQL) only if a MySQL/MariaDB Commons actually appears.

## Verification

- `select count(*) from pg_stat_activity` before/after — expect client count steady,
  server connections collapsed.
- Per-tool smoke after cutover: `mail:check`, a Zitadel login, a Windmill flow run, a
  Documenso signature — i.e. the four biggest connection holders.
- `scripts/check-images.php` covers the new pinned image automatically.
- Test that every `DatabaseDriver` case answers the pooler methods, so a new engine
  can't silently skip them.

## Open questions

- Does anything rely on `LISTEN/NOTIFY`? Gates whether transaction mode is safe
  cluster-wide or needs per-tool exemptions. **Answer this first.**
- Session mode is safer but pools far less — worth it as a conservative default?
- Should the pooler default to on for new Commons installs once proven, or stay
  opt-in? (Defaulting on is the whole value; defaulting off means nobody gets it.)
- Related: `infisical-to-openbao.md` frees ~700Mi and this needs ~30Mi. Both compete
  for the same node headroom as the voice/video stack — sequence deliberately.
