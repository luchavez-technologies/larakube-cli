# Feature Plan: Remote Template Registry (LaraKube Cloud serves the k8s template packs)

Prevents trivial fork-and-remove-paywall by moving the k8s manifest templates out of the CLI binary and serving them from LaraKube Cloud per `ClusterTool` entitlement.

## Sequencing: paywall-first (decided 2026-08-12)

This registry must NOT gate v1.0.0. The two mechanisms are sequential, not either/or — the registry is impossible without the entitlement system the paywall needs anyway:

1. **v1.0.0 — entitlements seam**: Cloud token endpoints + device binding + `larakube login`/paste-back trial redemption + fail-open `isEntitled(tool)` checks on gated commands (monitor, uptime, git, password, secrets, errors, vpn, cloud:create). Per `monetization-strategy.md`. The seam is the shared foundation for the registry; nothing in this plan is invalidated by shipping it first.
2. **v1.1.0 — remote template registry**: layered on the same seam. Phase 2 (CLI overlay, behavior-neutral) may land early as pure de-risking.

Fork-resistance is equivalent in both (rendered YAML capture / signed-pack resharing are always possible); the registry's real addition is the **renewal lever** (freeze-at-last-version semantics from the pricing worksheet), not DRM.

## Locked decisions

- **Gated surface**: ALL `resources/views/k8s/*` (29 cluster tools + infra namespaces + overlays) move out of the CLI binary. Only `larakube new` framework blueprints stay.
- **History**: public git history is left as-is — accepted exposure; the moat is maintenance speed, not secrecy.
- **Cloud app**: `cloud/` is the product app.
- **Fetch**: on-demand inside gated `*:init`; `templates:sync` is an optional manual refresh knob (never required for normal operation).
- **Entitlement boundary**: `ClusterTool` enum → pack access, reusing the device-token/entitlement design from `monetization-strategy.md`.
- **Rendering**: always client-side — secrets (`dbPassword`, `s3AccessKey/SecretKey`, admin tokens) live in the Blade context and must never leave the machine. Cloud serves raw signed Blade packs; the CLI renders locally.

## Architecture

### Cloud (`cloud/`)

- `POST /api/v1/templates/sync` — auth: device token (existing entitlements seam); body: `cli_version`, `tool_ids[]`. Response: per-tool entry `{ pack_url, pack_sha256, signature, min_cli, max_cli }`.
- `GET /api/v1/templates/{pack_id}` — signed gzipped tarball of that tool's Blade views + `manifest.json` (view-name → sha256).
- Signing: sodium ed25519; private key in Cloud env, public key embedded in the CLI at build time.
- Pack built by Cloud CI from the private templates repo (exact tool→namespace mapping from a committed inventory file).
- Entitlement: paid tools require active entitlement; base/infra tools (`traefik*`, `base`, `dns`, `metallb`, `nfs`, `overlays`, `companion`) served to any authenticated device.
- Consequence of moving all 29: every fresh machine needs connectivity for its first init; airgap remains covered because `bundle:build` (online build machine) bakes packs into the kit before `bundle:install`.

### CLI (`cli/`)

- New `TemplatePackService`: cache check → fetch → verify ed25519 signature + per-file sha256 → extract into version-keyed dir (`storage/templates-<cli-version>/<tool>/...` — same stale-cache discipline as `config/view.php`).
- **Zero call-site changes**: register cache dir as the first path in the View Finder (first match wins) before `resources/views` — every `view('k8s.*')` resolves from the pack when present, bundled views otherwise.
- New `TemplateSyncCommand` (manual refresh) + `TemplatePackService::ensure(tool)` hook called at the top of gated init commands, behind a Prompts `spin`.
- Gate integration: paid init = entitlement check (existing, per-invocation, fail-open) **AND** pack present (fail-closed with guidance when no cache + offline → "run `larakube login` / `templates:sync`").
- On-demand semantics: cache miss + offline = block with clear message; cache present = render with warning if pack version is stale.

## Phases

1. **Inventory** — script/table mapping every `k8s.*` namespace → ClusterTool (or infra) → free/paid; becomes the single source of truth for both builds (also feeds the airgap tooling).
2. **CLI overlay** — `TemplatePackService` + Finder precedence, extracting from a local pack dir (bundled views untouched). Zero behavior change, fully testable.
3. **Cloud pack service** — routes, controller, signing, entitlement filter, pack builder (tarball + manifest), tests with `Http::fake`-friendly contract.
4. **Migration** — private templates repo + Cloud CI pack job; `./build` stops bundling `views/k8s` (blueprints stay); CLI gains `templates:sync` + auto-`ensure()` in gated inits.
5. **Airgap + gates + docs** — `bundle:build` fetches packs at build time; paid-init gating; runbook updates.

## Verification (per AGENTS.md battle-testing standard)

- Every CLI change: `./build` then execute the official verb (`larakube monitor:init`, etc.) — first run hits the pack fetch, second run hits cache; simulate offline to prove fail-closed.
- Tests: `Http::fake` for all fetch paths; signature-verify failure test; Finder precedence test; bundle:install offline test.

## Honest limits

- Recoverable from history + from rendered YAML capture — the moat is the *maintained asset* and Cloud's per-tool entitlement, not secrecy.
- `larakube new` blueprints remain in the binary (free promise intact); all cluster manifests require connectivity on first fetch.

## Related

- `monetization-strategy.md` (device tokens, entitlement checks, fail-open philosophy)
- `larakube-cloud-pricing-worksheet.md` (freeze-at-last-version semantics, tier shapes)
- `airgap-bundle.md` (bundle:build online / bundle:install offline)
- `oss-tools-licensing-audit.md` (per-tool OSS licensing context)