# Keep guests apart on shared servers (community servers, phase 3)

**Status:** Approved by the owner on 2026-12-07. Not started. Written for Antigravity to build.
**Spans:** mostly the LaraKube CLI, then LaraKube Cloud. A pointer lives in `cloud/plans/active/`.

**Read first:**
- `AGENTS.md`;
- ADR 0040 (`docs/decisions/0040-cloud-environments-share-a-server-safely.md`), the closest earlier decision;
- ADR 0012 and 0036 (tool registry and naming);
- `cloud/plans/active/community-servers.md` (sections "Isolation" and "Paid shared hosting");
- `cloud/plans/active/shared-server-trials.md`, which is being built at the same time; see "Working alongside the trial plan".

## Why

LaraKube Cloud lets teams install apps on servers they don't own: the free trial on LuchTech's servers today, and paid shared hosting later. Today every such app lands in one Kubernetes namespace, `larakube-shared` (`ClusterTool::namespace()`, default branch). Nothing stops one guest's app from:
- reaching another guest's app over the network;
- using all of the server's memory or CPU;
- reading Secrets in the same namespace, if a pod is ever compromised.

The only protection now is that guests may install just apps marked "shareable" (no user code). That's enough for a 2-app trial, but not for selling shared hosting or for longer trials. This plan gives each guest team its own walled-off space on the server.

## Decisions

1. **One namespace per guest team per server:** `larakube-guest-<team token>`.
   - The token is a short, stable, non-guessable id that Cloud already has, or adds, per team. Never the team name: it can change, and it would leak.
   - The name follows the naming rule `{component}[-{token}]-{instance}`.
   - The server owner's own apps keep their current namespaces. Nothing about non-guest installs changes.
2. **Each guest namespace gets four things,** created idempotently with `kubectl apply`:
   - **ResourceQuota:** total memory and CPU requests and limits, storage requested, number of PVCs, and number of pods. The sizes come from Cloud (the trial's or plan's allowance) and are passed as flags.
   - **LimitRange:** default requests and limits for any container without them. Without this, ResourceQuota rejects pods that don't declare resources, and many app templates don't.
   - **NetworkPolicy:**
     - deny all ingress except from the ingress controller (Traefik's namespace) and from inside the same namespace;
     - deny egress to other guest namespaces and to the owner's namespaces;
     - allow DNS and the internet;
     - block outbound mail ports 25, 465 and 587;
     - allow egress to Plex Commons (`larakube-plex`) only on the database and cache ports the app uses.
   - **Pod Security Admission labels:** `pod-security.kubernetes.io/enforce: baseline`, and `warn: restricted`. This blocks privileged pods, host paths, host networking and host ports with Kubernetes' built-in checks, no extra software.
3. **Shared services stay shared, separated by tenant.** Each guest gets its own database, user and bucket on Plex Commons, which Plex tenants already do. The guest's namespace holds only that guest's Secrets for them.
4. **Leaving is one step:** removing a guest deletes its namespace, which takes everything inside with it, plus its Plex tenant. Pausing and resuming must work inside guest namespaces (`tool:pause` and `tool:resume`).
5. **Record the decision as ADR 0047,** "Guests on a shared server get their own namespace", in `cli/docs/decisions/`, and add it to the README index.

## Before building: check these (report the answers in the ADR)

1. **NetworkPolicy is enforced on our servers.** k3s ships its own network policy controller and enables it by default. Confirm it's on for the clusters LaraKube provisions (`cloud:provision`) and on DOKS; check that the k3s flags don't include `--disable-network-policy`. If a target doesn't enforce policies, say so plainly and stop: the policy would only give a false sense of safety.
2. **The installer account can manage guest namespaces.** Cloud installs with a short-lived kubeconfig for the account set up in `app/Support/CloudInstallerAccount.php` (namespace `larakube-access`). Check its ClusterRole. It needs to create, label and delete namespaces whose name starts with `larakube-guest-`, and to manage ResourceQuota, LimitRange and NetworkPolicy inside them. Prefer the narrowest rules that work. This is a permission change on customer servers, so explain it in the ADR.
3. **Which shareable apps can move.** Some tool templates assume `larakube-shared`, for example by hard-coding the namespace, or through the tool registry ConfigMap in `ToolRegistry::NAMESPACE`. List every app in `CloudAppsInstallCommand::APPS` that Cloud marks shareable, and for each say whether it installs cleanly into another namespace. Apps that can't are made not shareable until fixed. List them in the ADR.
4. **Where the tool registry lives.** Decide whether a guest's installs are recorded in a registry inside the guest namespace, or in the shared registry with the namespace noted. Pick the one that keeps `tool:list`, `tool:pause`, `tool:remove` and updates working. Removing a guest must not leave stale registry entries.

## LaraKube CLI changes

- **A guest option on the commands Cloud runs for guests:**
  - `cloud:apps:install`, the `tool:init` path behind it, and `plex:init` tenant creation where a guest needs a database;
  - `tool:pause`, `tool:resume` and `tool:remove`.
  - Add `--guest=<team token>`, plus quota flags on install, for example `--guest-memory=1Gi --guest-cpu=1 --guest-storage=5Gi --guest-pods=20`.
  - When `--guest` is given, the tool's namespace is `larakube-guest-<token>`. Resolve this in one place, beside `ClusterTool::namespace()`, not in each command.
- **A `GuestSpace` service** (in `app/Services/`) with:
  - `ensure(token, quota)`: create or update the namespace, labels, ResourceQuota, LimitRange and NetworkPolicy. Run it before every guest install; it's idempotent.
  - `remove(token)`: delete the namespace and the guest's Plex tenant.
  - The manifests are Blade views under `resources/views/k8s/`, like the other manifests.
- **A standalone command for each distinct operation** (the CLI's no-hidden-flags rule): `guest:remove <token>`, used by Cloud when a guest leaves or its paused apps reach deletion. Plus `guest:show <token> --json`, reporting quota use (used / allowed memory, CPU, storage, pods) for Cloud's usage bar.
- **Every command must be idempotent** and safe to re-run, per `AGENTS.md`.

## LaraKube Cloud changes, after the CLI part ships

- **Pass `--guest=<team token>` and the quota flags** for guest installs, pauses, resumes and removals (`app/Services/Provisioning/OperationLauncher.php`). The team token is a new column if no suitable one exists.
- **Store each guest app's namespace on `ServerApp`.** Removing a guest from a server, or ending its sharing, runs `guest:remove`; it no longer removes apps one by one.
- **The quota sizes come from config:** `community.trial_*` for trials now, the plan's allowance later. Keep them in one place, next to the trial settings.
- **Show the guest's usage** from `guest:show --json` on the shared server page (used / allowed memory). This is the usage bar the paid plan will need.
- **Mark apps that couldn't move as not shareable** (`catalog_apps.shareable`), with a note for staff.

## Working alongside the trial plan

`shared-server-trials.md` is being built at the same time, in Cloud only. To avoid both editing the same lines:
- this plan's **LaraKube CLI work can start right away;**
- its **Cloud work starts after the trial plan is merged.** It then touches `OperationLauncher`, `SharedServers` and `ServerApp`, which the trial plan also changes;
- the trial plan's pause and resume operations get `--guest` added here, not there.

## Tests

- **LaraKube CLI (Pest, using the existing fake kubectl helpers):**
  - `GuestSpace::ensure` produces the namespace, quota, limit range, network policy and labels, and running it twice changes nothing;
  - `--guest` sends every resource of an install into `larakube-guest-<token>`;
  - pause, resume and remove find the app in the guest namespace;
  - `guest:remove` deletes the namespace and the Plex tenant;
  - without `--guest`, nothing changes (a regression test for the owner's own installs);
  - non-interactive runs without a required flag fail with `MissingFlagException`, per `AGENTS.md`.
- **Cloud (Pest, on the host only):**
  - guest operations pass `--guest` and the quota flags;
  - removing a guest runs `guest:remove` once;
  - apps marked not shareable can't be installed by guests.
- **The full suites pass in both repos** before declaring done.

## Done when

- ADR 0047 is written and indexed, with the answers to "Before building".
- Both test suites are green through their commit hooks. Never use `--no-verify`.
- **Live check on the owner's test cluster.** Run it through the official commands only, never ad-hoc `kubectl` patches:
  - two guest teams install an app each;
  - a pod in one can't reach the other's service;
  - a pod asking for more memory than the quota is refused;
  - a privileged pod is refused;
  - `guest:remove` leaves nothing behind.
- The owner runs `./build` and does the live check themselves. The agent stops at the code change and tells the owner which commands to run.
- In Cloud, `community-servers.md` "As built" is updated to say guests now get their own namespace.
- Commits on develop with Conventional Commits (`feat(cli): …`, `feat(community): …`). In the CLI repo, follow its own branch and release rules. **Don't push Cloud.**
