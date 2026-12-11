# 0046. Versioning across LaraKube software

**Status:** Accepted

Extends [0025](0025-conventional-commits-and-automated-releases.md) from the LaraKube CLI to every piece of LaraKube software.

## Context

Each repo grew its own way of naming releases:

| Software | Before this decision |
|---|---|
| LaraKube CLI | SemVer `0.y.z`, computed from Conventional Commits on `main` (ADR 0025), plus a moving `canary` from `develop` |
| Runner image | Dated tags (`vYYYY.MM.DD`) for stable, `canary` and `canary-<sha>`; production pins a digest |
| LaraKube Desktop | Stable only from a hand-pushed `v*` tag; canary is `0.0.1-canary.<run>`; local builds show `1.0.0`, NativePHP's default |
| LaraKube Cloud | No versions; every push to `main` deploys |

The CLI's automated scheme worked well for the v0.35.0 release: the version came from the commits, with no human picking a number and no accidental major bump. The other repos need the same certainty without forcing one scheme onto things that ship differently.

## Decision

**The scheme follows how the software reaches people.**

1. **Software people install (LaraKube CLI, LaraKube Desktop): SemVer from Conventional Commits.**
   - Each repo's CI computes the next version on `main` from the commits since the last `v*` tag, with ADR 0025's rules: `feat` bumps minor, `fix`/`perf` patch, everything else none, breaking changes bump minor while pre-v1.
   - `develop` publishes a moving `canary` prerelease; `main` publishes the stable release and its tag. Nobody picks version numbers by hand.
   - Builds that aren't releases say so (`0.0.0-dev`), never a real-looking version such as `1.0.0`.

2. **Images that package other software (the runner): dated tags, pinned by digest.**
   - Stable images are `vYYYY.MM.DD`, built on demand after a CLI release; `canary` follows the CLI's canary.
   - What's inside is recorded as image labels under `app.larakube` (reverse DNS of larakube.app), because the runner's meaningful version is the CLI it contains:
     - `app.larakube.cli.version`: the CLI version inside;
     - `app.larakube.cli.trusted-keys`: the signing keys that CLI trusts (from `larakube templates:keys`). Cloud sends an install down the signed-release path only when the runner trusts the release's key, so a new key or release can never get ahead of the runner.
   - Production references the image only by `@sha256:` digest. Cloud refuses an unpinned runner on `cloud-production`.

3. **Services LaraKube runs itself (LaraKube Cloud): no version numbers.**
   - Customers never choose a Cloud version. The deployed commit is the version and the image digest is the record.
   - Conventional Commits still apply, so "What's new" notes can be generated from them, without numbers.

4. **Rules shared by all of them:**
   - Conventional Commits in every repo.
   - `develop` → canary or staging; `main` → stable or production.
   - **No v1.0.0 or major bump for anything without explicit instruction from the owner** (`Release-As: 1.0.0` or a hand-made tag). This applies to Desktop's first stable release too, which starts at `v0.1.0`.
   - A release's version and its tag are immutable once published; only `canary` moves.

## Consequences

- LaraKube Desktop adopts the CLI's version script and release flow; see `desktop/plans/active/versioning-and-releases.md`. Its sidebar stops showing `v1.0.0` for local builds.
- The runner and Cloud keep their current behavior; this ADR records it as intended rather than accidental.
- New LaraKube software picks one of the three schemes above by how it ships, and records which in its README.
