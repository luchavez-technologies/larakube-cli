# 0047: Guests on a Shared Server Get Their Own Namespace

**Status:** Accepted

## Context

LaraKube Cloud allows teams to run apps on servers they do not own — both for the 14-day free trial on shared servers and for invite-only shared servers. Previously, every guest install landed alongside owner and fellow guest workloads in `larakube-shared` (`ClusterTool::namespace()`). Sharing one namespace prevented isolating guest traffic via NetworkPolicy, capping CPU/memory/storage/pods via ResourceQuota, enforcing Pod Security Admission profiles, or deleting a departing guest cleanly in one step.

## Decisions

1. **Per-guest namespace (`larakube-guest-<token>`):** Each guest team on a shared server receives its own namespace named `larakube-guest-<token>`, where `<token>` is a stable, non-guessable lowercase alphanumeric team token (`^[a-z0-9]{4,32}$`) assigned by LaraKube Cloud (never the mutable team name). Owner-installed tools keep their existing namespaces (`larakube-shared`, `larakube-vault`, etc.).
2. **Defense-in-depth inside every guest namespace (`GuestSpace::ensure()`):**
   - **Pod Security Admission labels** on the namespace: `pod-security.kubernetes.io/enforce: baseline` and `pod-security.kubernetes.io/warn: restricted`, blocking privileged containers, hostPath mounts, hostNetwork/hostPID, and hostPort bindings natively in Kubernetes.
   - **`ResourceQuota` (`guest-quota`):** caps `requests.memory`, `limits.memory`, `requests.cpu`, `limits.cpu`, `requests.storage`, `persistentvolumeclaims`, and `pods` per Cloud plan/trial flags (`--guest-memory`, `--guest-cpu`, `--guest-storage`, `--guest-pods`).
   - **`LimitRange` (`guest-defaults`):** supplies default container `request` (`50m` CPU / `64Mi` memory) and `limit` (`500m` CPU / `256Mi` memory) so pods whose manifests omit explicit resource requests/limits are accepted by `ResourceQuota`.
   - **`NetworkPolicy` (`guest-isolation`):** default-deny ingress/egress on all pods in the guest namespace, allowing only:
     - Ingress from pods in the same namespace and from `traefik`;
     - Egress to pods in the same namespace, kube-system DNS (TCP/UDP 53), `larakube-plex` on shared database/cache/storage ports (`5432`, `3306`, `6379`, `8333`), and public internet `ipBlock` (`0.0.0.0/0` excluding RFC 1918 / link-local / CGNAT) with TCP ports `25`, `465`, and `587` blocked to prevent outbound SMTP abuse.
3. **Shared Plex Commons remains shared by tenant:** Guests still allocate isolated databases, Redis indexes, and buckets inside `larakube-plex`; all guest-side Secrets live strictly inside `larakube-guest-<token>`.
4. **Centralized namespace scoping (`GuestSpace::runAs()`):** When `--guest=<token>` is active, `ClusterTool::namespace()` returns `GuestSpace::namespace($token)` and `ClusterTool::removesNamespace()` returns `false` so single-app removal never deletes another app in the same guest namespace.
5. **Single-step teardown (`guest:remove`) & usage reporting (`guest:show`):** Removing a departing guest drops its Plex Commons tenants for every registered app in that guest space, unregisters its registry rows, and deletes `larakube-guest-<token>`.

## Pre-Build Verification Findings

1. **NetworkPolicy controller enforcement:**
   - Self-managed / VPS clusters provisioned via `ProvisionsK3sNode` and `ClusterSetupCommand` install k3s with default flags (`--disable=traefik` only, never `--disable-network-policy`), keeping k3s's embedded kube-router NetworkPolicy controller active.
   - DigitalOcean Kubernetes (`DOKS`) uses Cilium CNI with NetworkPolicy enforcement enabled by default.
   - GKE / AKS clusters must ensure their CNI supports Kubernetes `NetworkPolicy` (e.g., GKE Dataplane V2 / Calico or Azure NPM/Cilium); no flag disables it in our provisioners.
2. **Installer ServiceAccount permissions:**
   - `App\Support\CloudInstallerAccount` provisions `larakube-cloud-installer` in `larakube-access` bound to `ClusterRole/cluster-admin`. It already has permission to create, label, update, and delete `larakube-guest-*` namespaces and manage `ResourceQuota`, `LimitRange`, `NetworkPolicy`, `Ingress`, `Deployment`, `StatefulSet`, `Service`, `Secret`, `ConfigMap`, and `PersistentVolumeClaim` resources across customer clusters without requiring a live RBAC migration.
   - *Future tightening note:* if `cluster-admin` is later narrowed to a custom ClusterRole, that role must retain `namespaces` (`get`, `list`, `create`, `patch`, `delete`) plus `resourcequotas`, `limitranges`, and `networkpolicies` in `larakube-guest-*`.
3. **Audit of all 35 `CloudAppsInstallCommand::APPS`:**
   - **Already dynamic (`$names->namespace()` / `$namespace`):** `n8n`, `pocketbase`, `erpnext`, `umami`, `planka`, `kutt`, `teable`, `documenso`, `windmill`, `ocis` (trait `driveNamespace()` updated to delegate to `ClusterTool::OCIS->namespace()`).
   - **Updated in this change to use dynamic namespaces cleanly:** `vaultwarden`, `kuma` (+ `InteractsWithUptime::uptimeNamespace()`), `yopass`, `wordpress`, `outline`, `resume`, `directus`, `twenty`, `metabase` (+ `InteractsWithInsights::insightsNamespace()`), `glitchtip`, `penpot`, `chatwoot`, `sendrec`.
   - **Non-shareable / cluster-infrastructure apps (stay excluded from guest sharing):** `plex` (runs in `larakube-plex`), `openbao` (`larakube-secrets`), `zitadel` (`larakube-sso`), `netbird` (`larakube-vpn`), `grafana` (cluster monitoring scraping `larakube-shared`), `forgejo` (CI runners / container registry), `stalwart` / `bulwark` (cluster mail server), `headlamp` (cluster-wide dashboard), `livekit` (`hostPort` media server), `matrix` (cluster-wide chat federation), `supabase` (multi-service heavy stack). Staff keep `catalog_apps.shareable = false` for these.
4. **Tool registry location:**
   - The cluster registry Secret `larakube-tools-registry` remains in `larakube-shared` (out of guest namespaces so guest pods cannot read or mutate other tenants' registry metadata).
   - Guest installs record `'guest' => <token>` and `'namespace' => 'larakube-guest-<token>'` on their registry rows (`DeploysClusterTool::registerDeployedTool()`), keeping `tool:list`, `tool:pause`, `tool:resume`, `tool:remove`, and `guest:remove` unified without stale entries.

## Consequences

- Compromised guest pods cannot reach owner workloads, other guest namespaces, metadata/LAN subnets, or outbound SMTP ports, and cannot exceed their assigned CPU, memory, storage, or pod quotas.
- Single-app teardown (`cloud:apps:remove --guest=...`) deletes only that app's resources and Plex tenant; removing an entire guest (`cloud:guest:remove <token>`) deletes `larakube-guest-<token>`, dropping all Plex tenants and unregistering all rows cleanly.
- Non-guest installs on the owner's own server are completely untouched.
