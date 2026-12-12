# oCIS as a package

Part of [apps-as-data](apps-as-data.md) (ADR 0048). Status: built 2026-12-12; package tested in Docker. Live test on cloud.test is left to the user.

## What the built-in does today

- **One Deployment** (`ocis server`) with a state volume at `/var/lib/ocis`, file contents on the Commons S3 (`s3ng`), or on the volume (`posix`) with `--db=sqlite` / `--no-plex`. `--db` never meant a database: oCIS has none.
- **Fixed IDs** for the system user, service account, admin and storage mounts, plus about 15 LDAP/IDM passwords all set to the admin password, and six generated keys.
- **A CSP ConfigMap** whose checksum restarts the pod when it changes.
- **Office** (`drive:office:init`): Collabora in its own Deployment at `office.<host>`, plus a `collaboration` container in the oCIS pod.
- **Extensions** (`drive:ext:add|remove|show`): `kubectl exec` into the pod, then download a zip from the marketplace with no version pin and no checksum.
- **SSO:** a public client. Roles reach oCIS through an `ocisRoles` claim that a Zitadel Action builds, created by `sso:wire` only for oCIS (`InteractsWithZitadelApi::OCIS_ROLES_SCRIPT`). Roles: `ocisAdmin`, `ocisSpaceAdmin`, `ocisUser`.
- **Mail:** `NOTIFICATIONS_SMTP_*`.

## What the package format lacks, and the general fixes

1. **A second hostname.**
   - Today `hosts[1]` falls back to the main host, and every Ingress points at the main Service.
   - Add to each `hosts` entry:
     - `subdomain: true`: the host is `<prefix>.<main host>`, the same rule the built-in uses for `office.<host>`. It is claimed by the host check and given as `${hosts.<prefix>}`.
     - `service: <component>`: the Ingress points at that component's Service.
     - `when: <expression>`: no Ingress unless it holds.
   - Useful beyond oCIS, for any app with a second web UI.
2. **Roles without a per-app Zitadel Action.**
   - oCIS can read roles from any claim and map claim values to its roles through its proxy config file.
   - Point it at the flattened `groups` claim the engine already sends (Headlamp uses it). Map `ocis-admin` → admin, `ocis-space-admin` → spaceadmin and `ocis-user` → user, highest first.
   - This retires `OCIS_ROLES_SCRIPT`, and the role names follow the `<slug>-` rule.
   - **Breaking for live installs:** existing grants of `ocisAdmin` and the other two roles must be granted again under the new names. No migration code (pre-release rule); the user re-grants.
3. **Extensions as pinned data.**
   - One `toggle` input per extension in the package.
   - Each extension has a pinned version and a SHA-256.
   - An init container downloads, checks and unpacks the selected extensions into the apps folder, and removes the ones it installed earlier that are now off.
   - `drive:ext:*` goes away; changing extensions means changing the input.
   - Only extensions in ownCloud's official marketplace, current for oCIS 8.

4. **Browser-app sign-in.** The package path of `sso:wire` sent Zitadel only `redirect_path`. oCIS's web app also needs:
   - a public client (no secret, PKCE): `public_client: true`, documented before but not used;
   - its silent renewal page: `extra_redirect_paths`;
   - its sign-out return: `post_logout_redirect_paths`. Zitadel refuses a sign-out to an unregistered address.
   All three are general fields now.

## The package

- **oCIS:**
  - Latest stable (check releases and arm64 first; the built-in has 8.0.6, latest seen is 8.2.4).
  - 8.2.4 (Docker Hub also has 9.0.0, but GitHub has no 9.0.0 release yet).
  - `requires.s3` from the Commons for file contents; metadata stays on the volume.
  - Backup volume `storage` at `/var/lib/ocis`.
- **Office:**
  - A `office` toggle, default off (memory), with `saves_memory_mb`.
  - Collabora in `office.yaml` (`when: inputs.office`), as its own Deployment, with the collaboration Service.
  - The collaboration service runs **in the oCIS pod** (`office-sidecar.yaml`, a patch): every oCIS service listens on loopback and its registry hands out loopback addresses, so a separate pod can't reach them. The built-in did the same.
- **Role mapping** in `proxy.yaml`. The driver is left to the wiring (`PROXY_ROLE_ASSIGNMENT_DRIVER=oidc` only once SSO is wired), so unwired installs keep oCIS's own roles.
- **CSP** in a ConfigMap, allowing `${hosts.office}`; the engine's defaults checksum restarts the pod on changes.
- **Access** shows the admin user and password, and the office URL when office is on.

## CLI removal

- `ClusterTool::OCIS`, `SharedClusterService::DRIVE`, `OcisTool`, `InteractsWithOcisExtensions`.
- `app/Commands/Ocis/*`, `app/Commands/Drive/*` (including `drive:office:init`), `resources/views/k8s/ocis/*`.
- `OCIS_ROLES_SCRIPT` and its use in `sso:wire`.
- Entries in `SupportedDriversTrait`, ToolInitSpec, ToolInitCommands, ToolFootprint, `CloudAppsInstallCommand` and `config/templates.php`.
- `CloudSuiteRunCommand`'s `drive` suite, and Cloud's experimental Drive page that used it. Office and extensions are now inputs; changing them is `app:update --input ...`. Cloud has no screen yet to change an installed app's inputs: that general screen replaces the Drive page (Cloud follow-up).
- `ssoAdminRoles()` and its whole path (the `flattenOcisRoles` Action, `sso:wire --admin-email`, the Action in `sso:org-grant`): oCIS was its only user. `grantableRoles()` folds into `rbacRoles()`; `ssoAdminProjectName()` is renamed `sharedProjectName()`.
- Earlier test sweeps used OCIS as their stand-in, so this sweep needs a new one (Grafana or NetBird).

## Testing

- **Pest:** host rules (subdomain, service, when, the host check), and the role mapping file.
- **Docker:** oCIS against SeaweedFS and Mailpit:
  - admin sign-in;
  - an upload landing in S3;
  - an extension installed and verified by checksum;
  - office on: Collabora reachable and oCIS offering it;
  - the SSO redirect and the role mapping read from a `groups` claim.
- **Docker results:**
  - Admin WebDAV upload lands in the bucket and downloads; a wrong password gets 401; the file survives a restart.
  - Extensions: install, a no-op re-run, removal when switched off, and a tampered zip refused while oCIS still starts.
  - SSO wired: the web app points at the issuer with the client ID, the CSP allows the issuer and `office.<host>`, and admin password sign-in still works.
  - Office: Collabora is offered for `.docx`; a new document opens with a token; the bridge's WOPI file info answers with write access.
  - Role mapping: the yaml keys and role names match oCIS 8.2.4's source. Not exercised with a real token.
- **The user, live on cloud.test:** real Zitadel sign-in with each role, signing out, and editing a document in Collabora.
- **luchtech-vps:** its built-in oCIS uses `ocis-secrets-<instance>`; the package uses `ocis-credentials-<instance>`. Fixed by hand later; no adoption code.

## Order

1. Engine: host rules (CLI, with tests, docs).
2. Package, tested in Docker.
3. CLI removal and the test sweep, then commits in Cloud and CLI.
