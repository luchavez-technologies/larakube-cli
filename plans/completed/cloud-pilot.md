# LaraKube: "Cloud Pilot" Deployment Strategy (v2)

**Status:** 🗄️ SUPERSEDED — verified 2026-08-08: this describes a `.larakube.yml` config and a "Cloud Pilot" engine that were never built under those names. The single-VPS-k3s strategy it argues for is what actually shipped, via `.larakube.json` + `cloud:init`/`cloud:create`/`cloud:harden`/`cloud:deploy`. Keep for the rationale; do not build from it.

## 🎯 The Vision
"Cloud Pilot" is the official LaraKube deployment engine. It achieves the same "Single-VPS" simplicity as Spin Pro, but targets a **K3s Single-Node Kubernetes Cluster** instead of Docker Swarm. This provides a "free" upgrade path to multi-node clusters without re-architecting the application.

## ⚙️ The Configuration: `.larakube.yml`
We will extend the LaraKube ecosystem with a `.larakube.yml` file to keep cloud-specific configuration separate from the local `.larakube.json` blueprint.

```yaml
# .larakube.yml
cloud:
  production:
    provider: digitalocean
    ip: 123.45.67.89
    user: larakube # The SSH user for deployments
    port: 22
    key: ~/.ssh/id_rsa
  
  staging:
    # ...
```

---

## 🛠 The Workflow (The Spin Pro Lifecycle on K8s)

### 1. `larakube cloud:provision`
- **Equivalent**: `spin provision`
- **Action**: Secures and prepares a fresh VPS for LaraKube.
- **Logic**:
    1.  SSHes into the server as `root`.
    2.  Creates a dedicated, non-root user (e.g., `larakube`) with passwordless `sudo`.
    4.  **Secure Kubeconfig Sync**: Uses `scp` to download the server's `k3s.yaml` to your local `~/.kube/config` file, giving you and the LaraKube Console immediate `kubectl` access to the remote cluster.
    5.  Deploys the "Single-Node Hero" manifest set, using `HostPort` to expose Traefik and bypass the cloud Load Balancer cost.

### 2. `larakube cloud:configure {environment}`
- **Equivalent**: `spin configure`
- **Action**: Configures the server and deployment pipeline for a specific project.
- **Sub-commands**:
    -   `cloud:configure server`: Clones the project repo onto the VPS, creates the production `.env` from a local template, and runs `larakube heal` on the server to generate manifests.
    -   `cloud:configure gha`: **This command is context-aware.**
        -   If `strategy: single-node`, it generates a lightweight GHA workflow that builds the image on the runner and pushes to GHCR. This prevents OOM errors on small VPS (e.g. $4 droplets).
        -   If `strategy: multi-node-ha`, it generates a robust GHA workflow that builds the image on the runner and deploys to the managed cluster. This provides a seamless "graduation path" for users as they scale.

### 3. The GitOps Deployment
- **Equivalent**: `git push` triggering `spin deploy`
- **Action**: Pushing to the `main` branch triggers the zero-downtime deployment, using the strategy defined during the `configure` step.

---

## 🏗 Why this is a "Killer Tool"
-   **Simplicity**: The exact same one-command `provision` and `configure` experience as Spin.
-   **Power**: Runs on an actual K8s API, enabling `CronJobs`, advanced observability, and a rich ecosystem.
-   **Future-Proof**: Your application is already running on Kubernetes. Scaling up is as simple as adding more nodes—no migration from Swarm required.

This refined plan is robust, battle-tested, and directly competes with the best-in-class deployment experience you've already built.
