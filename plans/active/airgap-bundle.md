# Air-Gapped On-Prem Bundle — Implementation Plan

**Status:** ✅ BUILT — header was wrong. Verified 2026-08-08: `bundle:build` ships and its own description reads "Assemble a self-contained air-gapped install kit (images + manifests) for an on-prem customer", alongside `bundle:install`, `bundle:zip`, `bundle:unzip`, `bundle:update`. Custom-CA support landed too. What remains is packaging/pricing for the paid tier, not the mechanism.

## Why

Real prospect pain (small on-prem/air-gapped sites, USB-only file transfer, non-technical customers):
1. He hand-builds a per-customer delivery kit: spin a same-OS droplet → zip OS deps → `docker save` each image (mysql, redis, …) → rsync back → assemble a bundle + a bespoke Python install menu → hand off via Dropbox/USB.
2. Per-customer images with **secrets baked in** → N rebuilds per release.
3. TLS on zero-internet boxes → customers hand-roll self-signed certs or do the Let's-Encrypt-on-another-machine dance; guiding non-technical users is the worst part.

K8s + LaraKube collapse most of this. **k3s is a single static binary with an official air-gap image path**, and LaraKube can **derive the exact image set from `.larakube.json`** (every driver enum exposes `getDockerImage()`), already resolves target arch, already sideloads via `ctr images import`, already splits secrets out of the image, and already has a **local-CA → Traefik `TLSStore` → `larakube trust`** pipeline for local HTTPS. The installer *is* the `larakube` binary — maintained once, not forked per customer.

Note: problem #2 (baked-in secrets) is **already solved** by LaraKube's split-`.env` → `laravel-config` ConfigMap + `laravel-secrets` Secret model (one image per release; per-site Secret injected at install). This plan covers the bundle + offline install + cert generalization.

## Goals / non-goals

**Goals**
- One command on the build side produces a self-contained, reproducible USB kit for a given env.
- One command on-site installs everything offline (k3s + images + manifests + TLS + per-site secrets), no internet, no `openssl`, no `kubectl` knowledge.
- Delta updates (ship a new app image tarball, roll + migrate) without re-bundling everything.
- TLS works both ways: internet → existing Let's Encrypt path; air-gapped → generated self-signed cert + CA, trusted via `larakube trust`.

**Non-goals (for v1)**
- Multi-node air-gapped clusters (single-node k3s first; multi-node later).
- A GUI installer (the `larakube` prompts are the UX; a thin shell bootstrap covers the pre-binary step).
- Windows on-prem servers (Linux k3s targets first).

## Command surface

| Command | Runs where | Does |
|---|---|---|
| `bundle:build [environment]` | build machine (online) | assemble the kit for the target arch |
| `bundle:install` | customer machine (offline, from USB) | install k3s offline, import images, generate/issue TLS, prompt + create secrets, apply manifests, wait for rollout |
| `bundle:update` | customer machine (offline) | import the new app image tarball, roll the deployment, run migrations |

`update` is already taken (CLI self-updater) → namespacing under `bundle:` is required, not optional.

## The kit (what `bundle:build` produces)

A single directory/tarball, e.g. `dist/<app>-<env>-<arch>-bundle/`:
```
larakube                      # the standalone binary for the target arch
k3s                           # k3s binary (pinned version)
k3s-airgap-images-<arch>.tar  # k3s system images (official airgap tarball)
images/                       # app + service images, docker save'd
  app.tar                     #   the project image (one per release, secrets NOT baked)
  mysql.tar  redis.tar  ...   #   derived from the blueprint's enums
  traefik.tar                 #   traefik:v3.1
manifests/                    # generated kustomize tree for <env>
bundle.json                   # manifest: arch, k3s version, image list+digests, app version, checksums
install.sh                    # tiny bootstrap → installs k3s offline, then hands off to `./larakube bundle:install`
README / CA install steps
```

**Image derivation (the key automation):** union of
- the app image (built `--platform linux/<arch>`, `--target deploy`),
- `getDockerImage()` for each configured `DatabaseDriver` / `CacheDriver` / `ScoutDriver` / `StorageDriver`,
- system images: `traefik:v3.1` (+ dashboard if `isSystem`).
Each `docker save`'d to `images/*.tar`; recorded in `bundle.json` with digests. No hand-maintained list → no drift when a service is added.

**Arch:** `bundle:build --arch=amd64|arm64` (reuse `normalizeArch`/`resolveDeployPlatform`). Match the customer's CPU arch, not their OS distro (k3s is a static binary).

## `bundle:install` bootstrap sequence (offline)

1. **Preflight:** root/sudo, arch matches `bundle.json`, ports free.
2. **k3s offline:** copy `k3s-airgap-images-<arch>.tar` → `/var/lib/rancher/k3s/agent/images/`, install k3s with `INSTALL_K3S_SKIP_DOWNLOAD=true` (single-node). Wait for node Ready.
3. **Import app/service images:** `k3s ctr -n k8s.io images import images/*.tar` (same mechanism as today's SSH-sideload, sourced from files).
4. **TLS:**
   - internet reachable → existing Let's Encrypt path (Traefik ACME).
   - air-gapped → generate cert from LaraKube CA for the customer's host/IP, create a `kubernetes.io/tls` Secret, wire Traefik's default `TLSStore`. Emit the CA + `larakube trust` instructions (or pre-loaded into their golden image).
5. **Secrets (per site):** guided prompt for the customer's secret values (or read a provided `.env.<env>`), create the `laravel-secrets` Secret + `laravel-config` ConfigMap in-namespace. Secrets never travel in the image or the shared kit.
6. **Apply:** the manifests, wait for rollout; `AUTORUN_LARAVEL_MIGRATION` runs migrations on boot.
7. **Verify:** print URL, health, and the CA-trust reminder.

## `bundle:update` (delta)

`bundle:build --update` emits a small kit: new `images/app.tar` + changed manifests + bumped `bundle.json`. On-site `bundle:update` imports the app image, rolls the deployment (migrations via AUTORUN or `larakube art migrate`). No full re-bundle, no re-import of unchanged service images.

## Customer reality (resolved design)

**Distro & k3s state — target arch, not distro.** k3s is a static binary that runs on any modern Linux (Ubuntu/Debian/RHEL/Rocky/SUSE/Alpine), bundling its own containerd — so `bundle:build` targets **arch (amd64/arm64)**, not the OS distro. This deletes his "spin a same-OS droplet to gather deps" step. `bundle:install` is **idempotent and detects existing k3s**: cluster already present → skip install, import + apply only; absent → offline-install; version mismatch → warn, don't clobber. Edge branches (k3s's own installer covers most): **systemd vs OpenRC** unit, **SELinux enforcing** context.

**Per-customer env — auto-generate on-box, don't hand-fill.** Most env is derived and identical per customer (DB_HOST = service name, ports, drivers). `bundle:install` **auto-generates on the box** what it can — `APP_KEY` (already done today), DB/Redis passwords — which **never enter the bundle and the vendor never sees them**. It **prompts only for the 1–2 genuinely business-specific values** (hostname/IP for TLS+ingress, optional license key), writing them into the in-namespace `laravel-secrets` Secret + `laravel-config` ConfigMap. Power-user path: a pre-filled `.env.<env>` on the USB is read instead of prompting. ⇒ the shared bundle is **identical for every customer of a given arch**; secrets are local and rotatable without a rebuild.

**Final product.**
- *Vendor side:* `larakube bundle:build production --arch=amd64` → one folder/tarball, same for all amd64 customers, built once per release.
- *Customer side:* one command —
  ```
  sudo ./install.sh        # → larakube bundle:install
    ✓ Detected Linux (rocky 9, amd64) — no k3s found, installing offline…
    ✓ Imported 5 images into containerd
    ? Server hostname or IP ›  app.acme.local
    ✓ Generated APP_KEY, DB password, TLS cert (self-signed, app.acme.local)
    ✓ Applied manifests — rollout ready
    ✓ Live: https://app.acme.local   (trust the CA: `larakube trust`, CA at ./ca.crt)
  ```
  No Docker, kubectl, openssl, or internet.
- *Updates:* USB in the next bundle → `larakube bundle:update` (import app image, roll, migrate).

## Reused vs new

**Reused (already in the CLI):**
- Enum `getDockerImage()` derivation; arch resolution (`normalizeArch`, `resolveDeployPlatform`, `InteractsWithRemoteDeploy`).
- `ctr images import` sideload logic (generalize from SSH-stream to file source).
- Local-CA → `TLSStore` → `larakube trust` (`InteractsWithSslTrust`, `TrustCommand`) — **generalize the host from `*.dev.test` to an arbitrary on-prem host/IP.**
- Split-`.env` → ConfigMap/Secret (`splitEnvForK8s`, `syncSecretsAndConfig`); `AUTORUN` migrations.
- Manifest generation (`GeneratesProjectInfrastructure`).

**New:**
- `BundleBuildCommand`, `BundleInstallCommand`, `BundleUpdateCommand`.
- `bundle.json` format + checksum/verify.
- k3s binary + airgap-images fetch (build side) and offline install (on-site).
- `install.sh` bootstrap (the only pre-binary step).
- Cert flow generalization to host/IP + non-local `TLSStore` wiring.

## Phases

1. **Cert generalization** — extend the local-CA/`TLSStore`/`trust` pipeline to an arbitrary on-prem host/IP; verify Traefik serves it. (Unblocks the worst customer pain; useful even without bundling.)
2. **`bundle:build`** — image derivation + `docker save` + k3s artifacts + manifests + `bundle.json`. Verifiable by inspecting the kit; no cluster needed.
3. **`bundle:install`** — offline k3s + import + TLS + secrets + apply. Validate on a real disconnected VM (cut network).
4. **`bundle:update`** — delta build + on-site roll/migrate.
5. **Docs + paid-tier packaging** — "Air-Gapped On-Prem Kit" guide; gate behind the Pro/Console tier.

## Open questions / risks

- **k3s version pinning** — bundle a known-good k3s; record in `bundle.json`; document the upgrade path (ship a new k3s in a future bundle).
- **Bundle size** — service image tarballs are large; dedupe across releases (only ship changed layers? `docker save` is whole-image — consider per-image opt-out for images already on-site).
- **Secret handoff UX** — ✅ resolved (see *Customer reality*): auto-generate on-box, prompt for the 1–2 business values, or read a pre-filled `.env.<env>` from the USB; vendor never handles customer secrets.
- **CA trust on locked-down clients** — `larakube trust` covers mac/Linux/Windows, but some sites pre-image browsers; document pre-loading the CA.
- **Multi-arch** — v1 = one arch per bundle; detect/parametrize.
- **Verification/supply-chain** — checksum every artifact in `bundle.json`; consider signing the bundle (ties to the digest-pin hardening already shipped).

## Security notes
- Secrets are **never** in the image or the shared kit — injected on-site into a K8s Secret, rotatable without a rebuild.
- Air-gapped image supply chain: images are imported by content; record digests in `bundle.json` and verify on import (parity with the registry digest-pin work).
- Namespace isolation + least-privilege deploy SAs apply unchanged — strong story for multi-tenant small-company on-prem.
