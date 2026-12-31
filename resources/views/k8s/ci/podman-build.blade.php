      # ── Build & ship ───────────────────────────────────────────────────
      - name: 🐳 Prepare container builder
        id: builder
        shell: bash
        run: |
          if [ -n "${CONTAINER_HOST:-}" ] || (command -v podman >/dev/null 2>&1 && ! command -v docker >/dev/null 2>&1); then
            if ! command -v podman >/dev/null 2>&1; then
              apt-get update -qq
              apt-get install -y -qq --no-install-recommends podman-remote
              ln -sf "$(command -v podman-remote)" /usr/local/bin/podman
            fi
            BUILDER=podman
            podman version
          elif command -v docker >/dev/null 2>&1 && docker info >/dev/null 2>&1; then
            BUILDER=docker
            docker --version
          elif command -v podman >/dev/null 2>&1; then
            BUILDER=podman
            podman version
          else
            echo "::error::No container builder (Docker or Podman) is available on this runner."
            exit 1
          fi
          echo "BUILDER=$BUILDER" >> "$GITHUB_ENV"
          # Also a step output: `if:` on the env context is the least portable part
          # of the Actions dialect, and a runner that cannot see env.BUILDER would
          # silently skip the BuildKit setup and lose the registry cache.
          echo "builder=$BUILDER" >> "$GITHUB_OUTPUT"
          # Image references must be lowercase; repository names often are not.
          echo "IMAGE=${REGISTRY_HOST}/${IMAGE_NAME,,}" >> "$GITHUB_ENV"

      # The default `docker` driver cannot export a build cache, so Docker builds
      # go through a docker-container BuildKit builder. Plain CLI rather than
      # docker/setup-buildx-action, so a Forgejo runner that cannot resolve
      # docker-org actions still deploys. Created once and reused on a
      # persistent runner, which also keeps its local layer cache warm.
      - name: 🧰 Set up BuildKit
        if: steps.builder.outputs.builder == 'docker'
        shell: bash
        run: |
          if ! docker buildx inspect larakube-ci >/dev/null 2>&1; then
            docker buildx create --name larakube-ci --driver docker-container
          fi
          docker buildx use larakube-ci
          docker buildx inspect --bootstrap

      - name: 🔐 Log in to Container Registry
        shell: bash
        env:
          REGISTRY_USER: {!! $registryUser !!}
          REGISTRY_PASSWORD: {!! $registryPassword !!}
        run: echo "$REGISTRY_PASSWORD" | "$BUILDER" login -u "$REGISTRY_USER" --password-stdin "$REGISTRY_HOST"

      - name: 🐳 Build application image
        shell: bash
        run: |
          # Secret mounts are left out of a layer's cache key, so the digest of
          # the injected .env goes in as a build arg: a changed .env, or another
          # environment's build, never reuses this environment's bundle layer.
          BUILD_ENV_HASH=unset
          if [ -f .env ]; then
            BUILD_ENV_HASH=$(sha256sum .env | cut -d' ' -f1)
          fi

          # A stale tag left on a shared Podman host must never be mistaken for
          # this run's output when the build itself fails.
          "$BUILDER" rmi -f "$IMAGE:$GITHUB_SHA" >/dev/null 2>&1 || true

          # Layers come from, and go back to, a cache in the registry, so the base
          # image, compiled PHP extensions and installed packages are rebuilt only
          # when their inputs change.
          if [ "$BUILDER" = "podman" ]; then
            # Podman's registry cache takes a bare repository and derives its own tags.
            CMD=(podman build --layers
                 --file {{ $dockerfile }}
@if($target)
                 --target {{ $target }}
@endif
                 --build-arg "BUILD_ENV_HASH=$BUILD_ENV_HASH"
                 --secret id=dotenv,src=.env
                 --tag "$IMAGE:$GITHUB_SHA"
                 --tag "$IMAGE:latest"
                 .)
            CACHE=(--cache-from "$IMAGE" --cache-to "$IMAGE" --cache-ttl 168h)
          else
            CMD=(docker buildx build
                 --file {{ $dockerfile }}
@if($target)
                 --target {{ $target }}
@endif
                 --build-arg "BUILD_ENV_HASH=$BUILD_ENV_HASH"
                 --secret id=dotenv,src=.env
                 --tag "$IMAGE:$GITHUB_SHA"
                 --tag "$IMAGE:latest"
                 --provenance=false --load
                 .)
            CACHE=(--cache-from "type=registry,ref=$IMAGE:buildcache-{{ $environment }}"
                   --cache-to "type=registry,ref=$IMAGE:buildcache-{{ $environment }},mode=max")
          fi

          # The cache is best-effort: a registry that refuses the cache blobs must
          # not fail a deploy whose image is already built.
          if ! "${CMD[@]}" "${CACHE[@]}"; then
            if "$BUILDER" image inspect "$IMAGE:$GITHUB_SHA" >/dev/null 2>&1; then
              echo "::warning::The image was built, but exporting the build cache failed. Continuing without cached layers."
            else
              echo "::error::The image build failed."
              exit 1
            fi
          fi
@if($trivy)

      # ── Artifact security gate ─────────────────────────────────────────
      - name: 🚦 Trivy image scan ({{ $failOn }} gate)
        shell: bash
        run: |
          case "$(uname -m)" in aarch64|arm64) ARCH=ARM64 ;; *) ARCH=64bit ;; esac
          curl -sSfL "https://github.com/aquasecurity/trivy/releases/download/v0.74.0/trivy_0.74.0_Linux-${ARCH}.tar.gz" | tar -xz -C /tmp trivy
          # Scan the builder's own image store: no multi-GB `save` archive and no
          # second copy of the image on the runner's disk.
          if [ "$BUILDER" = "docker" ]; then
            /tmp/trivy image --timeout 20m --quiet --image-src docker --ignore-unfixed --severity {{ $failOn }} --exit-code 1 "$IMAGE:$GITHUB_SHA"
            exit 0
          fi

          # Trivy's Podman source ignores CONTAINER_HOST and looks for
          # $XDG_RUNTIME_DIR/podman/podman.sock, so a podman-remote runner links
          # the host's socket where Trivy looks.
          SOCKET_DIR="${RUNNER_TEMP:-/tmp}/trivy-podman"
          SOCKET="${CONTAINER_HOST:-}"
          SOCKET="${SOCKET#unix://}"
          SOCKET="${SOCKET#unix:}"
          if [ -z "$SOCKET" ] && [ -n "${XDG_RUNTIME_DIR:-}" ]; then
            SOCKET="$XDG_RUNTIME_DIR/podman/podman.sock"
          fi
          if [ -n "$SOCKET" ] && [ -S "$SOCKET" ]; then
            mkdir -p "$SOCKET_DIR/podman"
            ln -sfn "$SOCKET" "$SOCKET_DIR/podman/podman.sock"
            XDG_RUNTIME_DIR="$SOCKET_DIR" /tmp/trivy image --timeout 20m --quiet --image-src podman --ignore-unfixed --severity {{ $failOn }} --exit-code 1 "$IMAGE:$GITHUB_SHA"
          else
            # No socket to reuse (a tcp or ssh daemon): scan an archive instead,
            # so the gate still runs rather than being skipped.
            echo "::warning::No Podman socket found; scanning a saved image archive instead."
            mkdir -p "$SOCKET_DIR"
            ARCHIVE="$SOCKET_DIR/image.tar"
            trap 'rm -f "$ARCHIVE"' EXIT
            podman save --output "$ARCHIVE" "$IMAGE:$GITHUB_SHA"
            /tmp/trivy image --timeout 20m --quiet --input "$ARCHIVE" --ignore-unfixed --severity {{ $failOn }} --exit-code 1
          fi
@endif

      # ── Ship (only if every gate cleared) ──────────────────────────────
      - name: 🚀 Push image
        id: push
        shell: bash
        run: |
          if [ "$BUILDER" = "podman" ]; then
            podman push --digestfile digest "$IMAGE:$GITHUB_SHA"
            podman push "$IMAGE:latest"
            echo "ref=$IMAGE@$(cat digest)" >> "$GITHUB_OUTPUT"
          else
            docker push "$IMAGE:$GITHUB_SHA"
            docker push "$IMAGE:latest"
            REF=$(docker inspect --format='@{{index .RepoDigests 0}}' "$IMAGE:$GITHUB_SHA" 2>/dev/null || true)
            if [ -z "$REF" ]; then
              # The commit tag still names this build, but it is not the pinned
              # digest this pipeline promises to deploy, so say so.
              REF="$IMAGE:$GITHUB_SHA"
              echo "::warning::Could not read the pushed digest for $IMAGE:$GITHUB_SHA; deploying the commit tag instead."
            fi
            echo "ref=$REF" >> "$GITHUB_OUTPUT"
          fi
{{-- Build, optionally scan, and push the image — the same shape as
     cloud:deploy's build. One set of steps for GitHub-hosted runners (Docker
     with a docker-container BuildKit builder) and the Forgejo runner (a remote
     client of its Podman host via CONTAINER_HOST). Both read and write a layer
     cache in the registry. The push step exposes `ref` (image@digest) so the
     deploy job pins the immutable digest, never a mutable tag.

     Rendered views are ltrim()med, so this file must open with a line whose
     indentation doesn't matter — the YAML comment above.

     Expects: $dockerfile, $target (nullable), $trivy, $failOn, $registryUser,
     $registryPassword (GitHub expressions), and the parent's $environment. --}}
