# Feature Plan: Update Documentation & Pro Feature Indicators

This active plan details the required updates for the Docusaurus-powered LaraKube documentation suite to reflect the new CLI command consolidation, CI platform/registry decoupling, SSL SAN mappings, and the runtime licensing limits for Pro (Paid) commands.

---

## 1. Objective

Provide clear, up-to-date documentation on the website for the `v1.0.0` CLI features and structure, ensuring users understand:
- How to pair any CI platform (GitHub, GitLab) with any registry (GHCR, GitLab Registry, Gitea Registry, Docker Hub).
- The unified `cloud:configure` syntax and its flags.
- Discovered routes and SSL SAN structures (e.g. Uptime Kuma local `status.dev.test` TLS setup).
- Which commands are **Pro/Paid** features requiring account linking / entitlement checks (Vaultwarden, Infisical, GlitchTip, NetBird, Uptime Kuma, Gitea forge, and `cloud:create`).

---

## 2. Documenting the Pro/Paid Feature Paywall

LaraKube CLI is open-source (MIT), but runtime commands for premium ecosystem and companion services are gated via license/entitlement checks against LaraKube Cloud. The docs must clearly identify these via UI badges, sidebar tags, or a dedicated pricing page.

### 💰 Paywalled (Pro) CLI Commands:
- `cloud:create` (VPS provisioning and automated remote context setup)
- `uptime:init` (Uptime Kuma companion setup and discovery)
- `password:init` (Vaultwarden self-hosted password/secrets manager)
- `secrets:init` (Infisical enterprise secret management engine)
- `errors:init` (GlitchTip error monitoring dashboard)
- `vpn:init` (NetBird mesh VPN integration)
- `git:init` (Self-hosted Gitea forge orchestration)

---

## 3. Proposed Documentation Updates

### 📂 Target Files

The Docusaurus content lives inside the [docs/docs](file:///Users/jsluchavez/Codes/Ideas/laravel-k8s/docs/docs) folder. The proposed structure updates are divided into three components:

#### 📝 [MODIFY] [cloud-hosting.md](file:///Users/jsluchavez/Codes/Ideas/laravel-k8s/docs/docs/cloud/cloud-hosting.md) (or similar Cloud configuration guides)
- Document the unified `cloud:configure` syntax:
  ```bash
  larakube cloud:configure {environment} [options]
  ```
- Document the orthogonal configuration options:
  - `--platform=github|gitlab` (CI platform target)
  - `--registry=ghcr|dockerhub|gitlab|gitea` (Container image target)
  - `--only=registry|ci|hosts` (Surgical step targeting)
- Document the new GHA/GitLab environment secrets that need to be uploaded:
  - `[ENV]_REGISTRY_USERNAME` / `[ENV]_REGISTRY_PASSWORD`
  - `[ENV]_ENV_FILE_BASE64`
  - `[ENV]_KUBECONFIG`

#### 📝 [NEW] [pricing-licensing.md](file:///Users/jsluchavez/Codes/Ideas/laravel-k8s/docs/docs/pricing-licensing.md)
- Detail the licensing model (MIT base engine + paid Pro companion commands).
- Explain the `larakube cloud:login` account-linking process (Passport-powered Device Authorization Flow).
- Explain the **fail-open** behavior (if LaraKube Cloud is down, the commands still execute, logging attempts offline).

#### 📝 [NEW] Companion Guides (inside `docs/docs/companions/`)
For each self-hosted companion container, provide a guide with configuration tips and a **Pro Badge**:
- **Uptime Kuma (`uptime:init`)**: Discovered route mapping, webhook alert targets, and local browser TLS exception guide (`status.dev.test`).
- **Vaultwarden (`password:init`)**: Persistent volume mapping, reverse proxy routing (`vault.dev.test`).
- **Infisical (`secrets:init`)**: Syncing cluster-wide environment variables to deployment targets (`secrets.dev.test`).
- **GlitchTip (`errors:init`)**: Reverb/websocket connection logging and exception captures (`errors.dev.test`).
- **NetBird VPN (`vpn.dev.test`)**: Private cluster VPC orchestration.

---

## 4. Verification Plan

### Manual Verification
- Run the Docusaurus development server to verify styling and layout of Docusaurus badges/links:
  ```bash
  cd docs && npm run start
  ```
- Verify that every Pro command page renders the "LaraKube Pro" banner or tag.
