# Plan: Error tracking (`errors:init`)

**Status:** ✅ BUILT — header was wrong. Verified 2026-08-08: `errors:init` and `errors:show` exist and `ClusterTool::ERRORS` is a case. Not deployed on `larakube-159.89.205.239` yet, which is a separate choice from being built.

## 1. Why GlitchTip, not Sentry

**GlitchTip** — MIT licensed (confirmed; "use it for anything, even sell it"),
and it's Sentry-**API**-compatible: it speaks the same DSN ingest protocol
Sentry's own SDKs use. That means Laravel's **official**
`sentry/sentry-laravel` package works against a self-hosted GlitchTip
completely unmodified — point the DSN at your own instance instead of
sentry.io. This is the genuine "MinIO for error tracking" case: an
independently-implemented, protocol-compatible OSS server, unlike the
AWS-Secrets-Manager gap covered in `password-secrets-managers.md` §2.

Upstream Sentry itself moved most of its code to the BSL (source-available,
not OSI-approved, restricts competing hosted offerings) — ruled out for a
product that resells hosting of it. GlitchTip is a pre-BSL-fork lineage kept
genuinely open, and is dramatically lighter to self-host (four components vs.
Sentry's much heavier Kafka/Clickhouse/Snuba stack).

## 2. Architecture — cluster stack

Extends `SharedClusterService` (`app/Enums/SharedClusterService.php`), same
shape as `GRAFANA`:

- `case ERRORS = 'errors'` — template `k8s.errors.shared`, `hostPrefix() =>
  'errors'`, `isLocalOnly() => false` (teams want this in production, same
  reasoning as Grafana), `presenceProbe()` on the GlitchTip web `Deployment`.
- Namespace: **`larakube-shared`**, alongside Prometheus/Loki/Grafana — unlike
  `password:init`/`secrets:init` (credential stores, isolated into their own
  namespaces for blast-radius reasons), GlitchTip is an observability tool,
  not a secret store. Co-locating it with the rest of the observability stack
  is the more natural fit. Flagging as a decision, not locked — reconsider if
  PII-in-stack-traces argues for isolation.
- Components (per GlitchTip's own self-hosting requirements): Postgres 14+,
  Redis/Valkey (optional as of GlitchTip 2026 — can run Postgres-backed
  cache/celery/sessions instead, trading RAM for throughput), a Django web
  service, and a Celery worker. A one-off migration Job runs before web/worker
  come up (same "wait for rollout" pattern `MonitorInitCommand` already uses
  for Prometheus/Loki/Grafana).
- Storage: dedicated, self-contained Postgres(+Redis) inside `larakube-shared`
  — same Plex-agnostic rule as monitoring and `secrets:init`
  (`password-secrets-managers.md` §4): `errors:init` must fully succeed with
  no Plex Commons on the cluster. For a genuinely minimal local-dev footprint,
  the Redis-less mode is worth defaulting to for `local` and opting into Redis
  for cloud envs — mirrors how monitoring is heavier by design on non-local.
- New command `App\Commands\Errors\ErrorsInitCommand`, signature mirrors
  `MonitorInitCommand`: `errors:init {environment?} {--context=} {--domain=}
  {--remove}`.
- New trait `InteractsWithErrors` mirroring `InteractsWithMonitoring` —
  namespace/kubectl helpers, admin-user bootstrap (GlitchTip's first-run
  creates a superuser; generate + store as an `errors-admin` Secret the same
  way Grafana's admin password is handled).
- Blade views under `resources/views/k8s/errors/`.

## 3. Per-project wiring — the actual Laravel integration

Unlike `secrets:init` (zero Laravel code — the Operator pattern hides
everything behind a plain k8s `Secret`), GlitchTip **does** need real
in-app wiring, because the SDK has to actually run inside the Laravel
process to capture exceptions:

1. **Provision a GlitchTip "project" per LaraKube project**, via GlitchTip's
   REST API (organizations/projects), to get that project's DSN —
   conceptually the same per-project provisioning step as `secrets:init`'s
   Machine Identity creation, just against a different API.
2. **Scaffold the app-side integration**, equivalent to running:
   - `composer require sentry/sentry-laravel`
   - `php artisan sentry:publish --dsn=<the provisioned DSN>` (writes
     `config/sentry.php`, sets `SENTRY_LARAVEL_DSN` in `.env`)
   - registering `Integration::handles($exceptions)` in `bootstrap/app.php`
3. **Store the DSN through the existing split-`.env` architecture** — the
   provisioned DSN is a per-project secret-ish value; it should ride the same
   ConfigMap/Secret mount as other service connection vars
   (`project_env_split_architecture`), not get hand-typed into a committed
   `.env`.

Because step 2 patches the Laravel app's own source (`composer.json`,
`bootstrap/app.php`, `config/sentry.php`) rather than just a cluster
manifest, this is a heavier, more invasive touch than any other `:init`
command shipped so far — closer to project **scaffolding** (`new`/`init`)
than to a pure cluster installer. Options, not yet decided:
   - `errors:init` gains a `{project}` mode that runs the composer/artisan
     steps against the current project directory (opt-in, explicit run, like
     `plex:join` — never silently patches source on a plain `up`).
   - Or: fold the SDK scaffold into `new`/`init` itself as an optional prompt
     ("wire up error tracking?"), and `errors:init` only ever does the
     cluster-side install + DSN provisioning, leaving the composer/bootstrap
     patch to project scaffolding.

Recommend the first option for consistency with how `secrets:init` is
expected to gain its own per-project step (`password-secrets-managers.md` §5)
— keep all three new commands' per-project wiring under the same command
family rather than splitting some into `new`/`init`.

## 4. Open questions

- Namespace choice (`larakube-shared` vs. its own `larakube-errors`) — see §2.
- Per-project wiring shape — see §3, mirrors the same undecided question on
  `secrets:init`.
- Redis-less mode: default off/on per environment — needs a real resource
  budget check once built, not just the vendor's stated minimums.
- `errors:show`/`about` output, mirroring `monitor:show` — surface the
  GlitchTip URL + admin credentials.

## 5. Overlap with `uptime:init` (Uptime Kuma) — resolved, not a conflict

GlitchTip ships its own uptime monitoring: HTTP checks (status code + response
time) and heartbeat/reverse-ping monitors for cron/background jobs. Checked
side-by-side against Uptime Kuma (`paas-core-expansion.md` §C):

| | GlitchTip uptime | Uptime Kuma |
| :--- | :--- | :--- |
| Check types | HTTP only | HTTP/TCP/DNS/ping/Docker/WebSocket/MySQL/Redis, 20+ |
| Heartbeat / dead-man's-switch | Yes | Yes ("push monitors") |
| Notifications | Email + webhook | 90+ native integrations |
| Public status page | **No** | **Yes** — the actual deliverable `uptime:init` was scoped for |

Conclusion: **no consolidation** — `uptime:init` keeps its reason to exist
(public status pages + much broader check-type/notification breadth).
But this **kills the previously-flagged "Healthchecks.io" candidate**
(`project_larakube_experiment_plans` memory) outright — GlitchTip's heartbeat
monitors already cover that exact cron/queue dead-man's-switch use case, and
GlitchTip is already being deployed anyway for `errors:init`; standing up a
third tool for already-covered ground isn't worth it.

Real synergy worth documenting for users: once `errors:init` is installed, a
team gets basic HTTP-uptime + cron-heartbeat alerting before `uptime:init`
even exists. `uptime:init`'s pitch to a team that already has GlitchTip is
specifically the status page and the deeper check-type coverage — not "who
pings the URL first."

## 6. Licensing

GlitchTip: MIT, no restrictions — confirmed via
[GlitchTip's LICENSE](https://github.com/app-sre/glitchtip/blob/main/LICENSE).
Safe to bundle and profit from with no obligations beyond the standard
license/copyright notice, same conclusion as the rest of
`password-secrets-managers.md` §6 licensing note.
