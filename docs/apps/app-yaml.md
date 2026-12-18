# `app.yaml` Release Schema (`schema: 1`)

This document defines the release format for official apps, kept in LaraKube Cloud (`cloud/database/data/apps/<slug>/app.yaml` + `manifests/*.yaml`, or authored in Cloud Admin), validated by `larakube app:validate <path>`, signed and published to LaraKube Cloud, and executed by `larakube app:install` / `app:update`.

---

## 1. Repository Layout

```text
apps/<slug>/
  app.yaml
  manifests/
    shared.yaml
    ingress.yaml
    ...
```

---

## 2. Top-Level Metadata

| Field | Type | Required | Description |
|:--|:--|:--|:--|
| `schema` | `integer` | Yes | Format version. Must be `1`. |
| `name` | `string` | Yes | Human display name (e.g. `Photon`). |
| `slug` | `string` | Yes | Lowercase URL/registry key (`[a-z0-9-]+`), matching directory name. |
| `version` | `string` | Yes | SemVer release version (ADR 0046, e.g. `1.0.0`). |
| `category` | `string` | Yes | Store/catalog category (`automation`, `data`, `analytics`, `security`, etc.). |
| `icon` | `string` | No | Icon key or emoji matching catalog conventions. |
| `description` | `string` | Yes | Plain-language summary shown in Cloud and `tool:catalog`. |
| `multi_instance_group` | `string\|null` | No | Optional collision group (e.g. `data` so `pocketbase`, `directus`, `wordpress` do not collide on host/instance). |
| `breaking` | `boolean` | No | Marks major/breaking upgrades (default `false`) so Cloud/CLI prompts for or runs a pre-upgrade backup. |
| `upgrade_notes` | `string\|null` | No | Operator warning shown before applying an upgrade (e.g. a major release that changes a setting's default). |

---

## 3. Section Reference

### `images`
Map of logical image keys to digest-pinned container references:

```yaml
images:
  photon:
    repository: example/photon
    tag: 1.4.0
    digest: sha256:... # mandatory in published releases
```

Referenced in manifests via `${image:<key>}` (expands to `<repository>:<tag>@<digest>`). `AppSchema` rejects un-digested images at publish/install validation time.

### `inputs`
User-supplied install options rendered dynamically in Cloud (ADR 0045) and Desktop (`--input=key=value` / `--inputs-file`):

- `key`: snake_case identifier.
- `label`: form/prompt label.
- `description`: optional help text.
- `type`: `text | email | select | toggle | secret | number`.
- `required`: boolean (default `false`; missing required inputs throw `MissingFlagException` non-interactively).
- `default`: scalar default.
- `options`: `{ value: label }` map when `type: select`.
- `saves_memory_mb`: optional integer MB reclaimed when a memory-saving choice (such as `db: sqlite` or disabling an optional sidecar) is selected (used by `AppFootprintResolver`).
- `hidden`: boolean (default `false`).
- `env`: optional env key such as `STRIPE_SECRET`. The answer is the app's own setting, not an install option: the installer stores it in the app's custom env (the custom Secret for a `secret` input, mirrored to OpenBao; the custom ConfigMap otherwise), never in the saved inputs, and it can't be used as `${input:<key>}`. Community packages made from `.env.example` use this for secrets asked at install.

### `settings`
Runtime configuration keys stored in a ConfigMap (`${name}-defaults`) that operators can inspect/adjust post-install (`tool:env`):

```yaml
settings:
  - key: PHOTON_ALLOW_UPLOADS
    label: Allow uploads
    help: Lets signed-in users upload new photos.
    type: boolean # boolean | number | string
    default: "true"
    unit: null
```

#### Three-Layer Environment Contract

Every data app enforces strict Kubernetes env precedence across three layers:

1. **Layer 1 (`envFrom` #1 — `${defaults_configmap}`):** Tunable app defaults populated from `settings` and `env`. Overridable by users.
2. **Layer 2 (`envFrom` #2–3 — `${custom_env_configmap}` & `${custom_env_secret}`):** Arbitrary user-supplied overrides and extra config vars or secrets injected via `tool:env:set`, Cloud/Desktop UI, or `--env`/`--env-secret` at install (Secrets mirrored to OpenBao). Always wins over Layer 1 and is always mounted empty-safe via `envFrom`.
3. **Layer 3 (inline `containers[].env:`):** Strictly LaraKube-managed invariants (DB/Redis/S3 connections, `URL`/`PORT`, generated app master secrets, and wired `smtp`/`oidc` secret refs). Highest Kubernetes precedence; UI flags these keys as LaraKube-managed.

Migrating any app to data requires auditing all upstream env vars into Layer 1 (`settings` / `env`) vs Layer 3 (inline `env:`), ensuring tunable defaults never sit inline where Kubernetes would silently ignore user overrides in `${name}-custom`.

### `secrets`
Secrets automatically generated and stored in `${name}-credentials` (synced to OpenBao when available):

- `name`: secret key inside `${name}-credentials` (e.g. `encryption-key`, `db-password`).
- `kind`: one of the kinds below.
- `length`: byte/char length (applicable to string/random/hex/base64/prefixed_token kinds).
- `reuse_existing`: boolean, defaults to `true` (never regenerates existing keys on re-run/adopt).
- `when`: an expression; the secret is only made when it is true.

**Independent kinds:**
- `password`, `random_string`, `hex`, `base64`, `uuid`.
- `rsa`: a 2048-bit RSA private key (PEM).
- `pkcs12`: a self-signed PKCS#12 bundle.
- `ec_keypair`: an EC P-256 private key as a JWK (`kty`, `crv`, `x`, `y`, `d`, plus a random `kid`).
- `prefixed_token`: `prefix` plus `length` (default 22) random base64url characters. With `checksum_salt`, an underscore and a checksum follow: base64url(sha256("<salt>|<prefix><random>")), cut to `checksum_length` (default 8).

**Derived kinds** are made from other secrets of the same app, which must be declared above them. A derived value is remade whenever a secret it comes from is remade, so tokens never stay signed with a key that is gone.
- `argon2id`: a hash of `hash_of`.
- `jwt`: a token with `claims` plus `iat` and `exp` (`ttl_days`, default 1825). `alg: HS256` (default) signs with `signed_with` as a plain secret; `alg: ES256` signs with an `ec_keypair` and puts its `kid` in the header.
- `jwks`: a JSON Web Key set built from the `ec_keypair` secrets in `keys`, plus any plain secrets in `symmetric` as `oct` HS256 keys. `private: true` includes the private part (for the service that signs); otherwise only the public part. `shape: set` (default) gives `{"keys": [...]}`, `shape: list` the bare array.

```yaml
secrets:
  - name: jwt-secret
    kind: base64
    length: 30
  - name: anon-key
    kind: jwt
    signed_with: jwt-secret
    claims: { role: anon, iss: supabase }
  - name: signing-key
    kind: ec_keypair
  - name: jwt-jwks
    kind: jwks
    keys: [signing-key]
    symmetric: [jwt-secret]
  - name: publishable-key
    kind: prefixed_token
    prefix: sb_publishable_
    checksum_salt: supabase-self-hosted
```

### `requires`
Cluster backing services provisioned before applying manifests:

- `postgres`, `mysql` (MariaDB), `redis`, `s3`, `headless_chrome`:
  - `required`: boolean or conditional `when` expression (e.g. `inputs.db == 'postgres'`).
  - `min_version`: optional minimum constraint.
  - `source`: `commons | own | external` (default `commons`; per-instance active `bindings.<service>` stored in `${name}-app-spec` allow transitioning an existing install from Plex Commons to external managed services like AWS RDS, ElastiCache, or R2/S3 via `app:update` with zero manifest changes).
  - `sqlite_alternative`: boolean when `--db=sqlite` / `--no-plex` bypasses Commons DB.
  - `roles`: optional post-create PostgreSQL roles/grants (for `windmill`).
  - `buckets`: single string or map `{ public: ..., private: ... }` for S3 multi-bucket apps.
  - `optional`: boolean (provision only if Commons provides the capability, e.g. an S3 bucket that only enables thumbnails).
  - `db_secret_template`: optional Go template string for OpenBao static role rotation (`secrets:wire`).

What `app:install` and `app:update` create on the Plex Commons for `source: commons`: **each app gets its own resource and its own login for every service**, never a shared or admin credential. One handler per kind (`App\Apps\Commons\*Handler`) does it, and it is skipped when the caller's bindings already name a `database`, `db_index`, `bucket` or `index_prefix`.

| `requires` key | Created | Named | Login delivered to | Keys in that Secret |
|---|---|---|---|---|
| `database` (with `engines`) | A database and its own login (`DatabaseLogins`, ADR 0052) | `<slug>_<instance>` | `${requires.database.credentials_secret}` (`<name>-database`) | `DB_PASSWORD`, `DATABASE_URL` |
| `postgres`, `mysql`, `mariadb` (one engine, older packages) | The same | `<slug>_<instance>` | `${credentials_secret}` | `db-password` |
| `redis` | An index of its own and a login allowed on it only (`RedisLogins`, applied live) | `<slug>_<instance>` | `${requires.redis.credentials_secret}` (`<name>-redis`) | `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_URL` (index included) |
| `s3` | A bucket and a key allowed on it only (`StorageLogins`), never the Commons admin key | `<slug>-storage-<instance>` | `${requires.s3.credentials_secret}` (`<name>-storage`) | `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` |
| `search` | Not yet: a required one stops the install, an optional one is skipped | `<slug>_<instance>_` index prefix | | |

**Choosing a database engine.** `requires.database.engines` lists what the app supports, best first: one or more of `postgres`, `mysql`, `mariadb`, `sqlite`. Install uses the engine the caller binds (`bindings.database.engine`), else the first one the Commons offers. `sqlite` needs no Commons, so the app gets no database login and should keep its data on a volume. Manifests pick their variant with `when: requires.database.engine == 'mysql'`.

**Headless Chrome.** `requires.headless_chrome` gives the app the Commons Chrome for PDF rendering. Chrome's DevTools answers only requests addressed to an IP, so `${requires.headless_chrome.url}` is `http://<cluster IP>:9222`, with `host` and `port` beside it. Chrome has no logins; every app shares it.

**Shared Postgres roles.** Some apps' migrations grant to fixed role names (Windmill's `windmill_admin` and `windmill_user`). Declare them with `requires.database.roles` (needs `engines: [postgres]`): each is created without login when missing and granted to the app's own login. Names must start with `<slug>_`, and a role that can log in is never granted.

**Several buckets.** An app that needs more than one bucket lists them, and gets one key allowed on all of them:

```yaml
requires:
  s3:
    buckets:
      - storage
      - packages
      - { name: avatars, public: true }
```

- Each bucket is `<slug>-<name>-<instance>`, so two instances never share one. `${requires.s3.buckets.<name>}` gives its name; `${requires.s3.bucket}` is the first.
- Names are 1 to 20 lower-case letters, digits or dashes.
- `public: true` lets anyone read that bucket's objects, for direct file links. Listing and writing still need the key. It needs a SeaweedFS Commons; on Garage the install stops and says so.
- An app that lists no buckets gets one, `storage`, as before.
- On a Commons installed before this, the install stops and asks for `larakube plex:init`, which keeps existing data.

**`when:` guards** can read `requires.<key>.enabled`, `.engine` and `.source`. `cluster.has_<key>` says the same as `.enabled`, for older packages.

**Never put a password in a placeholder.** `${requires.<key>.url}` holds no password. An app that takes its address as an argument reads the Secret into an env var and uses `$(REDIS_URL)` in `args:`; Kubernetes expands it.

A required service the Commons doesn't offer stops the install with what to add; an optional one is skipped. On SeaweedFS, an app's **first** install restarts SeaweedFS once to load its new key (a few seconds without S3 for every app on that Commons); Garage grants keys live. Valkey's shared login stays on while any tenant still connects without its own. `app:remove` keeps all of it (ADR 0024).

External backing-service safety rules when `bindings.<service>.source == external`:
- `app:remove` **never** drops an external database, Redis, or S3 bucket (Commons tenants are only dropped when `source == commons`).
- `backup:run` respects external managed services (does not attempt to dump a retired Commons tenant).
- `secrets:wire` configures Commons dynamic/static rotation only when `source == commons`.

### `components`
Workloads owned by the app (used by `tool:pause`, `tool:resume`, `tool:list`, capacity checks, and logs):

- `name`: Deployment base stem (e.g. `photon` → `${name}`).
- `hidden`: boolean (default `false`).
- `auto_used`: boolean (default `false`).
- `resources`: `{ requests: { cpu, memory }, limits?: { cpu, memory } }`.

### `hosts`
Engine-generated Ingress definitions (supporting `--vpn-only`, `--proxied`, `--alias`, and `forward_auth`):

- `prefix`: default subdomain prefix (e.g. `Photon`).
- `port`: Service port (e.g. `5678`).
- `paths`: list of HTTP paths (default `[/]`). An entry can be `{path: /ws/, port: 3001}` to send that path to another Service port.
- `websocket`: boolean (default `false`).
- `promptable`: boolean (default `true`).

The first host is the one the app is installed on. A later host (a second web UI, such as an office suite beside a file server) can also take:

- `subdomain: true`: its name is `<prefix>.<first host>`, for example `office.drive.example.com`. The install reserves it for this instance even while it's switched off, so switching it on later can't collide. Without it, a later host shares the first host's name.
- `service: <component>`: its Ingress points at that component's Service (`<component>-<instance>`) instead of the first component's.
- `when: <condition>`: it gets an Ingress only while the condition holds, using the same conditions as manifests (for example `inputs.office`).

`${hosts.<prefix>}` gives each host's name in manifests, whether or not its Ingress exists.

Apps normally omit `manifests/ingress.yaml` because the engine generates the standard Traefik/K8s `Ingress` directly from `hosts:`.

**One host, one app.** Before creating anything, `app:install` checks every Ingress on the cluster. If any of the app's hosts (main, extra or alias) is served by another app, another instance or a project, the install stops and names who holds it. The same app and instance re-installing is not a clash. No package needs its own collision check.

### `env`
Static Layer 1 key/value environment entries written into the defaults ConfigMap (`${defaults_configmap}`), overridable by `${custom_env_configmap}` / `${custom_env_secret}` (Layer 2). Keep LaraKube-managed invariants (`URL`, `PORT`, DB/Redis/S3 connections, generated Secret refs, and wired `smtp`/`oidc` Secret refs) inline in the container's `env:` block (Layer 3), and never duplicate a `settings` or `env` key inline. Custom env key classification in Cloud and CLI follows ADR 0042.

Pods read their environment only when they start, so every pod template that mounts `${defaults_configmap}` gets a `larakube.app/defaults-checksum` annotation. When a new package version changes a default, the checksum changes and the pods restart.

### `wiring`
What `mail:wire`, `sso:wire` and `vpn:wire` (and their `:unwire`) need to wire a data app, the same commands built-in tools use. The command does the provider side (Zitadel client, mail sender, VPN middleware); this section says the app side:

- `smtp`: `{ mode: env | email_url, deployment, secret, static, vars }` (written cleanly to `${name}-smtp` Secret + rollout restart).
- `oidc`: `{ required, redirect_path, mode: oidc | forwardauth, deployment, secret, public_client, string_cast, extra_redirect_paths, post_logout_redirect_paths, vars, rbac_roles }`:
  - `required`: boolean (default `false`). When `true` (e.g. `outline`, which cannot boot without an identity provider), `app:install` provisions `${name}-oidc` *before* applying manifests.
  - `redirect_path`: required for OIDC apps (e.g. `/auth/oidc.callback`). Cloud, Desktop, and CLI compute `https://<host><redirect_path>` and show it with a copy action *before* external OIDC inputs so users can register the callback URL in Okta/Auth0/Keycloak first.
  - `public_client`: `true` for a browser app that signs in without a client secret (PKCE), such as oCIS's web app. Zitadel registers it as a public client and no secret is stored.
  - `extra_redirect_paths`: more redirect paths the provider must accept besides `redirect_path`, such as a page a browser app uses to renew its token silently.
  - `post_logout_redirect_paths`: where the provider may send people after signing out (e.g. `[/]`). An app that signs out through the provider needs these, or the provider refuses the sign-out.
  - `vars`: maps the values the provider gives to the app's env names: `client_id`, `client_secret`, `issuer`, `auth_url`, `token_url`, `userinfo_url`, `end_session_url`, `well_known` (the full discovery URL, for apps such as Documenso that take it) and `callback_url` (the full redirect URL).
  - `rbac_roles`: role key => label, each key starting with `<slug>-`. When an app declares roles, `sso:wire` gives each installed instance its own Zitadel project (named after the app's main Deployment) with the role check on, so **nobody can sign in until `sso:grant --tool=<slug> --role=<role> --email=<user>` gives them a role**. Without roles, every user in the Zitadel organisation can sign in. Declare a role for any app that holds private data or grants power (a vault, documents, a cluster dashboard). `sso:revoke` and `sso:org-grant` find these roles too, and the flattened `groups` claim carries them for apps that read it.
  - Provider sources supported by `app:install` and `sso:wire`:
    - `zitadel` (default when Zitadel is installed on the cluster): auto-registers the OIDC app via Zitadel's API.
    - `external` (Okta, Auth0, Keycloak, Authentik, Google Workspace, etc.): configured via `issuer_url` (auto-discovering `authorization_endpoint`, `token_endpoint`, `userinfo_endpoint`, and `end_session_endpoint` from `/.well-known/openid-configuration`, with optional explicit endpoint overrides) plus `client_id` and `client_secret`, supplied through `--inputs-file` or Cloud/Desktop forms. Runner Jobs mount `--inputs-file` from a short-lived Secret/`tmpfs`, never echo it in logs, and delete it on Job completion.
- `vpn`: `{ middleware_name: "${name}-vpn-only" }`. A VPN-only install renders this Middleware with the app, so the Ingress never points at a missing one; `vpn:wire` / `vpn:unwire` re-render the app with `vpn_only` switched, which is saved with its inputs.
- After `mail:wire` or `sso:wire`, every component in `components:` restarts, not only the primary one.
- `forward_auth`: boolean / ingress middleware configuration.

### `white_label`
Optional env keys updated when team/brand white-labeling is applied (`app_name_key`, `logo_url_key`).

### `admin`
Initial administrator bootstrap mode (`none | first_signup | env | init_container_cli`) and credential keys to read for `tool:show`.

### `health`
Startup readiness wait order (`workloads` list of `Job` or `Deployment` names in rollout wait order, optional pre-apply `delete_jobs` list for immutable Jobs, plus presence probe path/port).

### `backup`
Declarative per-app backup declaration (matching `cli/plans/active/backup-per-tool-declaration.md`):

- `volumes`: list of `{ component, claim, paths }`.
- `databases`: list of logical database keys from `requires`.
- `buckets`: list of logical bucket keys from `requires`.

### `access`
What `tool:show` and Cloud display after install (`url`, `username`, `password_secret: { name, key }`, `notes`).

### `files`
Folders people may manage on one of the app's volumes, by set name. LaraKube Cloud's app pages use them (for Supabase's Edge Functions, say), through `app:files:list`, `app:files:push` and `app:files:remove`.

```yaml
files:
  functions:
    component: functions        # whose Deployment holds the folder (default: the primary component)
    container: functions        # default: the component's name
    path: /home/deno/functions  # absolute, not /
    restart: functions          # restarted after each change (default: component)
    max_size_mb: 20             # default 20; app:files:push --max-size-mb= overrides it
    protected: [main]           # folders the app owns: never listed, replaced or deleted
    url: https://${host}/functions/v1/${folder}   # optional, shown next to each folder
```

- **Folder names** use letters, numbers, `-` and `_`.
- **A push replaces each folder whole**, so files deleted locally go on the server too.
- **A push takes** a local folder, a zip or tar archive (gzipped or not), or with `--url` and `--sha256` an https download that must match its checksum.
- **Archives are refused** if they hold links, absolute paths or `..`, or exceed the size limit. Downloads are cut off as soon as they pass it.

### `provides`
What an installed app offers other LaraKube CLI features. Three capabilities exist:

```yaml
provides:
  container_registry:          # a registry at the app's host
    username: larakube-registry
    password_secret:
      key: registry-password   # a key in the app's credentials Secret; must be a declared secret
  git_forge:                   # a git forge at the app's host
    api: forgejo               # its API dialect
  kubernetes_login: {}         # signs people in to the Kubernetes API with its Zitadel client
```

Deploys use `container_registry` to create the project's pull secret, and `cloud:configure` uses it for the CI login. Both look for the app at the environment's registry host, on the environment's cluster first and then on every other server the LaraKube CLI manages. `git:login` and `about` find forges through `git_forge`. `dashboard:trust` makes the k3s API server trust the Zitadel client of the one app that declares `kubernetes_login` (Headlamp), so the token it forwards carries the signed-in person's own permissions; the app's package binds its role, as a group, to what that role may do.

### `license`
Optional `{ name, url }` naming the app's own licence; `url` must be https. LaraKube Cloud shows it on the app card ("Free to use under …"). The CLI ignores it. Whether Cloud may charge for an app is not set here: apps whose licence forbids it are listed in Cloud's code (`AccessResolver::ALWAYS_FREE`), so no package edit can make them paid.

### `manifests`
Ordered list of YAML template files or strategic-merge fragments rendered by `ManifestRenderer`:

```yaml
manifests:
  - file: manifests/shared.yaml
  - file: manifests/sqlite-env.yaml
    patch: true
    when: inputs.db == 'sqlite'
  - file: manifests/postgres-env.yaml
    patch: true
    when: inputs.db != 'sqlite'
```

- `patch: true`: strategic-merge fragment merged onto an earlier resource matching `kind` + `metadata.name` (keyed by container `name` / `env` `name` / `volumeMounts` `mountPath`) so conditional variants never duplicate whole `Deployment` manifests.
- `manifests/ingress.yaml` is optional and usually omitted (the engine generates `Ingress` directly from `hosts:`).
- `when` expressions support ONLY an `inputs.<key>` or `cluster.<key>` operand, `!`, `==`, `!=`, and `&&` against a literal. No loops, includes, or arbitrary code.

### `exceptions` *(Official apps only)*
Explicit opt-in exemptions for otherwise forbidden manifest constructs (such as `ClusterRoleBinding` on `headlamp`), each with a `kind` and `reason`. **Community releases may never use `exceptions`.**

---

## 4. Allowed `${...}` Placeholders & Escaping

Only these placeholders are recognized by `ManifestRenderer`; any unknown placeholder fails `app:validate` and `app:install`:

- Identity & Cluster: `${app.slug}`, `${app.version}`, `${namespace}`, `${name}` (ADR 0021 stem `{component}[-{token}]-{instance}`), `${instance}`, `${host}`, `${hosts.<prefix>}`, `${plex.namespace}`
- Guest isolation (ADR 0047): `${namespace}` resolves automatically through `GuestSpace` when `--guest=<token>` is active, with zero template changes.
- Images: `${image:<name>}`
- Inputs & Defaults: `${input:<key>}`, `${defaults_configmap}`, `${custom_env_configmap}`, `${custom_env_secret}`
- Secrets: `${secret:<key>.name}` (or Secret resource name `${credentials_secret}` + key reference; secret *values* are NEVER interpolated into plain YAML Deployments or ConfigMaps)
- Labels & Storage: `${labels_yaml}`, `${volume:<key>.name}`, `${volume:<key>.size}`
- Requires: `${requires.<service>.host|port|database|user|password_secret_name|password_secret_key|ssl_mode|ssl_enabled|url|internal_url|public_url|bucket|db_index|region|credentials_secret|access_key_key|secret_key_key|engine|index_prefix}` (`credentials_secret` is the app's own login Secret for that service; `access_key_key` / `secret_key_key` name the S3 keys inside it)
- Wiring & Middleware: `${wiring.vpn.middleware}`, `${wiring.forward_auth.middleware}`, `${ingress.annotations_yaml}`
- Components: `${components.<name>.memory}`, `${components.<name>.cpu}`

All interpolated scalar values are YAML-escaped by `ManifestRenderer`.

**A literal `${`:** write `$${...}`. It renders as `${...}` and is not checked as a placeholder. It's for files shipped inside a ConfigMap that use the same syntax themselves: shell and envsubst variables, JavaScript template strings.

---

## 5. Validator Refusals (`AppSchema`)

`larakube app:validate` and `app:install` refuse any release that contains:

1. Container images without an immutable `@sha256:...` digest.
2. `hostPath` volumes, `hostNetwork: true`, `hostPID: true`, or `privileged: true`.
3. `ClusterRole` or `ClusterRoleBinding` (unless covered by an official `exceptions:` entry).
4. Any `metadata.namespace` other than `${namespace}`.
5. `Secret` resources carrying literal `data` / `stringData` values rather than `${secret:...}` / generated references.
6. Any Kubernetes `kind` outside the allow-list:
   `Deployment`, `StatefulSet`, `Service`, `Ingress`, `ConfigMap`, `Secret`, `PersistentVolumeClaim`, `Job`, `CronJob`, `ServiceAccount`, `Role`, `RoleBinding`, `NetworkPolicy`, `PodDisruptionBudget`, `HorizontalPodAutoscaler`.
7. Any primary app `Deployment` or `StatefulSet` missing `${custom_env_configmap}` and `${custom_env_secret}` in `envFrom` (ordered after `${defaults_configmap}` when defaults are declared).
8. Any key declared in `settings` or `env` (Layer 1 tunable defaults) also defined inline in `containers[].env:` (which would silently shadow Layer 2 user overrides in Kubernetes).
9. A `secrets:` entry with an unknown kind, a duplicate name, or a derived kind whose sources are missing, declared later, or of the wrong kind (an ES256 `jwt` or a `jwks` key that is not an `ec_keypair`).
10. A `files:` set naming an unknown component, a path that is not absolute (or is `/`), a size limit under 1, or an invalid folder name.
11. Hardcoded Plex cluster hostnames (`*.svc.cluster.local`) in manifests when `requires.<service>` is declared (must use `${requires.<service>.*}` so apps can rebind cleanly to external managed services such as AWS RDS with TLS).

---

## 6. Cluster-Local Registry, Safe Pruning & Local Authoring

When `app:install` succeeds, it writes a lean row (`slug`, `instance`, `host`, `version`, `namespace`, `source: data`, `spec_configmap: "${name}-app-spec"`) into `larakube-tools-registry` (`larakube-shared`), and stores the exact verified `app.yaml`, release signature metadata, inputs (excluding secret values), and applied resource refs in the per-instance ConfigMap `${name}-app-spec` inside `${namespace}` (keeping `larakube-tools-registry` well under Kubernetes' 1 MiB Secret limit).

`InstalledApp` reads from this cluster record so `tool:list`, `tool:show`, `tool:pause`, `tool:resume`, `tool:update`, `app:remove`, `tool:logs`, and `backup:run` continue working when Cloud is unreachable. On `app:update`, diffing old vs new applied resource refs automatically prunes removed stateless resources (`Deployment`, `StatefulSet`, `Service`, `Ingress`, `ConfigMap`, `Job`) while **hard-blocking** automatic pruning of `PersistentVolumeClaim` and `Secret`.

During local development before publishing or signing to Cloud, test releases directly with `larakube app:validate ./apps/<slug>` and `larakube app:install --path=./apps/<slug>`.

---

## 7. Complete Example: `photon`

`photon` is a fictional photo-gallery app, used here only to show every section working together. Names, labels, ConfigMaps, Secrets, PVCs, probes, resources, ports, and env vars follow the contract in sections 3 to 5.

### `apps/photon/app.yaml`

```yaml
schema: 1
name: Photon
slug: photon
version: 1.0.0
category: media
description: Photo gallery

images:
  photon:
    repository: example/photon
    tag: 1.4.0
    digest: sha256:0000000000000000000000000000000000000000000000000000000000000000 # resolved at publish

inputs:
  - key: db
    label: Database Engine
    description: Choose storage backend for the gallery index
    type: select
    required: true
    default: postgres
    options:
      postgres: PostgreSQL (Plex Commons)
      sqlite: SQLite (Embedded, lightweight, 0 extra DB RAM)
  - key: vpn_only
    label: Restrict ingress to NetBird VPN
    type: toggle
    default: false
  - key: proxied
    label: Mark Cloudflare DNS record as proxied
    type: toggle
    default: false

settings:
  - key: PHOTON_ALLOW_UPLOADS
    label: Allow uploads
    help: Lets signed-in users upload new photos.
    type: boolean
    default: "true"
  - key: PHOTON_THUMBNAIL_TIMEOUT
    label: Thumbnail time limit
    help: How long one thumbnail may take before Photon gives up on it.
    type: number
    default: "30"
    unit: seconds

env:
  PHOTON_ALLOW_UPLOADS: "true"
  PHOTON_THUMBNAIL_TIMEOUT: "30"

secrets:
  - name: session-key
    kind: random_string
    length: 32
    reuse_existing: true

requires:
  postgres:
    source: commons
    when: "inputs.db == 'postgres'"
    sqlite_alternative: true
    databases:
      - photon

components:
  - name: photon
    resources:
      requests:
        cpu: 100m
        memory: 256Mi
      limits:
        cpu: 500m
        memory: 512Mi

hosts:
  - prefix: photon
    port: 8080
    paths: ["/"]
    promptable: true

wiring:
  smtp:
    mode: env
    deployment: "${name}"
    secret: "${name}-smtp"
    static:
      PHOTON_MAIL_SECURE: "true"
    vars:
      host: PHOTON_SMTP_HOST
      port: PHOTON_SMTP_PORT
      user: PHOTON_SMTP_USER
      password: PHOTON_SMTP_PASS
      from: PHOTON_SMTP_SENDER
  vpn:
    middleware_name: "${name}-vpn-only"

admin:
  mode: first_signup

health:
  workloads:
    - "${name}"
  probe:
    type: tcp
    port: 8080

backup:
  volumes:
    - component: photon
      claim: "${volume:storage.name}"
      paths: ["/var/lib/photon"]
  databases:
    - photon

access:
  url: "https://${host}"
  notes: "Create the owner account on first visit."

manifests:
  - file: manifests/shared.yaml
```

### `apps/photon/manifests/shared.yaml`

```yaml
apiVersion: v1
kind: ConfigMap
metadata:
  name: ${defaults_configmap}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
data:
  PHOTON_ALLOW_UPLOADS: "${env.PHOTON_ALLOW_UPLOADS}"
  PHOTON_THUMBNAIL_TIMEOUT: "${env.PHOTON_THUMBNAIL_TIMEOUT}"
---
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: ${volume:storage.name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: ${volume:storage.size}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    app: ${name}
    ${labels_yaml}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: ${name}
  template:
    metadata:
      labels:
        app: ${name}
        ${labels_yaml}
    spec:
      containers:
        - name: photon
          image: ${image:photon}
          envFrom:
            - configMapRef:
                name: ${defaults_configmap}
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: PHOTON_SESSION_KEY
              valueFrom:
                secretKeyRef:
                  name: ${credentials_secret}
                  key: session-key
            - name: PHOTON_HOST
              value: ${host}
          ports:
            - containerPort: 8080
              name: http
          resources:
            requests:
              cpu: 100m
              memory: 256Mi
            limits:
              cpu: 500m
              memory: 512Mi
          readinessProbe:
            tcpSocket:
              port: 8080
            initialDelaySeconds: 5
            periodSeconds: 5
          livenessProbe:
            tcpSocket:
              port: 8080
            initialDelaySeconds: 15
            periodSeconds: 10
          volumeMounts:
            - name: storage
              mountPath: /var/lib/photon
      volumes:
        - name: storage
          persistentVolumeClaim:
            claimName: ${volume:storage.name}
---
apiVersion: v1
kind: Service
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
spec:
  selector:
    app: ${name}
  ports:
    - protocol: TCP
      port: 8080
      targetPort: 8080
  type: ClusterIP
```

The engine generates the `Ingress` from `hosts:`, so this app ships no `manifests/ingress.yaml`.
