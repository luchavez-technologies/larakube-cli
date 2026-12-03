# LaraKube CLI Context (GEMINI.md)

This file provides the definitive technical and architectural standards for the LaraKube CLI.

## 🚀 Core Engine: `orchestrateProjectScaffolding`
Located in `GeneratesProjectInfrastructure.php`, this engine coordinates:
-   **Blueprint Resilience**: Automatically backs up `.larakube.json` to a cluster Secret (`larakube-blueprint`). The `heal` command can restore this DNA if the local file is lost.
-   **Architecture-by-Flag**: Supports surgical CLI flags (`--frankenphp`, `--mysql`, `--meilisearch`, `--reverb`) to bypass the wizard.
-   **Server Variations**: Dynamically maps ports and schemes based on the server choice (FrankenPHP: 8080/http, Nginx/Apache: 8443/https).
-   **Stability Guards**: Databases use `strategy: type: Recreate` to prevent volume corruption during updates.

## 🤖 AI-Native Orchestration
LaraKube is designed for the age of AI agents:
1.  **MCP Integration**: Auto-scaffolds configurations for Gemini, Claude, and Cursor.
2.  **Discovery**: AI tools use the `InteractsWithLaraKubeCli` trait to learn flags in real-time via `larakube help`.

## 🛠 Technical Standards

### 🔄 Development Workflow
Whenever you modify the LaraKube CLI codebase, you **must** proactively run formatters, linters, and tests to ensure code consistency. Requires PHP 8.5+ installed locally.

```bash
composer format    # Runs rector process && pint
composer analyse   # Runs phpstan analyse with memory limit
composer test      # Runs pest --parallel (MANDATORY: Run FULL suite after targeted tests!)
```

**CRITICAL MANDATORY RULE: ALWAYS RUN THE FULL TEST SUITE (`composer test` / `pest --parallel`)**
Running targeted tests (e.g. `pest tests/Feature/SpecificTest.php`) during active development is fine for fast iteration, but AI agents are STRICTLY FORBIDDEN from declaring work complete, stating code is ready, or instructing the user to run `./build` until they have executed the ENTIRE test suite (`composer test` or `pest --parallel`) and confirmed that ALL tests (3,500+) pass with 0 failures. Changes to enums, catalogs, shared traits, or configurations routinely break distant matrix tests. ALWAYS run the whole test suite after targeted tests.

**CRITICAL RULE FOR AI AGENTS**: You are STRICTLY FORBIDDEN from running the `./build` command. When a build is required to update the global binary, you must tell the user to run `./build` and wait for them to do it.

### 🎨 CLI Interactivity & Flag Safety Standard
- **No Silent Defaulting**: Parameters requiring operator decision (like `--admin-email`) MUST use `RequiresFlagsWhenNonInteractive::flagOrPrompt()`. In non-interactive environments without the flag, the command MUST throw `MissingFlagException` rather than guessing a default.

### 🔁 Idempotency & Safety Standard
- **Mandatory Idempotency**: Users are expected to commit mistakes and re-run commands when retrying, troubleshooting, or automating. EVERY CLI command (`*:init`, `*:wire`, `*:add`) MUST be strictly **idempotent**.
- **Credentials & State**: Initializers MUST read existing credentials (admin passwords, database keys, secrets) from the cluster or OpenBao before falling back to generating new random values. Re-runs MUST NEVER wipe databases or break existing connection state.
### 🔐 OpenBao Secrets Prioritization Standard
- **OpenBao-First Credentials**: Whenever creating, provisioning, or wiring secrets (admin passwords, tokens, PATs, database credentials, or SMTP secrets), commands MUST prioritize pushing them to OpenBao via `pushClusterSecret()` if OpenBao is bootstrapped on the cluster (`isOpenBaoBootstrapped()`).

### 🌐 Networking & Ingress
-   **Local Domains**: Standardized on **`.dev.test`**.
-   **Traefik v3**: Dedicated `traefik:*` suite for managing the cluster-wide networking stack.
-   **Wildcard SSL**: Automated provisioning of LaraKube Local CA certificates via `larakube trust`.
-   **Host Mapping**: `InteractsWithHosts` prioritizes `127.0.0.1` for Mac/Windows and LoadBalancer IPs for Linux.

### 🐘 PHP & Base Image
-   **ServerSideUp Base**: Standardized on `serversideup/php` images.
-   **Default Extensions**: The following extensions are **already bundled** in the base image. **Never** request these via `RequiresPhpExtensions` to keep Docker builds fast:
    -   `ctype`, `curl`, `dom`, `fileinfo`, `filter`, `hash`, `mbstring`, `mysqli`, `opcache`, `openssl`, `pcntl`, `pcre`, `pdo_mysql`, `pdo_pgsql`, `redis`, `session`, `tokenizer`, `xml`, `zip`.
-   **Surgical Extensions**: Only request non-standard extensions (e.g., `gd`, `intl`, `mongodb`, `exif`) within architectural Enums.

### 📦 PHAR & Binary Standards
-   **Binary Context**: Always assume LaraKube commands are running from a compiled PHAR binary.
-   **Temporary Bridge Files**: External system tools (e.g., `openssl`, `kubectl`, `security`, `certutil`) **cannot** access files inside the PHAR (paths starting with `phar://`).
-   **The Pattern**: If a bundled resource (like a certificate or manifest template) must be processed by an external tool:
    1.  Copy the resource from its `base_path()` to a temporary location using `sys_get_temp_dir()`.
    2.  Pass the temporary path to the system tool.
    3.  Clean up (`unlink`) the temporary file after the action is complete.

### 📦 Standalone Binary Architecture
- **Embedded Runtime**: LaraKube CLI is distributed as a standalone binary with its own **embedded PHP runtime** used for its own logic.
- **Pod Proxying**: Commands like `larakube php`, `larakube art`, and `larakube composer` act as **proxies**. They do NOT run the command locally. Instead, they identify the correct pod in the project's Kubernetes namespace (e.g., `laravel-web`) and execute the command there via `kubectl exec`.
- **Environment Context**: The CLI determines the target namespace and pod based on the `.larakube.json` file in the current working directory.

### 📋 Plan Artifact Location Standard (Mandatory Audit Trail)
- **Plans live in the repo they are about**: Whenever creating, writing, or updating an architectural or implementation plan (e.g. via `/plan` or tool artifacts), AI agents MUST save it in that repo's `plans/active/<plan-name>.md`: `cloud/plans/active/` for LaraKube Cloud (the web app), `desktop/plans/active/` for LaraKube Desktop, `cli/plans/active/` for the LaraKube CLI, `runner/plans/active/` for the runner.
- **Plans spanning repos**: Save the plan in the repo that does most of the work, and add a one-line pointer to it in the other repos' plans folders.
- **Zero Scattered Plans**: Never save plan markdown files outside a repo's `plans/` folder (no workspace root, no scratch folders, no home directory).

### 📦 Development Tooling
-   **Standalone**: Distributed as a Mach-O/Linux binary with embedded PHP runtime.
-   **K3s Bridge**: Automated image sideloading via `k3s ctr images import` for local builds.
-   **Total Cleanup**: `larakube uninstall` performs a synchronized wipe of manifests, cluster resources, and Docker images.
-   **Host PHP**: Local development runs directly on a PHP 8.5 install — see CONTRIBUTING.md.

### 🏷️ Conventional Commits & SemVer Standards (ADR 0025)
All commit messages MUST follow Conventional Commits: `<type>(<scope>): <summary in imperative mood>`.
- `feat(...)`: User-facing CLI command, flag, or capability. (Bumps **Minor** in pre-v1 `0.y.z`).
- `fix(...)`: Bug fix in CLI command, manifest generation, or runtime wiring. (Bumps **Patch** in pre-v1).
- `perf(...)`: Runtime or CLI execution performance optimization. (Bumps **Patch** in pre-v1).
- `refactor(...)`: Internal code restructure without public API or behavioral change. (No release).
- `test(...)`: Adding, updating, or fixing tests. (No release).
- `docs(...)`: Updating ADRs, plans, or documentation. (No release).
- `chore(...)` / `ci(...)`: Workflow files, build tooling, dependency updates. (No release).

Rules for Breaking Changes & Versioning:
- **Breaking Changes**: ONLY if deleting/renaming a command or flag, breaking `.larakube.json` schema, or invalidating active workloads. Syntax: `feat!:` or footer `BREAKING CHANGE: ...`.
- **Pre-v1 (`0.y.z`)**: Breaking changes bump **Minor** (`0.34.0` ➔ `0.35.0`).
- **Strict v1.0.0 Rule**: AI agents MUST NEVER bump to `v1.0.0` automatically. Graduating to `v1.0.0` requires explicit instruction from the user via `Release-As: 1.0.0` footer or a manual git tag.

