# Forgejo as a data app

**Status:** Planned 2026-12-12. Part of [apps-as-data.md](apps-as-data.md).

## Why Forgejo is harder than the apps before it

The built-in `tool:init --tool=forgejo` does five things after applying manifests, all through
`kubectl exec … su-exec git forgejo …` from the installer's machine:

| Step | Built-in | In a package |
|---|---|---|
| Admin user | `forgejo admin user create` | A setup sidecar in the pod runs it on every start, skipping a user that exists. Password from `${credentials_secret}`. |
| Registry token | `generate-access-token`, shown once, written back to the Secret | A dedicated non-admin `registry` user with a generated password instead: nothing to write back, and it can push only to its own namespace. |
| Actions runner | `forgejo-cli actions register --secret …` (offline) | The engine generates the 40-hex runner secret; the sidecar registers it with the labels on every start (register is idempotent but rewrites labels, so they're always passed). |
| SSO | `UsesCliOidc`: `forgejo admin auth add-oauth` over exec | The sidecar reconciles the auth source from the OIDC Secret's env on every start; `sso:wire` already restarts the app. |
| SSH on 2222 | LoadBalancer Service + `openToolPorts()` (cloud firewall + UFW) | **Dropped (decided 2026-12-12).** Git goes over HTTPS on 443 only: clone, push and LFS with a token or password. Forgejo's SSH server is off (`FORGEJO__server__DISABLE_SSH=true`), so no LoadBalancer and no open port. SSH could come back later as an opt-in if someone needs it. |

The built-in also has bugs the package fixes:
- bucket names are fixed (`forgejo-storage`, …), so a second instance shares the first one's buckets;
- the Commons **admin** S3 key is written as a literal env value on the Deployment (ADR 0018);
- the Valkey URL has no login.

## The LaraKube CLI's project features that use Forgejo

These are an integration with a forge (like GitHub), not app-install code, so they stay. What
changes is how they **find** a Forgejo install: today through `ClusterTool::FORGEJO`,
`ToolInstance::forHost(FORGEJO)` and fixed key names.

- `ForgejoRegistryLogin` (used by `cloud:configure` and `InteractsWithGitForge`): registry login.
- `GitLoginCommand`, `PipelineTestCommand`, `GathersEnvironmentData`, `InteractsWithRemoteDeploy`,
  `ConfiguresCloudEnvironment`, `ChecksCloudflareProxy`.

**Engine piece: `provides:`** in app.yaml, so the CLI finds a capability without knowing the app:

```yaml
provides:
  container_registry:
    username: { secret: ${credentials_secret}, key: registry-username }
    password: { secret: ${credentials_secret}, key: registry-password }
  git_forge:
    api: https://${host}/api/v1
```

The CLI looks up installed apps (`InstalledDataApps`) that provide `container_registry` for a host.

## Engine pieces, in order

1. `provides:` and a lookup by capability and host (decided 2026-12-12: the project-side Forgejo
   code stays as a forge integration and finds installs through this).
2. Secret kind for the runner secret: `hex` length 40 (exists).

## The package (written, live-tested on Kiri 2026-12-12)

`cloud/database/data/apps/forgejo/`, not committed yet: it ships with the built-in's removal.

- Forgejo 16.0.7 (latest 16.0 patch; 17 is its own upgrade), runner 13.1.0, Podman v5.8.4, all
  digest-pinned. Job image `node:24-trixie` by tag, as the built-in.
- A `setup` init container runs on every start, before the server: app.ini from env, migrate,
  admin `larakube` and non-admin `larakube-registry` when missing, `forgejo-cli actions register`
  with the engine's hex-40 secret, and add-or-update of the `zitadel` sign-in source when the
  OIDC secret has a client id. Doing it before start avoids Forgejo's in-memory source cache.
- The runner's Podman uses kernel overlay (`mount_program = ""`), so no `/dev/fuse` hostPath,
  which packages can't use. Its container is listed first: Cloud's validator treats the first
  container as primary.
- Live on Kiri: install, admin sign-in, HTTPS push, an Actions job (checkout, node, steps) all
  worked; generic package upload by `larakube-registry` went to the packages bucket; the
  registry user gets 403 on the admin API; a restart re-ran setup without duplicates.
  The artifact upload failed only because job containers don't trust the LaraKube Local CA on
  `git.test`; a real certificate doesn't have this.
- Found and fixed on the way (CLI): the renderer wrote `emptyDir: {}` as `[]`; the Commons
  SeaweedFS ran out of volumes (15 on Kiri; each bucket's first write took 7).

## Order of work

1. Engine: `provides:` + lookup; move the project features to it.
2. ~~Package + live test on the local cluster (Kiri).~~ Done.
3. ~~Remove the built-in, together with committing the package.~~ Done; `provides:` landed with it (step 1).
