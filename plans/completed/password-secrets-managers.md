# Plan: Team password manager (`password:init`) + Laravel secrets rotation (`secrets:init`)

**Status:** ✅ BUILT — header said "proposed, not yet built". Verified 2026-08-08: both commands exist (`passwords:init`/`passwords:show`, `secrets:init` plus 12 more `secrets:*`), `ClusterTool::PASSWORDS` and `SECRETS` are cases, and `larakube-vault/vaultwarden` is Running on `larakube-159.89.205.239` at `vault.luchtech.dev`.

## 1. Two distinct needs — do not conflate

- **`password:init`** — a self-hosted team password manager for LaraKube's
  *human* users (project teams sharing logins, API dashboard credentials,
  service passwords). Browser extension, autofill, org vaults.
- **`secrets:init`** — a self-hosted secrets store for *Laravel apps* running
  in the cluster (third-party API keys, rotated credentials). No human vault
  UX; the audience is a running pod reading env vars.

Infisical was investigated as a single tool for both and rejected for the
human-vault half — it has no browser-extension/autofill product, it's
developer/machine-secrets only. So this is two stacks, two commands, mirroring
the "two commands" decision already made over `monitor:init`'s single-purpose
precedent.

## 2. Backend decisions

### `password:init` → Vaultwarden

Rejected **Passbolt** despite prior team experience with it: Passbolt's
browser extension is mandatory (it holds the user's OpenPGP private key and
does the crypto), which is meaningfully more onboarding friction than
Vaultwarden's official Bitwarden clients (mainstream autofill, mobile w/
biometrics, ~5 min onboarding) for non-security-focused Laravel dev teams.
Passbolt also needs PHP+MariaDB+**mandatory SMTP**; Vaultwarden is a single
Rust binary, SQLite by default, <256MB RAM for a 50-person team — much closer
to the "self-contained like Grafana" bar. Both are free/AGPL-3.0/unlimited
users self-hosted; Passbolt's edge is being an official vendor product
(accountability) vs. Vaultwarden being an unofficial (but 27k★, years-proven,
no legal action from Bitwarden Inc.) reimplementation. Revisit Passbolt only if
a customer specifically needs LDAP/SSO/audit (Passbolt Pro) that Vaultwarden's
free tier can't match.

### `secrets:init` → Infisical + Kubernetes Operator

Rejected OpenBao/Vault: more powerful (dynamic secrets, PKI, transit) but
heavier to operate (unseal/HA) and no polished official k8s-secret-sync
operator. Infisical's core (incl. the Kubernetes Operator) is MIT-licensed,
free in the self-hosted Community Edition — confirmed, not gated to paid
tiers.

**On "why not just AWS-SDK-compatible like MinIO/S3":** confirmed via
research — no OSS secrets manager (Infisical, Vault, OpenBao) implements an
AWS Secrets Manager/SSM-compatible API. This isn't an Infisical gap; S3
became a de facto standard many storage vendors chose to clone, AWS's
secrets-manager control-plane API never did. The actual integration ends up
requiring **less** app-side work than the MinIO/SDK pattern anyway — see §4.

## 3. Architecture — `password:init` (Vaultwarden)

Extend `SharedClusterService` (`app/Enums/SharedClusterService.php`) with a
new case, following `GRAFANA`'s shape exactly (cloud-eligible, install-gated,
own ingress host):

- `case VAULT = 'vault'` — template `k8s.vault.shared`, `isLocalOnly() =>
  false` (available on every env, like Grafana — teams want this in
  production too), `presenceProbe()` on the Vaultwarden `Deployment`.
- Dedicated namespace `larakube-vault` (not `larakube-shared`) — separate
  blast radius/RBAC from the (lower-sensitivity) monitoring stack, since this
  namespace holds live credential material.
- Storage: single PVC-backed SQLite file, no external DB — no Postgres/Redis
  dependency, stays as self-contained as Mailpit.
- Admin bootstrap: Vaultwarden's `ADMIN_TOKEN` — generate + store as a
  `vault-admin` Secret the same way `MonitorInitCommand::resolveGrafanaPassword()`
  does for the Grafana admin password (`app/Commands/Monitor/MonitorInitCommand.php:250`).
- New command `App\Commands\Password\PasswordInitCommand`, signature mirrors
  `MonitorInitCommand` 1:1: `password:init {environment?} {--context=}
  {--domain=} {--remove}`.
- New trait `InteractsWithVault` mirroring `InteractsWithMonitoring`
  (`app/Traits/InteractsWithMonitoring.php`) — `vaultNamespace()`,
  `vaultKubectl()`, `isVaultInstalled()`, `readVaultAdminToken()`,
  `resolveVaultHostReadOnly()`, `vaultAccess()` for `password:show`/`about`.
- Blade views under `resources/views/k8s/vault/` (`shared.blade.php`,
  `vault-ingress.blade.php`), same split as `resources/views/k8s/monitoring/`.

No per-project wiring needed — Vaultwarden is a standalone human-facing app;
teams just log in and organize their own vaults/collections.

## 4. Architecture — `secrets:init` (Infisical)

Same `SharedClusterService` extension pattern:

- `case SECRETS = 'secrets'` — template `k8s.secrets.shared`,
  `isLocalOnly() => false`, own namespace `larakube-secrets`.
- Storage: Infisical requires Postgres + Redis. Mirror the monitoring-stack
  precedent (`plans/active/monitoring-plex-storage.md` §3, the tier-coupling
  constraint) — bundle a **dedicated, self-contained** Postgres+Redis inside
  `larakube-secrets` (own PVCs), do **not** wire this through the project-level
  `DatabaseDriver`/Plex Commons machinery. `secrets:init` must fully succeed
  with no Plex Commons on the cluster, exactly like `monitor:init` does.
- Also deploy the **Infisical Kubernetes Operator** (cluster-scoped, watches
  `InfisicalSecret` CRDs) as part of `secrets:init` — this is the piece that
  makes the Laravel-integration story work with zero app code.
- New command `App\Commands\Secrets\SecretsInitCommand`, same signature
  shape as `MonitorInitCommand`.
- New trait `InteractsWithSecrets` mirroring `InteractsWithMonitoring`.

### Per-project wiring — the actual "Laravel integration"

This is the piece that answers the original MinIO-envy question. No SDK, no
PHP code:

1. Per project, `secrets:init` (or `larakube up`, mirroring how
   monitoring **exporters** get wired per-service through `up` rather than
   through `monitor:init` itself — see `InteractsWithMonitoring`) creates:
   - A Machine Identity in Infisical (client ID/secret) scoped to that
     project's Infisical project/environment.
   - An `InfisicalSecret` CRD in the project's own namespace, pointing at
     that machine identity and naming a target `Secret` — reusing the same
     Secret name the project's Deployment already consumes via `envFrom`
     under the existing split-`.env` architecture
     (`project_env_split_architecture` — service vars via ConfigMap/Secret,
     app config via mounted `.env`).
   - The Deployment gets annotated `secrets.infisical.com/auto-reload:
     "true"`.
2. Flow after that: someone rotates a key in the Infisical UI/API → operator
   polls (~1 min) → target `Secret` updates → auto-reload annotation triggers
   a rolling restart → new pods pick up the new value via plain `env()` calls.
   **The Laravel app never talks to Infisical.** This is less app-side
   integration than the MinIO/S3-SDK pattern, not more.
3. Optional escape hatch for secrets needed *live*, without a restart (e.g.
   fetched per-request): a thin `InfisicalClient` Guzzle/`Http`-facade wrapper
   using Universal Auth (client ID/secret → short-lived access token) against
   Infisical's REST API — sketched in this conversation, keep as a documented
   pattern in `docs/`, not a bundled package, since most secrets won't need it.

## 5. Open questions

- Does per-project wiring belong inside `secrets:init {project?}` as a second
  mode, or does it ride along on `larakube up` like exporters do? Leaning
  `up`, to mirror the existing monitoring precedent, but worth deciding before
  implementation.
- Namespace names (`larakube-vault`, `larakube-secrets`) are proposed, not
  final — confirm before generating manifests referencing them elsewhere.
- Vaultwarden `password:show`/`about` output should probably surface the admin
  panel URL + token the same way `monitor:show` surfaces Grafana creds — needs
  its own `PasswordShowCommand` mirroring `MonitorShowCommand`.

## 6. Related, deferred

- `errors:init` (GlitchTip) — Sentry DSN-protocol-compatible, so
  `sentry/sentry-laravel` works unmodified. Flagged in conversation as the
  next highest-value `:init` after these two; not scoped here.
