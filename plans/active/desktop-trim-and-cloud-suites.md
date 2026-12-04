# Trim LaraKube Desktop & Transplant Suites to LaraKube Cloud

## Goal
Keep **LaraKube Desktop** lean and developer-focused (Dashboard, Servers, Projects, Local Dev, Dev Boxes, Apps, Plex Commons, Activity, Setup, Settings, Help) by removing the 5 fleet/suite UI sections (**Mail**, **Drive**, **Identity / SSO**, **Secrets / OpenBao**, and **Backups**), while transplanting all 5 into **LaraKube Cloud** on a shared, ADR 0038–compliant hybrid architecture. All `larakube` CLI commands remain intact in the terminal.

- **Sequencing:**
  - **Pass 1:** **Phase 0** (cleanly trim all 5 sections from Desktop) + **Phase 1** (CLI `cloud:suite:run` bridge, `runner/` updates, Cloud shared suite runner/snapshot framework, and full **Drive** + **Backups** slices).
  - **Follow-up passes:** **Phase 2 (Mail)** -> **Phase 3 (Identity / SSO)** -> **Phase 4 (Secrets / OpenBao)** reusing the exact Phase 1 framework.

---

## Architecture (ADR 0038 Hybrid Model)
Cloud's standing read-only ServiceAccount (`ClusterInsight`) is **never** expanded to read Secrets, exec, or port-forward. Instead:
1. **Live K8s status** (pods, Deployments, CronJobs, Ingresses) is read directly via `ClusterInsight`.
2. **Privileged API state & mutations** run through a single allow-listed CLI verb (`cloud:suite:run`) inside Cloud's existing disposable runner Jobs (`OperationLauncher` + short-lived OIDC `installerKubeconfig`).
3. **Non-secret snapshots** returned by every Refresh or mutation are cached in `server_suite_snapshots` so suite pages load instantaneously.
4. **Zero-persistence secret handling:**
   - User-supplied secrets (backup S3 secret keys, Cloudflare tokens, and later OpenBao unseal keys) are **never** persisted in Cloud's DB or pod `args` — they are injected transiently into the runner Job's K8s-owned `/secrets/suite.json` (`ownerReferences` deletes it with the Job).
   - Generated one-time credentials (backup recovery passphrase, and later mailbox/SSO passwords) are captured via `MaskedLogOutput` into Cloud's OpenBao vault with Owner/Admin-gated, audited **Reveal** and **Forget from Cloud** actions.
   - OpenBao **Export/Import** (Phase 4) stays CLI-only (`larakube secrets:export` / `secrets:import`).

---

## Pass 1 — Phase 0: Trim 5 Sections from `desktop/`

### Delete Suite Files
- **Controllers:** `MailController`, `DriveController`, `SsoController`, `OpenBaoController`, `BackupController`
- **Form Requests:** `desktop/app/Http/Requests/Mail/` (and any dedicated Drive/SSO/OpenBao/Backup request classes)
- **Status Services & Sync Jobs:** `MailStatus`, `DriveStatus`, `SsoStatus`, `OpenBaoStatus`, `SyncMailJob`, `SyncDriveJob`, `SyncSsoJob`, `SyncOpenBaoJob`, `SyncServerBackupJob`, `SyncAllServerBackupsJob`
- **Models & Factories:** `MailAccount`, `MailDomain`, `SsoGrant` (+ factories)
- **Pages & Helpers:** `desktop/resources/js/pages/{mail,drive,sso,openbao,backups}/`, `desktop/resources/js/pages/servers/backups-card.tsx`, `desktop/resources/js/lib/backups.ts` (extract shared `ago()` helper to `desktop/resources/js/lib/time.ts`)
- **Suite Tests:** `MailTest`, `DriveTest`, `SsoTest`, `OpenBaoTest`, `BackupTest`, `SsoGrantTest`

### Clean Up Cross-Cutting References
- `desktop/routes/web.php`, `desktop/routes/console.php`, `NativeAppServiceProvider.php`
- `DashboardController.php` & `dashboard/index.tsx`
- `ServerController.php` & `servers/show.tsx`
- `RecordRunOutput.php`, `Server.php`, `ClusterStatus.php`, `RunKind.php`, `ActivityType.php`, `ServerDataScope.php`
- `app-layout.tsx`, `larakube.ts`, regenerated Wayfinder routes
- Desktop SQLite migration dropping `mail_accounts`, `mail_domains`, `sso_grants`, and `servers.backup_*` columns (`php artisan native:migrate --force`)
- Update `DashboardTest.php`, `ServersTest.php`, `RealtimeUiEventsTest.php`

---

## Pass 1 — Phase 1: CLI Bridge, Runner & Cloud Framework + Drive & Backups

### 1A. CLI (`cli/`) & Runner (`runner/`)
- New `cli/app/Commands/Cloud/CloudSuiteRunCommand.php` (`cloud:suite:run {suite} {action} {--kubeconfig=} {--payload-file=} {--json}`) with `InstallsForLaraKubeCloud` and `MaskedLogOutput`:
  - `drive`: `status`, `office-deploy`, `ext-add`, `ext-remove`, `restart`
  - `backups`: `status`, `init`, `schedule`, `unschedule`, `run`, `check`, `restore`, `prune-preview`, `prune`
- `runner/entrypoint.sh`: add `cloud:suite:run` to allow-list.
- `runner/Dockerfile` & `runner/Dockerfile.dev`: install `awscli` for S3/R2/B2 operations.

### 1B. Cloud Shared Suite Framework (`cloud/`)
- Migrations: `server_suite_snapshots`, `cloud_operations.input`
- Enums & Models: `SuiteName`, `OperationType::SuiteAction`, `ServerSuiteSnapshot`, `Server::suiteSnapshots()`, `CloudOperation::$input`
- Provisioning: `OperationLauncher::launch($operation, $ephemeralSecrets)`, `SuiteOperationDispatcher`, `OperationResultHandler`, `ServerSuiteCredentialsController`, `ClusterInsight::suiteLive()`
- UI navigation: `app-sidebar.tsx` (**Suites → Drive**, **Operations → Backups**), `server-picker.tsx` (`section="drive" | "backups"`)

### 1C. Cloud Drive & Backups Vertical Slices (`cloud/`)
- `ServerDriveController` + `cloud/resources/js/pages/servers/drive.tsx`
- `ServerBackupController` + `cloud/resources/js/pages/servers/backups.tsx`
- Routes + `ServerSuiteFrameworkTest`, `ServerDriveTest`, `ServerBackupTest`

---

## Follow-Up Passes (Phases 2–4 on the Same Framework — Implemented)
- **Phase 2 — Mail (`Suites → Mail`):** `cloud:suite:run mail <action>` + `ServerMailController` + `servers/mail.tsx` + `ServerMailTest.php`
- **Phase 3 — Identity (`Security → Identity`):** `cloud:suite:run sso <action>` + `ServerSsoController` + `servers/sso.tsx` + `ServerSsoTest.php`
- **Phase 4 — Secrets (`Security → Secrets`):** `cloud:suite:run openbao <action>` + `ServerOpenBaoController` + `servers/openbao.tsx` + `ServerOpenBaoTest.php` (Export/Import CLI-only)
