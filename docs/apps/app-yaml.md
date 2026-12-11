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
| `name` | `string` | Yes | Human display name (e.g. `n8n`). |
| `slug` | `string` | Yes | Lowercase URL/registry key (`[a-z0-9-]+`), matching directory name. |
| `version` | `string` | Yes | SemVer release version (ADR 0046, e.g. `1.0.0`). |
| `category` | `string` | Yes | Store/catalog category (`automation`, `data`, `analytics`, `security`, etc.). |
| `icon` | `string` | No | Icon key or emoji matching catalog conventions. |
| `description` | `string` | Yes | Plain-language summary shown in Cloud and `tool:catalog`. |
| `multi_instance_group` | `string\|null` | No | Optional collision group (e.g. `data` so `pocketbase`, `directus`, `wordpress` do not collide on host/instance). |
| `breaking` | `boolean` | No | Marks major/breaking upgrades (default `false`) so Cloud/CLI prompts for or runs a pre-upgrade backup. |
| `upgrade_notes` | `string\|null` | No | Operator warning shown before applying an upgrade (e.g. n8n 2.x → 3.0 setting changes). |

---

## 3. Section Reference

### `images`
Map of logical image keys to digest-pinned container references:

```yaml
images:
  n8n:
    repository: n8nio/n8n
    tag: 2.47.7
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

### `settings`
Runtime configuration keys stored in a ConfigMap (`${name}-defaults`) that operators can inspect/adjust post-install (`tool:env`):

```yaml
settings:
  - key: N8N_UNVERIFIED_PACKAGES_ENABLED
    label: Allow unverified community nodes
    help: Lets n8n install and load community nodes n8n has not reviewed.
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
- `kind`: `password | hex | base64 | rsa | uuid | argon2id | pkcs12 | random_string`.
- `length`: byte/char length (applicable to string/random/hex/base64 kinds).
- `hash_of`: source key when `kind: argon2id`.
- `reuse_existing`: boolean, defaults to `true` (never regenerates existing keys on re-run/adopt).

### `requires`
Cluster backing services provisioned before applying manifests:

- `postgres`, `mysql` (MariaDB), `redis`, `s3`, `headless_chrome`:
  - `required`: boolean or conditional `when` expression (e.g. `inputs.db == 'postgres'`).
  - `min_version`: optional minimum constraint.
  - `source`: `commons | own | external` (default `commons`; per-instance active `bindings.<service>` stored in `${name}-app-spec` allow transitioning an existing install from Plex Commons to external managed services like AWS RDS, ElastiCache, or R2/S3 via `app:update` with zero manifest changes).
  - `sqlite_alternative`: boolean when `--db=sqlite` / `--no-plex` bypasses Commons DB.
  - `roles`: optional post-create PostgreSQL roles/grants (for `windmill`).
  - `buckets`: single string or map `{ public: ..., private: ... }` for S3 multi-bucket apps.
  - `optional`: boolean (provision only if Commons provides the capability, e.g. `yopass` S3).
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

**`when:` guards** can read `requires.<key>.enabled`, `.engine` and `.source`. `cluster.has_<key>` says the same as `.enabled`, for older packages.

**Never put a password in a placeholder.** `${requires.<key>.url}` holds no password. An app that takes its address as an argument reads the Secret into an env var and uses `$(REDIS_URL)` in `args:`; Kubernetes expands it.

A required service the Commons doesn't offer stops the install with what to add; an optional one is skipped. On SeaweedFS, an app's **first** install restarts SeaweedFS once to load its new key (a few seconds without S3 for every app on that Commons); Garage grants keys live. Valkey's shared login stays on while any tenant still connects without its own. `app:remove` keeps all of it (ADR 0024).

External backing-service safety rules when `bindings.<service>.source == external`:
- `app:remove` **never** drops an external database, Redis, or S3 bucket (Commons tenants are only dropped when `source == commons`).
- `backup:run` respects external managed services (does not attempt to dump a retired Commons tenant).
- `secrets:wire` configures Commons dynamic/static rotation only when `source == commons`.

### `components`
Workloads owned by the app (used by `tool:pause`, `tool:resume`, `tool:list`, capacity checks, and logs):

- `name`: Deployment base stem (e.g. `n8n` → `${name}`).
- `hidden`: boolean (default `false`).
- `auto_used`: boolean (default `false`).
- `resources`: `{ requests: { cpu, memory }, limits?: { cpu, memory } }`.

### `hosts`
Engine-generated Ingress definitions (supporting `--vpn-only`, `--proxied`, `--alias`, and `forward_auth`):

- `prefix`: default subdomain prefix (e.g. `n8n`).
- `port`: Service port (e.g. `5678`).
- `paths`: list of HTTP paths (default `[/]`).
- `websocket`: boolean (default `false`).
- `promptable`: boolean (default `true`).

Apps normally omit `manifests/ingress.yaml` because the engine generates the standard Traefik/K8s `Ingress` directly from `hosts:`.

### `env`
Static Layer 1 key/value environment entries written into the defaults ConfigMap (`${defaults_configmap}`), overridable by `${custom_env_configmap}` / `${custom_env_secret}` (Layer 2). Keep LaraKube-managed invariants (`URL`, `PORT`, DB/Redis/S3 connections, generated Secret refs, and wired `smtp`/`oidc` Secret refs) inline in the container's `env:` block (Layer 3), and never duplicate a `settings` or `env` key inline. Custom env key classification in Cloud and CLI follows ADR 0042.

### `wiring`
Standardizes `app:wire` / `mail:wire` / `sso:wire` / `vpn:wire`:

- `smtp`: `{ mode: env | email_url, deployment, secret, static, vars }` (written cleanly to `${name}-smtp` Secret + rollout restart).
- `oidc`: `{ required, redirect_path, mode: oidc | forwardauth, deployment, secret, public_client, string_cast, post_logout_redirect_uris, vars, rbac_roles }`:
  - `required`: boolean (default `false`). When `true` (e.g. `outline`, which cannot boot without an identity provider), `app:install` provisions `${name}-oidc` *before* applying manifests.
  - `redirect_path`: required for OIDC apps (e.g. `/auth/oidc.callback`). Cloud, Desktop, and CLI compute `https://<host><redirect_path>` and show it with a copy action *before* external OIDC inputs so users can register the callback URL in Okta/Auth0/Keycloak first.
  - Provider sources supported by `app:install` and `sso:wire`:
    - `zitadel` (default when Zitadel is installed on the cluster): auto-registers the OIDC app via Zitadel's API.
    - `external` (Okta, Auth0, Keycloak, Authentik, Google Workspace, etc.): configured via `issuer_url` (auto-discovering `authorization_endpoint`, `token_endpoint`, `userinfo_endpoint`, and `end_session_endpoint` from `/.well-known/openid-configuration`, with optional explicit endpoint overrides) plus `client_id` and `client_secret`, supplied through `--inputs-file` or Cloud/Desktop forms. Runner Jobs mount `--inputs-file` from a short-lived Secret/`tmpfs`, never echo it in logs, and delete it on Job completion.
- `vpn`: `{ middleware_name: "${name}-vpn-only" }`.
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
9. Hardcoded Plex cluster hostnames (`*.svc.cluster.local`) in manifests when `requires.<service>` is declared (must use `${requires.<service>.*}` so apps can rebind cleanly to external managed services such as AWS RDS with TLS).

---

## 6. Cluster-Local Registry, Safe Pruning & Local Authoring

When `app:install` succeeds, it writes a lean row (`slug`, `instance`, `host`, `version`, `namespace`, `source: data`, `spec_configmap: "${name}-app-spec"`) into `larakube-tools-registry` (`larakube-shared`), and stores the exact verified `app.yaml`, release signature metadata, inputs (excluding secret values), and applied resource refs in the per-instance ConfigMap `${name}-app-spec` inside `${namespace}` (keeping `larakube-tools-registry` well under Kubernetes' 1 MiB Secret limit).

`InstalledApp` reads from this cluster record so `tool:list`, `tool:show`, `tool:pause`, `tool:resume`, `tool:update`, `app:remove`, `tool:logs`, and `backup:run` continue working when Cloud is unreachable. On `app:update`, diffing old vs new applied resource refs automatically prunes removed stateless resources (`Deployment`, `StatefulSet`, `Service`, `Ingress`, `ConfigMap`, `Job`) while **hard-blocking** automatic pruning of `PersistentVolumeClaim` and `Secret`.

During local development before publishing or signing to Cloud, test releases directly with `larakube app:validate ./apps/<slug>` and `larakube app:install --path=./apps/<slug>`.

---

## 7. Complete Example: `n8n`

Rendered names, labels, ConfigMaps, Secrets, PVCs, probes, resources, ports, and env vars below match `App\Tools\N8n` and `resources/views/k8s/n8n/*.blade.php` verbatim for zero-drift live adoption.

### `apps/n8n/app.yaml`

```yaml
schema: 1
name: n8n
slug: n8n
version: 1.0.0
category: automation
icon: "\u26A1"
description: Workflow Automation

images:
  n8n:
    repository: n8nio/n8n
    tag: 2.47.7
    digest: sha256:0000000000000000000000000000000000000000000000000000000000000000 # resolved at publish
  runners:
    repository: docker.io/n8nio/runners
    tag: 2.47.7
    digest: sha256:0000000000000000000000000000000000000000000000000000000000000000 # resolved at publish

inputs:
  - key: db
    label: Database Engine
    description: Choose storage backend for n8n workflows and executions
    type: select
    required: true
    default: postgres
    options:
      postgres: PostgreSQL (Plex Commons)
      sqlite: SQLite (Embedded, lightweight, 0 extra DB RAM)
  - key: no_plex
    label: Bypass Plex Commons and use local SQLite storage
    type: toggle
    default: false
    saves_memory_mb: 256
    hidden: true
  - key: vpn_only
    label: Restrict ingress to NetBird VPN
    type: toggle
    default: false
  - key: proxied
    label: Mark Cloudflare DNS record as proxied
    type: toggle
    default: false

settings:
  - key: N8N_UNVERIFIED_PACKAGES_ENABLED
    label: Allow unverified community nodes
    help: Lets n8n install and load community nodes n8n has not reviewed. n8n 3.0 turns this off by default; nodes already installed stop loading when it is off.
    type: boolean
    default: "true"
  - key: N8N_RUNNERS_TASK_TIMEOUT
    label: Code node time limit
    help: How long one Code node may run before n8n stops it. n8n 3.0 lowers the default to 60 seconds.
    type: number
    default: "300"
    unit: seconds

env:
  N8N_UNVERIFIED_PACKAGES_ENABLED: "true"
  N8N_RUNNERS_TASK_TIMEOUT: "300"
  N8N_COMPRESSION_NODE_MAX_DECOMPRESSED_SIZE_BYTES: "268435456"
  N8N_COMPRESSION_NODE_MAX_ZIP_ENTRIES: "1000"

secrets:
  - name: encryption-key
    kind: random_string
    length: 32
    reuse_existing: true
  - name: db-password
    kind: password
    length: 24
    reuse_existing: true
  - name: runners-auth-token
    kind: random_string
    length: 48
    reuse_existing: true

requires:
  postgres:
    source: commons
    when: "inputs.db == 'postgres' && !inputs.no_plex"
    sqlite_alternative: true
    databases:
      - n8n

components:
  - name: n8n
    resources:
      requests:
        cpu: 100m
        memory: 512Mi
      limits:
        cpu: 1000m
        memory: 1Gi

hosts:
  - prefix: n8n
    port: 5678
    paths: ["/"]
    promptable: true

wiring:
  smtp:
    mode: env
    deployment: "${name}"
    secret: "${name}-smtp"
    static:
      N8N_EMAIL_MODE: smtp
      N8N_SMTP_SSL: "true"
      N8N_SMTP_STARTTLS: "false"
    vars:
      host: N8N_SMTP_HOST
      port: N8N_SMTP_PORT
      user: N8N_SMTP_USER
      password: N8N_SMTP_PASS
      from: N8N_SMTP_SENDER
  vpn:
    middleware_name: "${name}-vpn-only"

admin:
  mode: first_signup

health:
  workloads:
    - "${name}"
  probe:
    type: tcp
    port: 5678

backup:
  volumes:
    - component: n8n
      claim: "${volume:storage.name}"
      paths: ["/home/node/.n8n"]
  databases:
    - n8n

access:
  url: "https://${host}"
  notes: "Create the owner account on first visit — n8n has no seeded admin."

manifests:
  - file: manifests/shared.yaml
  - file: manifests/ingress.yaml
```

### `apps/n8n/manifests/shared.yaml`

```yaml
apiVersion: v1
kind: ConfigMap
metadata:
  name: ${defaults_configmap}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
data:
  N8N_UNVERIFIED_PACKAGES_ENABLED: "${env.N8N_UNVERIFIED_PACKAGES_ENABLED}"
  N8N_RUNNERS_TASK_TIMEOUT: "${env.N8N_RUNNERS_TASK_TIMEOUT}"
  N8N_COMPRESSION_NODE_MAX_DECOMPRESSED_SIZE_BYTES: "${env.N8N_COMPRESSION_NODE_MAX_DECOMPRESSED_SIZE_BYTES}"
  N8N_COMPRESSION_NODE_MAX_ZIP_ENTRIES: "${env.N8N_COMPRESSION_NODE_MAX_ZIP_ENTRIES}"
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
    ${deployment_storage_label_yaml}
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
      securityContext:
        fsGroup: 1000
      containers:
        - name: n8n
          image: ${image:n8n}
          envFrom:
            - configMapRef:
                name: ${defaults_configmap}
            - configMapRef:
                name: ${custom_env_configmap}
            - secretRef:
                name: ${custom_env_secret}
          env:
            - name: N8N_ENCRYPTION_KEY
              valueFrom:
                secretKeyRef:
                  name: ${credentials_secret}
                  key: encryption-key
            - name: N8N_HOST
              value: ${host}
            - name: N8N_PROTOCOL
              value: https
            - name: N8N_WEBHOOK_URL
              value: https://${host}/
            - name: N8N_EDITOR_BASE_URL
              value: https://${host}/
            - name: N8N_RUNNERS_MODE
              value: external
            - name: N8N_RUNNERS_AUTH_TOKEN
              valueFrom:
                secretKeyRef:
                  name: ${credentials_secret}
                  key: runners-auth-token
            ${db_env_yaml}
          ports:
            - containerPort: 5678
              name: http
          resources:
            requests:
              cpu: 100m
              memory: 512Mi
            limits:
              cpu: 1000m
              memory: 1Gi
          startupProbe:
            tcpSocket:
              port: 5678
            periodSeconds: 10
            timeoutSeconds: 5
            failureThreshold: 30
          readinessProbe:
            tcpSocket:
              port: 5678
            initialDelaySeconds: 10
            periodSeconds: 5
          livenessProbe:
            tcpSocket:
              port: 5678
            initialDelaySeconds: 15
            periodSeconds: 10
          volumeMounts:
            - name: storage
              mountPath: /home/node/.n8n
        - name: runners
          image: ${image:runners}
          env:
            - name: N8N_RUNNERS_TASK_BROKER_URI
              value: http://127.0.0.1:5679
            - name: N8N_RUNNERS_AUTH_TOKEN
              valueFrom:
                secretKeyRef:
                  name: ${credentials_secret}
                  key: runners-auth-token
          resources:
            requests:
              cpu: 50m
              memory: 128Mi
            limits:
              cpu: 1000m
              memory: 1Gi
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
      port: 5678
      targetPort: 5678
  type: ClusterIP
```

### `apps/n8n/manifests/ingress.yaml`

```yaml
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: ${name}
  namespace: ${namespace}
  labels:
    ${labels_yaml}
  annotations:
    ${ingress.annotations_yaml}
spec:
  rules:
    - host: ${host}
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: ${name}
                port:
                  number: 5678
  tls:
    - hosts:
        - ${host}
```
