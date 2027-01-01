# Architecture Decision Records

Short, durable records of *why* the LaraKube CLI works the way it does — the
decisions and trade-offs that aren't obvious from the code alone. Each ADR is
self-contained: read it without needing the conversation that produced it.

These live in the repo (not in anyone's local notes) so contributors share the
same context, and so the knowledge-graph tooling indexes them.

## Format

One decision per file, `NNNN-kebab-title.md`, with **Status / Context / Decision /
Consequences**. Statuses: `Accepted`, `Superseded by NNNN`, `Proposed`.

## Index

| # | Decision | Status |
|---|----------|--------|
| [0001](0001-mail-sso-shelved.md) | Mail (Stalwart/Bulwark) stays on passwords — full-OIDC SSO shelved | Accepted |
| [0002](0002-mail-credential-model.md) | Mail server credentials: API-key daily driver, recovery break-glass, k8s-only | Accepted |
| [0003](0003-dkim-rsa-only.md) | DKIM is RSA-only | Accepted |
| [0004](0004-stalwart-oidc-two-roles.md) | Stalwart's two OIDC roles (provider vs directory) — reference | Accepted |
| [0005](0005-environment-names-are-dynamic.md) | Environment names are dynamic; only `local` is reserved | Accepted |
| [0006](0006-centralized-forwardauth-sso.md) | Centralized OAuth2-Proxy (ForwardAuth) for tools with no free native OIDC | Accepted |
| [0007](0007-environment-context-resolution.md) | Environment → kube-context resolution is a single contract | Accepted |
| [0008](0008-rbac-claim-flattening.md) | Role-gated SSO via a claim-flattening Zitadel Action | Accepted |
| [0009](0009-shared-livekit-and-per-consumer-keys.md) | Shared LiveKit instance with per-consumer API keys | Accepted |
| [0010](0010-backup-strategy.md) | Standardized backup and restore strategy | Accepted |
| [0011](0011-dynamic-local-tld-resolution.md) | Local TLD is dynamic; hardcoding `.dev.test` is forbidden | Accepted |
| [0012](0012-cluster-tool-registry-redesign.md) | Cluster tool registry: flat list, host-as-identity, no `--instance=` | Accepted |
| [0013](0013-design-init-idempotent-flags.md) | Tool `:init`/`:wire` reconcile feature flags from truth, never union with history | Superseded by 0048 |
| [0014](0014-cluster-tools-vs-project-apps-deploy-path.md) | Cluster Tools (`:init`/`:wire`) deploy by direct `kubectl apply`; project apps (`new`/`cloud:deploy`) go through CI/CD | Accepted |
| [0015](0015-commons-storage-driver-is-runtime-resolved.md) | A tool's Commons S3 backend is resolved at runtime from `plex-commons`, never hardcoded to a specific `StorageDriver` | Accepted |
| [0016](0016-openbao-auto-unseal-everywhere.md) | OpenBao auto-unseals in every environment, not just `local` | Accepted |
| [0017](0017-db-password-defers-to-openbao-static-role.md) | `{tool}:init` defers to OpenBao's static-role password before calling `allocateDatabase()`, never after only | Accepted |
| [0018](0018-wire-commands-never-literal-env.md) | `:wire` commands deliver env changes via Secret + rollout restart, never a literal `kubectl set env` value | Accepted |
| [0019](0019-test-fidelity-conventions.md) | Tests must faithfully reproduce production behavior: no unfaked I/O, no unstubbed prompts, no ad-hoc temp dirs | Accepted |
| [0020](0020-saloonphp-for-new-api-integrations.md) | New external API integrations use SaloonPHP, not the `Http` facade | Accepted |
| [0021](0021-cluster-tool-resource-naming.md) | Every cluster-tool resource is named `{category}-{component}-{instance}` | Accepted |
| [0022](0022-environment-names-are-project-relative.md) | An environment name is project-relative; the cluster it means is recorded per project | Accepted |
| [0023](0023-cluster-tool-volume-sizing-and-growth.md) | A volume's size is a request; growth requires an expandable StorageClass | Accepted |
| [0024](0024-tool-remove-is-safe-by-default.md) | `*:remove` keeps data by default; `--purge` drops the database, never the bucket | Accepted |
| [0025](0025-conventional-commits-and-automated-releases.md) | Conventional Commits, Semantic Versioning pre-v1, and automated releases | Accepted |
| [0026](0026-pre-install-cluster-capacity-guard.md) | A tool install is checked against live cluster capacity, derived from its own manifest | Accepted |
| [0027](0027-least-privilege-cloud-iam-policies.md) | Prioritize least privilege and minimal IAM access across all cloud integrations | Accepted |
| [0028](0028-video-production-and-voiceover-standards.md) | Video production, AI voiceover, and OpenScreen remastering standards | Accepted |
| [0029](0029-cloud-provider-connect-is-multi-account-by-design.md) | Connecting a cloud provider account is multi-account by design, keyed by the provider's own identity | Accepted |
| [0030](0030-paused-apps-stay-paused.md) | A paused app stays paused: no install or update applies over it, even with `--force` | Accepted |
| [0031](0031-capacity-verdicts-and-ignore-capacity.md) | Capacity verdicts (`fits`/`tight`/`wont_fit_now`/`never_fits`) and `--ignore-capacity` | Accepted |
| [0032](0032-supabase-dedicated-postgres.md) | Dedicated per-instance `supabase/postgres` for Supabase | Accepted (now in the Cloud package) |
| [0033](0033-ubuntu-26-04-only.md) | Ubuntu 26.04 LTS is the only supported server OS; `--ubuntu-version` removed | Superseded by 0034 |
| [0034](0034-ubuntu-24-04-until-containerd-fix.md) | Servers boot Ubuntu 24.04 LTS until k3s ships the containerd AppArmor fix | Accepted |
| [0035](0035-commons-postgres-ships-pgvector.md) | The Commons Postgres ships pgvector; Laravel AI tenants get the extension at allocation | Accepted |
| [0036](0036-apps-and-projects-vocabulary.md) | "Apps" and "Projects" replace "Cluster Tools" and "Your apps" in what users see | Accepted |
| [0037](0037-catalog-app-prerequisites-and-pinned-images.md) | Catalog apps declare prerequisites that Cloud enforces, and every catalog image is an exact tag | Accepted |
| [0038](0038-cloud-cluster-access-read-and-install.md) | LaraKube Cloud reaches a cluster through separate read and install accesses; install access is minted per install wherever the platform allows | Accepted |
| [0039](0039-cloud-connects-google-cloud-by-impersonation.md) | LaraKube Cloud connects to Google Cloud by impersonating a service account the customer sets up from Cloud Shell; no key is stored | Accepted |
| [0040](0040-cloud-environments-share-a-server-safely.md) | LaraKube Cloud environments on one server get their own OpenBao prefix, Kubernetes sign-in and runner Job namespace, set up by one script | Accepted |
| [0041](0041-runtime-settings-come-only-from-dotenv-push.md) | An environment's runtime settings come only from `dotenv:push` (secrets to OpenBao, the rest to the ConfigMap); deploy workflows keep only build-time values | Accepted |
| [0042](0042-one-classifier-for-environment-keys.md) | One classifier in the LaraKube CLI decides each env key's owner (managed/app), sensitivity (secret/setting) and phase (runtime/build); `.larakube.json` holds exceptions only; Desktop shows the CLI's answer | Proposed |
| [0043](0043-cloud-is-the-source-for-provider-catalogs.md) | LaraKube Cloud is the only source of provider regions, sizes and prices (the CLI downloads and caches; no built-in lists); non-Google servers trust Cloud's platform service account for installs | Accepted |
| [0044](0044-cloud-keeps-server-state-by-default.md) | Cloud keeps each server's encrypted OpenTofu state in its own private R2 bucket by default; a team's own storage is optional; moving out and a passphrase export keep servers manageable without Cloud | Accepted |
| [0045](0045-schema-driven-app-install-options.md) | Schema-driven app install options in signed manifests, unified `--db=sqlite\|postgres` for SQLite-capable tools, and option-aware capacity fit | Accepted |
| [0046](0046-versioning-across-larakube-software.md) | Versioning across LaraKube software: SemVer from Conventional Commits for installed software (CLI, Desktop), dated digest-pinned tags for the runner, no numbers for Cloud; no v1.0.0 without explicit instruction | Accepted |
| [0047](0047-guest-isolation-on-shared-servers.md) | Guests on a shared server get their own isolated Kubernetes namespace (`larakube-guest-<token>`) with ResourceQuota, LimitRange, NetworkPolicy, and Pod Security Admission | Accepted |
| [0048](0048-apps-are-data.md) | Apps are data: data-only signed app releases replace per-app PHP enums, vendors, Blade views, and lifecycle commands | Accepted |
| [0051](0051-laravel-go-and-rust.md) | Laravel applications use PHP, Go, or Rust; the Laravel CLI scaffolds all three | Accepted |
| [0052](0052-one-owner-per-database-login.md) | Every database login has one owner (OpenBao or a cluster Secret); one service creates, rotates, delivers and checks it | Accepted |
| [0053](0053-app-specific-features-as-generic-package-blocks.md) | App-specific features become generic package blocks: signing secret kinds (`ec_keypair`, `jwt`, `jwks`, `prefixed_token`) and `files:` with `app:files:*`; app pages live in LaraKube Cloud | Accepted |
| [0054](0054-ports-dependencies-setup-steps-and-platform-exceptions.md) | Packages declare ports (hostPort plus firewall on a VPS, a LoadBalancer on managed clusters), capability dependencies (`requires.app`, hard or soft) and setup steps (HTTP calls run by a Job); only platform packages get sandbox exceptions; Cloud validates releases with the CLI's rules | Accepted |
| [0055](0055-random-bootstrap-credentials.md) | Data-app initial passwords are generated per installation and exposed only through Cloud's audited Credentials action | Accepted |
| [0056](0056-the-cli-sets-up-repos-for-cloud.md) | The LaraKube CLI generates every file in the pull request that sets a GitHub repo up for LaraKube Cloud: questions, blueprint, Dockerfile and a publish-only workflow | Accepted |
| [0057](0057-node-modules-belongs-to-the-computer.md) | A project's `node_modules` is installed for the developer's computer when its package manager is there; containers use their own copy | Accepted |
| [0058](0058-the-publish-environment.md) | `publish` is a reserved environment that describes an app's store version; it never runs, and only `resources` and `replicas` accept it | Accepted |
| [0059](0059-team-releases.md) | Team releases are signed with a separate team-release key, name their team in the signed manifest, reach the runner as a file and install only for that team | Accepted |
| [0060](0060-live-apps-change-only-through-releases.md) | Live apps change only through a new signed release: `version` is the package's, `app_version` the app's; `--path` is local-only except for an install handed to its own CI | Accepted |
| [0061](0061-frameworks-live-in-a-shared-package.md) | Framework definitions and Dockerfiles live in the shared `larakube/frameworks` package that the LaraKube CLI and Cloud both require; `AppFramework` reads moved frameworks through `definition()`; Laravel Rust first | Proposed |
| [0062](0062-an-install-can-deploy-from-its-own-ci.md) | An install can be handed to its own CI: a deploy-only credential in its namespace, `deploys_from` recording who updates it, and a deploy job in the publish workflow | Accepted |
| [0063](0063-a-namespace-holds-its-registry-sign-in.md) | The sign-in for an app's private images lives in its namespace as the `larakube-registry` Secret on the `default` ServiceAccount, saved by `--registry-login-file`; packages and CI deploys carry no registry password. |
| [0064](0064-a-runner-job-carries-a-terminal.md) | A terminal in an installed app is one runner Job (`cloud:apps:terminal`) that holds the shell and joins the browser's private channel on LaraKube Cloud's live-updates server; no gateway, nothing kept |
| [0065](0065-a-compiled-app-is-built-once-per-save-in-local.md) | In local, a compiled app (Laravel Rust, Laravel Go) is built by one `build` container per save; the server, queue worker and scheduler run the published program and keep the last good build while the next compiles or fails. |
| [0066](0066-a-project-can-run-extra-services.md) | A project can declare extra always-on services (`service:add`): an image that is already built gets a Deployment, a Service and, when public, its own address in every environment; secrets come only by reference to the app's own Secret. |
| [0067](0067-deploying-from-ci-is-a-workflow-of-its-own.md) | The deploy job is its own workflow (`larakube-deploy.yml`) that starts when the publish workflow finishes; turning deploying on or off never rewrites a repo's publish workflow, and a version list that cannot be read stops the build. Amends 0062. |
| [0068](0068-the-visit-log-holds-no-visitor-address.md) | Traefik's access log stays on but is JSON with `ClientAddr`, `ClientHost` and `ClientPort` dropped and no request headers, in all three templates, so it holds no visitor address and needs no retention period. Apps still receive the address in the forwarded headers. |
| [0069](0069-the-router-says-which-template-made-it.md) | Each Traefik template stamps the router with `larakube.io/router-revision`, a fingerprint of its own source and the pinned image, so a release that changes a template shows the router as behind even with the same image. `cloud:router:status` reports it; `cloud:router:update` applies the template again and verifies. |
| [0070](0070-cloud-makes-a-new-app-with-the-official-installer.md) | LaraKube Cloud's "New project" runs the same official installer `larakube new` hands off to, in a builder image, through `cloud:repo:create`; one class builds the installer command for every caller, and no starter repo is copied. |
| [0071](0071-a-backup-says-which-app-owns-each-item.md) | Each backup item of an installed app records its app, install and role, and `backup:restore-app` fills another install of that app by matching on role, so an app can move between servers without guessing names. |
| [0072](0072-an-app-moves-between-servers-without-a-backup.md) | `app:transfer` reads one app's items off one server and fills its install on another, reusing the backup's collecting and the restore's filling with nothing stored in between; the old copy is paused and gives up its address, never deleted |
| [0073](0073-an-app-can-have-several-databases.md) | `requires.database.extra` names more Postgres databases on the app's one login; updates create only what is missing, backups and moves match them by name, and removal drops them before the login's own. `wiring.oidc.host` lets people sign in on a subdomain |
| [0074](0074-an-owner-can-size-each-part-of-an-app.md) | `app:resources:set` limits the memory and processor time of one part of an installed app. The limits live in the install's record and the renderer lays them over the package, so updates and moves keep them; packages offer no size settings of their own |
| [0075](0075-a-running-job-finishes-before-a-deploy-stops-it.md) | Horizon and queue worker pods get up to an hour to finish the job they are running before a deploy stops them, instead of the Kubernetes default of 30 seconds |
| [0076](0076-files-can-live-in-an-outside-bucket.md) | `storage:connect` keeps a project's files in an S3-compatible bucket outside its server: it tries the bucket, copies the files without using the server's disk, then switches the settings. Nothing is deleted |
| [0077](0077-each-address-gets-its-certificate-the-way-its-domain-allows.md) | The router keeps an HTTP certificate resolver beside the DNS provider's. Each address uses the DNS provider only when its domain is in the connected account, so any other domain only has to point at the server |
| [0078](0078-the-router-never-ends-a-request-for-taking-long.md) | The router has no time limit on receiving a request over HTTPS, so VPN connections stay up and long uploads finish |
| [0079](0079-a-vpn-only-path-travels-with-the-project.md) | `vpn:wire --path` writes its rule into the project's manifests, and lets the login that deploys it manage that rule, so the path is restricted whoever deploys |
