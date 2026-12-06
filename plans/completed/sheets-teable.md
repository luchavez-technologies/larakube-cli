# Replace Baserow + NocoDB with Teable

**Status:** ✅ shipped and live. Verified 2026-08-08 on `larakube-159.89.205.239`:
`sheet-teable` 1/1 Running (deployment 11d old), `sheet.luchtech.dev` serving on 80/443.
Move to `plans/completed/` once the leftovers below are closed.
**Created:** 2026-07-26
**Supersedes:** `plans/backlog/n8n-nocodb-baserow-integration.md` (Baserow/NocoDB parts)

## Summary

`sheets:init` currently offers `baserow` (default) and `nocodb`. Both go away.
**Teable becomes the sole engine** — `sheets` stops being an engine-switchable tool
entirely.

Grist was evaluated and rejected: self-hosted Grist's email notifications are an
Enterprise feature, so `grist-core` (Apache) can never support `mail:wire`. A
permanent capability hole in a suite where every other tool wires to Stalwart was
not worth the second engine's maintenance surface. It can be added later if a
real need appears — `engines()` machinery stays in the enum for other tools.

| | Teable |
|---|---|
| Licence | AGPL-3.0 (core), but the shipped image is an EE build |
| Image | `teableio/teable` (Docker Hub) |
| SSO / OIDC | ❌ **self-hosted Business only** — see below |
| Admin panel (Users/Spaces) | ❌ **self-hosted Business only** |
| Outbound SMTP | ✅ free, env-configurable, verified working |
| Postgres | required (Commons tenant `teable`) |
| Redis | required (shared Commons Valkey, allocated logical DB index) |
| S3 | optional (Commons SeaweedFS) |

## Licence tiers — what is and is not paywalled

Two different things are both called "SSO", and confusing them cost a morning on
2026-07-27. Do not repeat it:

- **Instance-level OIDC** — `SOCIAL_AUTH_PROVIDERS=oidc` + `BACKEND_OIDC_*`. This is
  what `sso:wire` targets. `OIDCStrategy` lives in the **AGPL open-source tree** at
  `apps/nestjs-backend/src/features/auth/strategies/oidc.strategy.ts`, and Teable's
  OIDC deploy doc states no licence requirement. **Free.**
- **Per-space / per-organization auth providers** —
  `AuthenticationController {/api/space/:spaceId/authentication}` and
  `{/api/enterprise/:organizationId/authentication}`, administered through the admin
  panel. This is the "SSO" bullet on the Business licence card. **Paid.**

**Confirmed paid: the Admin panel.** Teable's pricing page: "Admin panel: Available
in self-hosted Business for managing users, spaces, templates, instance settings,
and AI settings." The Users screen therefore will not open on an unlicensed install.
LaraKube CLI never wired to it — user management belongs to Zitadel — so this costs
nothing, but expect the locked menu and the "Pending configuration" nag.

**Confirmed free and verified working: outbound SMTP.** See the mail gate below.

### Image choice: the full image, used as if it were community

**Decision: stay on `teableio/teable`, pinned, and never rely on a paid feature.**
Everything LaraKube CLI wires — instance-level OIDC (AGPL, verified) and SMTP — is
in the open-source set, so the paid half stays inert.

The cost is real and should not be talked away: the full image advertises what you
are not licensed for. A "Self-hosted license" page, Business upgrade cards, and
permanent "Pending configuration" entries for LLM API and App Builder that a
self-hoster can never satisfy. Users/Spaces appear in the admin sidebar but do not
open.

`ghcr.io/teableio/teable-community` removes all of that and was trialled on
2026-07-27. It was rejected on maturity, not principle:

- it trails the full image by a week or more (build numbers are far behind);
- its release tags have roughly 1% of the downloads — a much less-travelled path;
- consequently it pulls cold and slow (minutes on a single VPS, nothing cached).

**If the nagging ever outweighs that, it is a one-line swap** — but pin a `release.*`
tag, *never* `:latest`. Contrary to the docs, GHCR does publish date-based community
tags weekly, while community's `:latest` is *months* stale, so `:latest` is the OLD
build there — the opposite of the usual assumption. The newest release tag often
also carries `beta`; prefer the newest without it.

Switching variants is effectively a **version downgrade** (community build numbers
trail), so do it on a clean database rather than migrating an EE-migrated schema
backwards. Teable documents no downgrade path.

### If OIDC ever does turn out to be gated

Then the choice is a genuine trade, not an upgrade — every comparable tool paywalls
something, and the mirror image is Grist: **Grist Community includes SSO but puts
email notifications in Enterprise** (`GRIST_NODEMAILER_*` is Enterprise-only; there
is no equivalent in grist-core). So Grist buys `sso:wire` at the cost of
`mail:wire`. Pick which hole hurts less rather than assuming a switch is a win.

## Dropping the engine axis

Because there is only one engine, remove rather than re-point:

- `sheets:init --engine=` — **delete the flag** and `resolveEngine()`.
- `ClusterTool::SHEETS` entry in `engines()` — delete. `defaultEngine()` follows.
- `smtpEnv()` / `oidcEnv()` for SHEETS stay plain arrays; **no `match($engine)`
  wrapper**. (`resolveToolEngine()` in the wire commands only ever special-cased
  CHAT, so SHEETS never had engine-aware wiring to begin with.)
- `commonsDatabases(SHEETS)` → `['teable']`.
- `commonsRedisKeys(SHEETS)` → `['teable']`.
- `supportsNoPlex()` — SHEETS currently returns true. Teable **requires** Postgres
  and Redis, so either drop SHEETS from that list or make `--no-plex` bundle both.
  Dropping it is honest and cheaper; decide explicitly rather than leaving a flag
  that half-works.

## Removal scope

Files referencing the outgoing engines:

```
app/Commands/Sheet/SheetsInitCommand.php
app/Commands/Sheet/SheetsRemoveCommand.php
app/Commands/Sheet/SheetsShowCommand.php
app/Traits/InteractsWithSheet.php
app/Enums/ClusterTool.php            (getLabel, productName, commonsRedisKeys,
                                      engines, supportsNoPlex, smtpEnv, oidcEnv,
                                      commonsDatabases)
app/Enums/SharedClusterService.php   (SHEET label / template / probe)
app/Commands/Plex/PlexShowCommand.php    ($knownTools list)
app/Traits/DeploysClusterTool.php
app/Traits/InteractsWithPlex.php
tests/Unit/ClusterToolLifecycleTest.php
resources/views/k8s/sheet/baserow.blade.php   → delete
resources/views/k8s/sheet/shared.blade.php    → NocoDB, replace with teable.blade.php
```

Also user-visible and currently wrong:

- `ClusterTool::SHEETS->getLabel()` = `'Spreadsheet Database (Baserow or NocoDB)'`
- `productName()` = `'Baserow'`
- `MailWireCommand::$description` = *"Point a tool (n8n, NocoDB, …) at the Stalwart
  mail server"* — names a tool that will no longer exist.

Per the project's no-migration-code rule (pre-release, one cluster): **delete
outright, no compatibility shims.** The live cluster is cleaned by hand first.

## Deployment shape

**Teable listens on port 3000 and its health endpoint is `/health`.** Not 80, and not
`/api/health` — both were wrong in the first cut and the combination is nearly
undiagnosable from the app side: the container logs a completely clean startup
(`Nest application successfully started`, `Ready on http://localhost:3000`) while
Kubernetes probes port 80, gets connection-refused, and restart-loops it. The only
signal is `0/1 Running` plus a `Startup probe failed` event. Keep the Service on port
80 so the ingress is unaffected; only `targetPort` follows the app.


- Image: pin a Docker Hub tag. Teable uses timestamped releases, not semver —
  e.g. `teableio/teable:release.2026-07-26T01-04-56Z.2377`. Ugly but pinnable, and
  `scripts/check-images.php` will verify it in CI.
  (`ghcr.io/teableio/teable` publishes only `latest`/`develop`/sha tags — use
  Docker Hub.)
- Commons Postgres tenant `teable`.
- Commons Valkey via `allocateCommonsRedisIndex('teable')` — reuse the shared
  instance exactly as Baserow did. Do not deploy a second Redis.
- S3 against Commons SeaweedFS via `BACKEND_STORAGE_PROVIDER=s3`.

### Required env

```
PUBLIC_ORIGIN            https://sheet.<domain>
SECRET_KEY               read-or-generate from the tool Secret
PRISMA_DATABASE_URL      postgresql://teable:<pw>@postgres.<plex>.svc…/teable
BACKEND_CACHE_PROVIDER   redis          ← NOT optional; default is sqlite
BACKEND_CACHE_REDIS_URI  redis://redis.<plex>.svc…:6379/<index>
BACKEND_STORAGE_PROVIDER s3
BACKEND_STORAGE_S3_ACCESS_KEY / _SECRET_KEY   ← the COMMONS creds, not fresh ones
BACKEND_STORAGE_S3_ENDPOINT           https://<commons s3 public host>
BACKEND_STORAGE_S3_INTERNAL_ENDPOINT  http://seaweedfs.<plex>.svc…:8333
BACKEND_STORAGE_S3_FORCE_PATH_STYLE           true
BACKEND_STORAGE_S3_INTERNAL_FORCE_PATH_STYLE  true
BACKEND_STORAGE_PUBLIC_BUCKET   sheet-public
BACKEND_STORAGE_PRIVATE_BUCKET  sheet-private
```

Four of these were missing from the first draft of this plan and cost a debugging
session on 2026-07-27. Each fails in a way that does not look like a missing
variable:

- **`BACKEND_CACHE_PROVIDER` defaults to `sqlite`.** Setting `BACKEND_CACHE_REDIS_URI`
  alone does nothing — the allocated Valkey index goes unused and the log fills with
  `"Redis is not available (cache provider is not redis)"`.
- **There is no `BACKEND_STORAGE_S3_BUCKET`.** Teable takes two buckets, public and
  private. Setting the singular name is a silent no-op that leaves both on their
  `public`/`private` defaults — which is where the
  `ENOTFOUND public.seaweedfs.<plex>.svc.cluster.local` came from.
- **Path style is two knobs.** `_FORCE_PATH_STYLE` covers browser-facing URLs only;
  server-side calls need `_INTERNAL_FORCE_PATH_STYLE`. SeaweedFS serves neither
  bucket as a subdomain, so both must be `true`.
- **The endpoints are a pair, and the obvious one is the browser-facing one.** Teable
  presigns with `BACKEND_STORAGE_S3_ENDPOINT` and uploads over
  `_INTERNAL_ENDPOINT`. Setting only the former to cluster DNS uploads perfectly and
  hands the browser links to `*.svc.cluster.local`.

### S3 credentials and buckets come from the Commons

Do **not** generate S3 keys in `sheets:init`. The Commons SeaweedFS has exactly one
S3 identity (`larakube`, from the `plex-admin` Secret); freshly-minted keys are
simply unknown to it and every request 403s. Follow `NotesInitCommand` /
`GitInitCommand`: `readCommonsS3Credentials()`, `ensureCommons([$s3Service])`, then
`allocateStorageBucket()` per bucket.

Teable presigns every URL, the public bucket included, so the Commons does **not**
need an anonymous identity — and must not be given one, since SeaweedFS grants
actions cluster-wide rather than per-bucket, so one anonymous `Read` would expose
every other tenant's bucket.

`SECRET_KEY` signs JWTs, sessions and shares. It is long-lived: **read-or-generate
from the Secret**, or every `sheets:init` re-run logs all users out. This is the
Forgejo `secret-key` lesson — do not regenerate unconditionally.

## `mail:wire`

```php
self::SHEETS => [
    'deployment' => 'sheet-teable',
    'namespace'  => 'larakube-shared',
    'secret'     => 'sheet-teable-smtp',
    'static'     => ['BACKEND_MAIL_SECURE' => 'true'],
    'vars' => [
        'host'     => 'BACKEND_MAIL_HOST',
        'port'     => 'BACKEND_MAIL_PORT',
        'user'     => 'BACKEND_MAIL_AUTH_USER',
        'password' => 'BACKEND_MAIL_AUTH_PASS',
        'from'     => 'BACKEND_MAIL_SENDER',
    ],
],
```

`BACKEND_MAIL_SECURE=true` because Stalwart's submission listener is 465 with
implicit TLS — there is no 587 listener (established and re-confirmed earlier).

### ✅ Verification gate — cleared 2026-07-27

`BACKEND_MAIL_*` still takes effect at the pinned tag. The running container builds
an SMTP transporter from env at boot and verifies it, logging the failure when
unset:

```
MailerService      Error occurred while verifying the transporter}: connect ECONNREFUSED 127.0.0.1:587
MailSenderModule   [MailSenderModule] Mail is not configured. Emails will be logged instead of sent.
```

The Admin Panel path exists alongside it (`PUT /api/admin/setting/set-mail-transport-config`),
so the deprecation is "prefer the panel", not "env is ignored".

**This gives `mail:wire` a free verification signal no other tool has:** the
transporter is verified at startup, so after wiring, that `ECONNREFUSED` line is
either gone or replaced by a real Stalwart error. Check for it rather than trusting
the command's own success message — that check is precisely what SendRec, Synapse
and the Forgejo runner labels lacked.

Note the default is port 587; Stalwart's submission listener is 465 with implicit
TLS, which is why `smtpEnv()` sets `BACKEND_MAIL_SECURE=true`.

## `sso:wire`

```
BACKEND_OIDC_CLIENT_ID
BACKEND_OIDC_CLIENT_SECRET
BACKEND_OIDC_ISSUER
BACKEND_OIDC_AUTHORIZATION_URL
BACKEND_OIDC_TOKEN_URL
BACKEND_OIDC_USER_INFO_URL
BACKEND_OIDC_CALLBACK_URL
BACKEND_OIDC_OTHER        JSON, e.g. scopes — optional
SOCIAL_AUTH_PROVIDERS     must include `oidc` to enable it
```

**Nearly all of this already fits.** `SsoWireCommand::wire()` builds a `$logical`
map that already carries what the endpoint variables need:

```php
'auth_url'     => "https://{$ssoHost}/oauth/v2/authorize",
'token_url'    => "https://{$ssoHost}/oauth/v2/token",
'userinfo_url' => "https://{$ssoHost}/oidc/v1/userinfo",
'issuer'       => "https://{$ssoHost}",
```

So the schema is:

```php
'vars' => [
    'client_id'     => 'BACKEND_OIDC_CLIENT_ID',
    'client_secret' => 'BACKEND_OIDC_CLIENT_SECRET',
    'issuer'        => 'BACKEND_OIDC_ISSUER',
    'auth_url'      => 'BACKEND_OIDC_AUTHORIZATION_URL',
    'token_url'     => 'BACKEND_OIDC_TOKEN_URL',
    'userinfo_url'  => 'BACKEND_OIDC_USER_INFO_URL',
    'callback_url'  => 'BACKEND_OIDC_CALLBACK_URL',
],
'static' => [
    'SOCIAL_AUTH_PROVIDERS' => 'oidc',
    // REQUIRED. Teable keys accounts on the email claim; without this scope the
    // entire flow succeeds up to the callback and then 401s with
    // "No email provided from OIDC" — reads like a Zitadel fault, is not.
    'BACKEND_OIDC_OTHER' => '{"scope":["email","profile"]}',
],
'redirect_path' => '<verify — see below>',
```

**One new logical key: `callback_url`** — the full absolute redirect URL. Every
existing tool declares `redirect_path` and lets `sso:wire` compose the URL for
Zitadel registration; Teable additionally wants that composed URL back as an env
var. Add it to `$logical` alongside the others rather than special-casing Teable:

```php
'callback_url' => "https://{$toolHost}{$schema['redirect_path']}",
```

### ✅ Verification gate — cleared 2026-07-27

`redirect_path` is **`/api/auth/oidc/callback`**. The code shipped with
`/api/v1/auth/oidc/callback`, which is wrong: Teable mounts auth at `/api/auth`
(`AuthController {/api/auth}`) and has **zero** routes under `/api/v1` — 0 hits
across all 141 controllers in the running container's route map. Teable's OIDC doc
states the same path verbatim.

Still to confirm at wire time: the literal route only appears in the map once
`SOCIAL_AUTH_PROVIDERS=oidc` is set, which is what `sso:wire` does. After wiring,
re-grep the route map for `/api/auth/oidc/callback` before debugging Zitadel —
that distinguishes a bad path here from a genuine IdP problem.

The `callback_url` logical key the plan called for is already present in
`SsoWireCommand` (`app/Commands/Sso/SsoWireCommand.php:189`), so no further work
is needed there.

## Implementation order

1. **`sheets:remove` on the live cluster first, using the current build**, while the
   code still knows about `baserow`/`nocodb`. Otherwise those Commons tenants,
   Redis indices and buckets are orphaned with nothing left to release them.
2. Delete Baserow/NocoDB templates and the engine axis; land Teable deploying
   cleanly (no wiring yet). Verify a re-run is idempotent and `SECRET_KEY` holds.
3. `mail:wire` — clear the deprecated-env gate first.
4. `sso:wire` — this is where `callback_url` lands in `$logical`.

**Coordinate with the Matrix work.** `plans/active/matrix-configmap-wiring.md` is
being implemented in the same files (`SsoWireCommand`, `MailWireCommand`,
`ClusterTool`); `sso:wire` has already grown a `wireSynapseOidc()` branch. Land one
before starting the other, or step 4's `$logical` extension will collide.

## Verification

- Rendered manifest parses as YAML; no `envFrom` against an `*-infisical` Secret
  (the existing guard test covers this automatically).
- `tests/Unit/SheetTeableManifestTest.php` pins the env-var names above — it asserts
  the endpoint pair, both path-style knobs, and the absence of
  `BACKEND_STORAGE_S3_BUCKET`.
- The Commons S3 host must have a real certificate. `plex:init` on a cloud cluster
  now stamps `certresolver: letsencrypt` on the `seaweedfs-s3` ingress; before that
  fix Traefik served its fallback self-signed cert and browsers rejected every
  presigned link. Guarded by `PlexCommonsSpecTest`.
- Pinned image resolves — `php scripts/check-images.php`.
- Render twice with the Secret present and assert `SECRET_KEY` is stable.
- Live: sign in to Teable through Zitadel; send a real invite and confirm delivery
  through Stalwart.

## Open questions

- Do `BACKEND_MAIL_*` still function at the pinned tag, or is the Admin Panel now
  the only path? Gates step 3 entirely.
- Teable's exact OIDC callback path.
- Keep `supportsNoPlex()` for SHEETS, or drop it? Teable needs Postgres + Redis.
- Teable is AGPL-3.0. LaraKube CLI deploys the stock image unmodified and does not
  link to it, so this is distribution-neutral — but add a line to
  `plans/active/oss-tools-licensing-audit.md` alongside the MinIO entry. AGPL §13
  only bites a user who modifies Teable and serves it over a network.
- Single-vendor exposure is now unhedged. The mitigation is not a second engine
  nobody finishes — it is that `sheets:init` is one command to re-point if Teable's
  licensing ever moves. Re-read the Community-Edition SSO commitment if the project
  changes ownership.

Sources: [Teable Docker deploy](https://help.teable.ai/en/deploy/docker) ·
[Teable OIDC](https://help.teable.ai/en/deploy/oidc) ·
[Teable env reference](https://help.teable.ai/en/deploy/env) ·
[SSO free in Community Edition](https://community.teable.ai/t/can-i-use-sso-authentication-with-teable-self-hosting-edition/34)
