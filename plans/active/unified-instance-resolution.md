# Plan: Unified Instance Resolution

Kills the class of bugs where commands derive the cluster-tool instance identifier from flags and hosts instead of reading the cluster registry — the `main`-vs-slug duplication that hit DATA live on 2026-08-09.

## Problem

- 57 files reference `'main'`; ~93 sites hedge `instance !== 'main' ? "x-{$instance}" : 'x'`.
- The same derivation pattern — `$domain === '' ? 'main' : instanceSlugFromHost($domain)` — is repeated in 7 commands: `sso:wire`, `vpn:wire`, `secrets:wire`, `tool:show`, `tool:remove`, `tool:alias`, `data:init`.
- The hidden invariant ("default host label == service hostPrefix") holds for every tool except DATA, whose default host is `pocket.luchtech.dev` while its prefix is `data`. Violating it made a plain `data:init` re-run deploy a second PocketBase (`data-pocketbase-{slug}`) and register a duplicate instance next to `main` (confirmed live 2026-08-09, 33s apart).

## Principle

**Instance identity always comes from the host, via the cluster registry.** `main` survives only as internal storage/resource naming (the bare-name sentinel for the default instance, matching every pre-multi-instance deployment). It stops being a value commands *derive* from flags.

## Steps

1. **`resolveInstanceForDomain(kubectl, tool, domain)`** in `InteractsWithToolRegistry`:
   - `domain === ''` → `'main'` (the default instance, bare resource names — legacy convention).
   - Otherwise: sanitize the host → `findToolInstanceEntryByHost()` first (registered entry wins, so `--domain=pocket.luchtech.dev` targets `main` when main already serves that host) → else `instanceSlugFromHost($host)` for genuinely new hosts.
2. **Replace all 7 derivation sites** with the helper (data:init's bespoke host-dedupe block is replaced by the helper — same logic, one source of truth).
3. **Hedge centralization**: `main → bare names` stays exclusively in `ClusterTool::components()` / vendorname closures / `registerTool`'s default — no new command-level `instance !== 'main'` conditionals.
4. **Live-cluster cleanup** (operator action after rebuild): `larakube data:remove --domain=pocket.luchtech.dev` tears down the duplicate slug instance created by the bugged path (the remove path derives the same slug).
5. **Tests**: per-site regression via `Process::fake` — registry holding `main`+host makes re-runs and explicit `--domain=<that host>` resolve to `main`, never a duplicate; unregistered new hosts still derive fresh slugs. Existing data:init regression stays as the anchor.

## Explicitly out of scope (v2 candidate)

Abolishing `main` entirely (always-suffixed resource names) — requires a registry migration plus resource/PVC/ingress/tenant renames; breaking for every deployed cluster. Parked as a v2.0 breaking migration.

## Related

- `remote-template-registry.md`, `monetization-strategy.md` (sequencing context)
- Idempotency & Safety Standard in `AGENTS.md` (wire/init commands must update existing targets in place, never append duplicates)