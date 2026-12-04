# Managed external tools: one install, pinned and verified

Status: planned, not started.

## Goal
A user installs only the LaraKube CLI. Every external tool it drives (kubectl, kustomize, OpenTofu, Helm, k9s, tea, gh, …) is fetched by the CLI itself the first time a command needs it, at a pinned version, verified by checksum, into `~/.larakube/bin`.

## Why not one fat binary
- The CLI is PHP packaged by phpacker; the tools are separate Go binaries, so "one binary" can only mean embedding and extracting them.
- That adds a few hundred MB per OS/arch to every CLI download and update.
- A security fix in a tool would need a LaraKube CLI release to reach users.
- Most users never run half the tools.

Air-gapped installs are the exception: `bundle:build` already assembles an offline kit and is where tools get bundled.

## Today
- kustomize: pinned per project (`kustomizeVersion`), installed to a managed path (`InteractsWithKustomize`). The model to follow.
- k9s: `InstallsK9s` downloads `releases/latest` with no checksum. Fix first.
- Others: expected on PATH, each command checks and errors on its own.

## Design
1. A `ManagedTool` enum: one case per tool, owning its pinned version, per-OS/arch download URL, archive layout, binary name, and SHA-256 per artifact (the published checksums file, or recorded digests).
2. One resolver, `ManagedTools::path(ManagedTool)`: an existing binary in `~/.larakube/bin` at the pinned version wins; otherwise download, verify the checksum, extract, chmod, return the path. A checksum mismatch is a hard error, never a warning.
3. Commands call the resolver instead of assuming PATH. A user's own PATH binary is used only when they opt in (e.g. `--use-system-tools` or a global config flag), never silently.
4. `larakube tools:list` / `tools:update` show and refresh what is installed.
5. Versions are bumped deliberately, after checking the real latest release (memory rule: check latest versions; a stale ESO pin caused incidents).
6. `bundle:build` copies the same pinned artifacts into the offline kit.

## Licenses (re-check each tool's current license before adding it)
- Apache 2.0: kubectl, kustomize, Helm, k9s, k3s: redistribution fine with LICENSE/NOTICE.
- MPL 2.0: OpenTofu: fine unmodified.
- MIT: gh, tea.
- Avoid bundling BSL (Terraform) and AGPL (e.g. MinIO client) tools.

## Phases
1. `ManagedTool` enum and resolver; move kustomize onto it; fix k9s (pin + checksum).
2. Move kubectl, OpenTofu, Helm, tea, gh.
3. `tools:list` / `tools:update`, and `bundle:build` reuse.

## Also noted
- `larakube up` writes `.infrastructure/k8s/base/config.yaml` (only a "Redundant" comment) while heal deletes it. One of them is wrong; the file should not be generated at all.
