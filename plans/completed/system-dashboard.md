# LaraKube System Dashboard Implementation Plan

## Background & Motivation
LaraKube currently relies entirely on the CLI (`larakube status`, `larakube logs`) for monitoring. Inspired by tools like Devilbox, users need a centralized web interface (`larakube.dev.test`) to view all active projects, monitor pod health, and quickly access exposed services (like phpMyAdmin, Mailpit, or MinIO). 

## Scope & Impact
- **New Component**: A React-Inertia Laravel 13 application located in the existing `dashboard` directory.
- **K8s Integration**: The dashboard will run as a pod inside the K3d cluster and query the Kubernetes API directly to serve as the single source of truth for cluster state.
- **Networking**: Traefik will route `larakube.dev.test` to the dashboard automatically.
- **CLI Updates**: Addition of a `larakube dashboard` command to install/open the dashboard using a pre-built Docker image.

## Proposed Solution
The dashboard uses the existing `dashboard` Laravel project. Rather than cloning the source code during CLI installation, the dashboard will be compiled into a production-ready Docker image. The LaraKube CLI will then pull this image and deploy it.

## Implementation Steps

### Phase 1: Dashboard Application Development [DONE]
1. Utilize the existing `dashboard` project (Laravel 13, React 19, Inertia v3).
2. Implement a `KubernetesService` (or similar) in the backend to interact with the local K8s API. [COMPLETED]
3. Implement `DashboardController.php` to aggregate cluster data. [COMPLETED]
4. Build the UI in React, adopting the project's brand aesthetics. [COMPLETED]

### Phase 2: Docker Image Distribution [TODO]
1. Build a production Docker image using the existing `Dockerfile.php`.
2. Configure a CI/CD pipeline (e.g., GitHub Actions) to automatically build the React assets and push a combined Docker image (e.g., `ghcr.io/larakube/dashboard:latest`) whenever changes are merged.

### Phase 3: Kubernetes Manifests inside CLI [DONE]
1. Create `resources/views/k8s/system-dashboard.blade.php`. [COMPLETED]
2. The manifest defines: `Namespace`, `ServiceAccount`, `RBAC`, `Deployment`, `Service`, and `Ingress` for `larakube.dev.test`.

### Phase 4: CLI Commands [DONE]
1. Implement `larakube dashboard` to deploy the manifests and open the browser. [COMPLETED]

## Verification & Testing
- Build the Docker image locally and sideload it into K3d (`k3d image import`) for development testing.
- Apply the manifests and verify the dashboard loads at `https://larakube.dev.test`.
- Create a test project (`larakube new test-project`) and ensure it dynamically appears on the dashboard.