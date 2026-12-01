# Plan: Connect Existing Servers to LaraKube Cloud (Path A: Kubeconfig Bootstrap & Path B: CLI `cloud:attach`)

**Status:** Implemented

## Goal
Let teams attach existing Kubernetes clusters—including **DOKS** (kubeconfig downloaded from DigitalOcean UI) and **existing k3s VPSes** (such as `luctech-vps`)—to **LaraKube Cloud** while strictly upholding **ADR 0038**:

1. **Path A — Browser Kubeconfig Upload / Paste (DOKS, EKS, GKE, k3s, Bare Metal):**
   - Uploaded kubeconfigs never persist in Postgres, OpenBao, or DB queue `jobs`.
   - Mounted once at `/secrets/bootstrap.kubeconfig` inside a disposable runner Job running `cloud:access:bootstrap`, which creates & proves `larakube-cloud` (read-only SA), optionally creates `larakube-cloud-installer` (ADR 0038 Tier 3 SA, stored in OpenBao only), discovers already-installed LaraKube apps, and discards the uploaded kubeconfig.
2. **Path B — CLI `larakube cloud:attach` (k3s VPSes like `luctech-vps` with tokenless OIDC trust):**
   - Exchanges a 15-min single-use enrollment token (`POST /api/v1/servers/attach/exchange`), creates `larakube-cloud` (read-only SA), configures k3s `CloudInstallerTrust` over SSH, discovers installed apps, and submits ONLY the read-only kubeconfig (`POST /api/v1/servers/attach/complete`), which Cloud verifies via live `SelfSubjectAccessReview` (`list secrets` denied) + live OIDC probe.
3. **ADR 0038 Cluster Access Card, Fast Discovery & Safe Detach:**
   - Independent Read & Install disconnect controls on `servers/show.tsx`.
   - Attached servers (`managed_by_cloud = false`) are hard-blocked from `OperationType::DestroyServer` / OpenTofu destruction and instead offer **Detach from Cloud** (remote SA revoke Job + Force detach fallback + `larakube cloud:detach` CLI command).
   - Shared `ClusterEndpointGuard` supports both bare public IPs and public FQDNs (e.g. `*.k8s.ondigitalocean.com`) with DNS SSRF validation against private/reserved/metadata IPs.

## Implementation Steps
1. **CLI & Runner (`cli/`, `runner/`):** `ClusterAppDiscovery`, `CloudAccessBootstrapCommand`, `CloudAccessDisconnectCommand` (`--reader` / `--installer`), `CloudAttachCommand`, `CloudDetachCommand`, `runner/entrypoint.sh` allow-list, and CLI feature tests.
2. **Cloud Data Layer, Guard & Provisioning (`cloud/`):** `CloudProvider`, `OperationType`, migrations (`managed_by_cloud`, `api_host`, `installer_driver`, `installer_token_vault_path`, `server_attach_tokens`), `ServerAttachToken`, `Server`, `ClusterEndpointGuard`, `ClusterInsight`, `InstallerTokens`, `OperationLauncher`, `KubernetesProvisioningEngine`, `FakeProvisioningEngine`, `OperationResultHandler`, `ServerPolicy`.
3. **Cloud Controllers, API & Frontend (`cloud/`):** `ServerAttachController`, `Api\ServerAttachHandshakeController`, routes + Wayfinder `--with-form`, `servers/connect.tsx`, `servers/index.tsx`, `servers/show.tsx`, `provider-logo.tsx`, `operation-dock.tsx`.
4. **Tests & Verification:** `ServerAttachTest` + CLI tests + full verification suites across `cli/` and `cloud/`.
