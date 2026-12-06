# LaraKube System Dashboard Deployment & CI/CD Plan

## Goal
Build, publish, and automate the deployment of the LaraKube System Dashboard (`dashboard/`) to Docker Hub (Primary) and GitHub Container Registry (Fallback).

## 🚢 Publishing Strategy
- **Primary Source**: `docker.io/larakube/dashboard`
- **Fallback Source**: `ghcr.io/larakube/dashboard`
- **Tags**: 
    - `latest` (for the main branch)
    - `vX.Y.Z` (for semantic version tags)
    - `sha-<commit-hash>` (for internal tracking)

## 🏗️ Build Process Optimization

### 1. Local Build Script (`dashboard/build.sh`)
To streamline local development and manual builds before committing to CI:
- **Steps**:
    1. Install PHP dependencies (`composer install --no-dev`).
    2. Build React assets (`npm install && npm run build`).
    3. Build Docker image using the `deploy` stage in `Dockerfile.php`.
    4. Sideload into K3d if active (`k3d image import`).

### 2. GitHub CI/CD Pipeline
We will create a root-level GitHub Actions workflow to handle the build and publish process.

#### Workflows to Create:
- **`.github/workflows/dashboard-publish.yml`**: The main driver that triggers on merges to `main` or new tags.
- **`.github/workflows/reusable-docker-build.yml`**: A refined version of the provided `service_docker-build-and-publish.yml`, modified to support multi-registry push.

#### Multi-Registry Logic in CI:
```yaml
- name: Login to Docker Hub
  uses: docker/login-action@v3
  with:
    username: ${{ secrets.DOCKERHUB_USERNAME }}
    password: ${{ secrets.DOCKERHUB_TOKEN }}

- name: Login to GHCR
  uses: docker/login-action@v3
  with:
    registry: ghcr.io
    username: ${{ github.actor }}
    password: ${{ secrets.GITHUB_TOKEN }}

- name: Build and Push
  uses: docker/build-push-action@v5
  with:
    context: ./dashboard
    file: ./dashboard/Dockerfile.php
    target: deploy
    push: true
    tags: |
      larakube/dashboard:latest
      ghcr.io/${{ github.repository_owner }}/dashboard:latest
    platforms: linux/amd64,linux/arm64
```

## 🛠️ Implementation Steps

### Phase 1: Local Streamlining
- [ ] Create `dashboard/build.sh` for one-click local builds.
- [ ] Update `dashboard/Dockerfile.php` to include a production build stage that copies pre-built assets (to keep the image small).

### Phase 2: CI/CD Setup
- [ ] Create `.github/workflows/dashboard-publish.yml`.
- [ ] Configure secrets in the repository (`DOCKERHUB_USERNAME`, `DOCKERHUB_TOKEN`).

### Phase 3: CLI Integration
- [ ] Update `larakube dashboard` command in the CLI to pull from the newly published images.
