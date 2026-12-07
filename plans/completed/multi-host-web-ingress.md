# Plan: Multiple Web Hostnames per Environment

**Status:** ✅ BUILT — verified 2026-08-08: `EnvironmentData` carries the extra-hostnames field described here ("Extra hostnames that route to the SAME web pod as `hosts['web']`"), with `hosts['web']` kept as the one canonical host exactly as this plan proposed.

## Objective

Today `EnvironmentData.hosts['web']` is a single string, driving exactly one
`rules[].host` + one `tls.hosts[]` entry in the web Ingress. A Laravel app
using [subdomain route groups](https://laravel.com/docs/13.x/routing#route-group-subdomain-routing)
(`admin.example.com`, `api.example.com`, or even an unrelated second domain,
all served by the same web pod) needs Traefik to know about every one of
those hostnames, not just the primary. This plan adds a list of **fixed
additional web hostnames** per environment — not wildcard/dynamic tenant
subdomains, which are a separate, bigger feature (needs DNS-01 ACME) and are
explicitly out of scope here.

## Schema

- `EnvironmentData`: new field `public array $additionalWebHosts = []`.
- `ConfigData::getWebHosts(string $environment): array` — `[primary, ...additionalWebHosts]`,
  deduped, primary first. `getWebHost()` is **unchanged** — still singular,
  still feeds `APP_URL`/`ASSET_URL` (Laravel needs one canonical URL
  regardless of how many domains route to the pod).
- `ConfigData::addAdditionalWebHost($env, $host)` / `removeAdditionalWebHost($env, $host)` —
  same idempotent-append/remove shape as existing list mutators.

## Ingress templates — 3 files, all must loop identically

- `resources/views/k8s/base/ingress.blade.php` (local base)
- `resources/views/k8s/overlays/local/ingress-patch.blade.php`
- `resources/views/k8s/overlays/production/ingress-patch.blade.php` (shared by every cloud env/strategy/controller)

Each `rules:` becomes `@foreach($config->getWebHosts($environment) as $host)`
emitting one rule per host (same backend Service), and `tls[0].hosts` lists
all of them.

**Confirmed gotcha:** kustomize's strategic-merge `patches:` replaces list
fields wholesale (no merge key defined for `IngressTLS` in the K8s API
schema) — so the **local overlay patch must loop the same way as the base**,
or a multi-host local env gets its `tls.hosts` silently truncated back to
one by the patch. Both must be updated together and tested together.

## Local HTTPS — `ManagesLocalCa`

- `generateAppCert(string $appName, ?string $tld, array $additionalHosts = [])` —
  append `DNS:{$host}` for each additional host to the existing SAN line
  (`DNS:{appName}.{tld},DNS:*.{appName}.{tld}`), same technique
  `generateSystemCert()` already uses for its multi-host companion list.
- `ensureAppCertExists()`'s regeneration check must confirm **every**
  additional host is covered (`certCoversHost()` per host), not just the
  primary, so adding a new host later triggers a cert refresh.
- Caller passes `$config->additionalWebHosts` for the `local` environment.
  Subdomains of the project's own TLD are already covered by the existing
  wildcard SAN (redundant-but-harmless explicit entry); genuinely different
  local names are not, and this is what actually fixes them.
- Local TLS SNI resolution goes through Traefik's **static** `tls.certificates`
  list (matched against the cert's own SAN), not the per-Ingress `tls.hosts`
  field — so this cert change is what actually matters locally; the ingress
  template loop mainly matters for routing (`rules[].host` matching), not
  cert selection.

## Cloud TLS — verify, don't defensively rewrite

Traefik's ACME storage is file-based (`/acme/acme.json`, confirmed in
`traefik-cloud.blade.php`), not tied to the Ingress's `tls[].secretName` —
certs are obtained/renewed **per host independently**. A new host whose DNS
isn't pointed at the cluster yet should not be able to affect the primary
host's already-working cert. This is inferred from the architecture, not
tested against a live cluster — flag as the one item to confirm on a real
DOKS/VPS deploy before calling this done end-to-end.

## Managed-cluster controllers (ALB / NGINX / cert-manager)

- **cert-manager** (`certManagerIssuer` field): natively supports multi-SAN
  `Certificate` resources generated from `tls[].hosts[]` — no gotcha,
  arguably the most robust path.
- **AWS ALB**: cert association (ACM ARN) is **already manual** today, even
  for one host — no auto-discovery annotation exists (confirmed:
  `ingress/aws_alb.blade.php` doesn't set `certificate-arn`). Multi-host
  doesn't add a new gotcha; document that a multi-SAN ACM cert or
  comma-separated ARNs go through the existing per-env `ingressAnnotations`
  passthrough, same as today.

## DNS + `/etc/hosts` — already built, just needs the right input

- `printIngressDnsGuidance()` already accepts an array and emits an anchor +
  CNAME per host — change call sites to pass `getWebHosts($environment)`
  instead of `[getHost($environment, 'web')]`.
- `getAllHosts()` already aggregates a `hostname => label` map for
  `/etc/hosts` sync and the "Active Service Links" table — add the
  additional hosts here (label: "Web (alias)"). `ensureHostsAreSet()` reads
  from this automatically, no other change needed.

## Wizards — one change, three call sites for free

Add an "any additional hostnames?" step (comma-separated `text()` prompt,
optional) to `EnsuresRealHosts`/`GathersEnvironmentData`. Because of the
earlier de-dup work this session, `larakube env`, `cloud:configure`, and
`cloud:configure --only=hosts` all route through the same shared trait
methods — one change covers all three.

## Out of scope (separate plan if ever needed)

- Wildcard/dynamic tenant subdomains (`*.tenants.example.com`) — needs a
  DNS-01 ACME challenge (DNS provider API token) for real certs; local's
  self-signed CA could do a wildcard trivially, but the cloud side is a
  materially bigger lift.
- A host on a completely different domain than the project's local TLD
  still needs the explicit-SAN fix above to get local HTTPS — covered.

## Tests

- `getWebHosts()` — dedup, ordering (primary first), empty-additional case.
- Ingress template tests — 2+ hosts render N `rules[]` + all hosts under
  `tls[0].hosts`; existing single-host snapshots must stay unchanged (no
  `additionalWebHosts` = today's exact output, zero regression).
- `generateAppCert()`/`certCoversHost()` — SAN includes explicit additional
  hosts; regeneration triggers when a new additional host is added even if
  the primary + wildcard already validate.
- `printIngressDnsGuidance()` calls — already covered by existing behavior,
  just confirm call sites pass the full list.

## Done when

New + full suite green, Pint/PHPStan clean, single-host projects produce
byte-identical output to before this change (no `additionalWebHosts` set).
