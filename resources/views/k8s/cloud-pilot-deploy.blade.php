name: LaraKube Cloud Pilot (Deploy to {{ $environment }})

on:
  push:
    branches: [ "{{ $branch }}" ]
  workflow_dispatch:

# One deploy per environment at a time. Pushes made while one runs collapse to
# the newest commit instead of queueing a run each, and a running deploy is
# never cancelled halfway through a rollout.
concurrency:
  group: larakube-deploy-{{ $environment }}
  cancel-in-progress: false

env:
  REGISTRY_HOST: {!! $gha['registry_host'] !!}
  IMAGE_NAME: {!! $gha['image_name'] !!}
  REGISTRY_PROVIDER: {!! $gha['registry_provider'] !!}
  NAMESPACE: {{ $namespace }}

@php
    $github = ($gha['forge'] ?? 'github') === 'github';
    $wordpress = $config->framework === \App\Enums\AppFramework::WORDPRESS;
    $npm = $config->getPackageManager() === \App\Enums\PackageManager::NPM;
    $phpExtensions = implode(', ', array_unique(array_merge(['ctype', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pcre', 'pdo', 'session', 'tokenizer', 'xml', 'zip'], $config->getAllPhpExtensions())));
    $auditJob = $audit['gitleaks'] || $audit['semgrep'] || $audit['dependencyAudit'] || $audit['trivy'];
    // Workers roll out after the web pod is ready, and go back with it on a failure.
    $workers = [];
    foreach (['horizon', 'queues', 'reverb'] as $worker) {
        $feature = \App\Enums\LaravelFeature::fromPodName($worker);
        if ($feature && $config->hasFeature($feature, $environment)) {
            $workers[] = $worker;
        }
    }
    // The smoke test needs a public address, so it runs only once the environment has one.
    $publicUrl = $config->getHost($environment, 'web') ? $config->getAppUrl($environment) : null;
    $needs = array_values(array_filter([$auditJob ? 'audit' : null, $audit['withTests'] ? 'test' : null, 'build']));
@endphp
jobs:
@if($auditJob)
  # ── Security gates ───────────────────────────────────────────────────
  # Runs beside the tests and the image build instead of in front of them.
  # Nothing deploys until every job is green.
  audit:
    name: 🛡 Security audit
    runs-on: ubuntu-latest
    timeout-minutes: 30
@if($github)
    permissions:
      contents: read
@endif

    steps:
      - name: 🛰 Checkout repository
        uses: actions/checkout@v7
@if($audit['gitleaks'])
        with:
          # Full history: the secret scan reads commits, not just the working
          # tree, so a shallow clone would quietly narrow it to one commit.
          fetch-depth: 0
@endif
@if($audit['gitleaks'])

      {{-- The MIT-licensed Gitleaks binary rather than its Action wrapper,
           which demands a paid licence on organisation-owned repos. --}}
      - name: 🔑 Gitleaks (secret gate)
        shell: bash
        run: |
          case "$(uname -m)" in aarch64|arm64) ARCH=arm64 ;; *) ARCH=x64 ;; esac
          curl -sSfL "https://github.com/gitleaks/gitleaks/releases/download/v8.30.1/gitleaks_8.30.1_linux_${ARCH}.tar.gz" | tar -xz -C /tmp gitleaks
          /tmp/gitleaks git --redact --no-banner --exit-code=1 .
@endif
@if($audit['dependencyAudit'])

      - name: 🐘 Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '{{ $config->getPhpVersion()->value }}'
          coverage: none
          tools: composer:v2
@if(! $wordpress)

      - name: 🟢 Setup Node.js
        uses: actions/setup-node@v7
        with:
          node-version: '24'
@unless($npm)
          cache: '{{ $config->getPackageManager()->value }}'
@endunless
@unless($npm)
      {{-- npm audit reads package-lock.json alone, so npm projects skip the install. --}}

      - name: 🛠 Install Node dependencies
        run: {!! $config->getPackageManager()->installCommand() !!}
@endunless
@endif

      - name: 🧪 Dependency audit (Composer & NPM)
        run: |
          # Both read the lock files, so this job installs no PHP packages. Composer
          # audits installed packages unless told to read composer.lock instead.
          composer audit --locked
@if(! $wordpress)
          npm audit --audit-level={{ $audit['auditLevel'] }}
@endif
@endif
@if($audit['semgrep'])

      - name: 🛡 Semgrep (SAST, ERROR-only gate)
        run: |
          # GitHub-hosted runners ship pip; the Forgejo job image (Debian) does not.
          python3 -m pip --version >/dev/null 2>&1 || { apt-get update -qq && apt-get install -y -qq --no-install-recommends python3-pip; }
          python3 -m pip install --quiet --break-system-packages semgrep
          semgrep scan --config=auto --severity=ERROR --error
@endif
@if($audit['trivy'])

      {{-- The Trivy binary rather than trivy-action, which fetches Trivy by
           checking out its GitHub repo with the job token — a Forgejo token
           GitHub rejects. --}}
      - name: 📁 Trivy filesystem scan (non-blocking)
        shell: bash
        run: |
          case "$(uname -m)" in aarch64|arm64) ARCH=ARM64 ;; *) ARCH=64bit ;; esac
          curl -sSfL "https://github.com/aquasecurity/trivy/releases/download/v0.74.0/trivy_0.74.0_Linux-${ARCH}.tar.gz" | tar -xz -C /tmp trivy
          /tmp/trivy fs --timeout 20m --quiet --ignore-unfixed --exit-code 0 .
@endif

@endif
@if($audit['withTests'])
  # ── Tests ────────────────────────────────────────────────────────────
  # Its own job, so the suite runs while the image builds instead of before it.
  test:
    name: 🧪 Tests
    runs-on: ubuntu-latest
    timeout-minutes: 30
@if($github)
    permissions:
      contents: read
@endif

    steps:
      - name: 🛰 Checkout repository
        uses: actions/checkout@v7

      - name: 🐘 Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '{{ $config->getPhpVersion()->value }}'
          extensions: {{ $phpExtensions }}
          coverage: none
          tools: composer:v2

      - name: 📋 Cache Composer dependencies
        uses: actions/cache@v5
        with:
          path: vendor
          key: {!! $gha['composer_cache_key'] !!}
          restore-keys: composer-

      - name: 📦 Install Composer dependencies
        run: composer install --optimize-autoloader --no-interaction --no-progress --ignore-platform-reqs

      - name: 🛡 Create .env file (public/build vars only)
        env:
          BUILD_ENV: {!! $secrets['build_env'] ?? ('${'.'{ secrets.'.$upperEnv.'_BUILD_ENV }'.'}') !!}
        run: |
          touch .env
          {!! $publicEnvScript !!}
          if [ -n "$BUILD_ENV" ]; then
            printf '%s\n' "$BUILD_ENV" >> .env
          fi

      - name: 🧪 Application tests
        # The .env above holds public values only, and a stock phpunit.xml sets no APP_KEY. A throwaway
        # key made for this run lets the suite encrypt, with nothing committed for a secret scanner to flag.
        # Parallel when the app has paratest, which `php artisan test --parallel` needs.
        run: APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" php artisan test $([ -d vendor/brianium/paratest ] && echo --parallel)

@endif
  # ── Build & ship ─────────────────────────────────────────────────────
  build:
    name: 🔨 Build & Push
    runs-on: ubuntu-latest
@if($auditJob)
    # No image is built or pushed for a commit the security audit refused. The tests still run beside it.
    needs: [ audit ]
@endif
    # A warm build takes minutes. Anything near this cap means the layer cache
    # stopped matching, and failing says so instead of burning the runner.
    timeout-minutes: 60
@if($github)
    permissions:
      contents: read
      packages: write
@endif
    outputs:
      image_ref: {!! $gha['push_ref_output'] !!}

    steps:
      - name: 🛰 Checkout repository
        uses: actions/checkout@v7

      - name: 🔍 Resolve & Verify Secrets
        id: secrets
        run: |
          # Robust resolution for KUBECONFIG
          FINAL_KUBE="{!! $secrets['k_env'] !!}"

          if [ -z "$FINAL_KUBE" ]; then
            echo "::error::{{ $upperEnv }}_KUBECONFIG is missing! Run 'larakube cloud:configure {{ $environment }} --only=ci' locally."
            exit 1
          fi

          echo "✅ All secrets resolved successfully."

      - name: 🐘 Setup PHP
        uses: shivammathur/setup-php@v2
        with:
          php-version: '{{ $config->getPhpVersion()->value }}'
          extensions: {{ $phpExtensions }}
          coverage: none
          tools: composer:v2

      - name: 📋 Cache Composer dependencies
        uses: actions/cache@v5
        with:
          path: vendor
          key: {!! $gha['composer_cache_key'] !!}
          restore-keys: composer-

      - name: 📦 Install Composer dependencies
        run: composer install --optimize-autoloader --no-interaction --no-progress --ignore-platform-reqs

      - name: 🛡 Create .env file (public/build vars only)
        env:
          BUILD_ENV: {!! $secrets['build_env'] ?? ('${'.'{ secrets.'.$upperEnv.'_BUILD_ENV }'.'}') !!}
        run: |
          touch .env
          {!! $publicEnvScript !!}
          if [ -n "$BUILD_ENV" ]; then
            printf '%s\n' "$BUILD_ENV" >> .env
          fi
          KEYS=$(grep -E '^[A-Za-z_][A-Za-z0-9_]*=' .env | cut -d= -f1 || true)
          if [ -n "$KEYS" ]; then
            echo "Injected build-time env keys:"
            printf '  - %s\n' $KEYS
          else
            echo "No build-time env variables configured."
          fi
@if($config->usesWayfinder())

      - name: 🏎 Generate Wayfinder files
        run: php artisan wayfinder:generate --with-form
@endif

@include('k8s.ci.podman-build', [
    'dockerfile' => 'Dockerfile.php',
    'target' => 'deploy',
    'trivy' => $audit['trivy'],
    'failOn' => $audit['failOn'],
    'registryUser' => $gha['registry_provider'] === 'ghcr' ? $gha['actor'] : $gha['registry_user'],
    'registryPassword' => $gha['registry_provider'] === 'ghcr' ? $gha['token'] : $gha['registry_password'],
])

  # ── Deploy ───────────────────────────────────────────────────────────
  deploy:
    name: 🚀 Deploy
    runs-on: ubuntu-latest
    # A normal rollout takes a few minutes. The worst case is a slow web
    # rollout, its revert, the worker waits and the smoke test's retries.
    timeout-minutes: 30
    needs: [ {{ implode(', ', $needs) }} ]
@if($github)
    permissions:
      contents: read
@endif

    steps:
@include('k8s.ci.deploy-connect', ['history' => true])

      - name: 🔒 Verify runtime settings were pushed
        run: |
          # The app's runtime settings come only from `larakube dotenv:push`, run from a developer's own
          # machine (ADR 0041): secrets to the app Secret, everything else to its ConfigMap. This
          # workflow only builds and rolls out. Fail fast with the fix instead of letting every pod
          # CrashLoop on a missing envFrom source a few minutes from now.
          if ! kubectl get secret {{ $config->getSecretName() }} -n {{ $namespace }} >/dev/null 2>&1 && ! kubectl get secret {{ $config->getLegacySecretName() }} -n {{ $namespace }} >/dev/null 2>&1; then
            echo "::error::Runtime secrets missing in '{{ $namespace }}'. Run 'larakube dotenv:push {{ $environment }}' from your machine before deploying."
            exit 1
          fi
          if ! kubectl get configmap {{ $config->getConfigMapName() }} -n {{ $namespace }} >/dev/null 2>&1 && ! kubectl get configmap {{ $config->getLegacyConfigMapName() }} -n {{ $namespace }} >/dev/null 2>&1; then
            echo "::error::Runtime settings missing in '{{ $namespace }}'. Run 'larakube dotenv:push {{ $environment }}' from your machine before deploying."
            exit 1
          fi

      # ── Rollback safety net ────────────────────────────────────────────
      - name: 🔎 Capture the release that is live now
        shell: bash
        run: |
          # A previous run of this job wrote the annotation once its rollout
          # succeeded, so it names the commit behind the pods now serving.
          prev_commit=$(kubectl get deployment/{{ $podName }} -n "$NAMESPACE" -o jsonpath='{.metadata.annotations.larakube\.app/commit}' 2>/dev/null || true)
          prev_image=$(kubectl get deployment/{{ $podName }} -n "$NAMESPACE" -o jsonpath='{.spec.template.spec.containers[0].image}' 2>/dev/null || true)

          # Reverting the image is safe only when this release ships no schema
          # change: old code on a new schema is usually worse than the failure
          # being recovered from. Anything that cannot be proven counts as a
          # change, so the decision stays with a person.
          migrations=unknown
          if [ -n "$prev_commit" ] && git cat-file -e "${prev_commit}^{commit}" 2>/dev/null; then
            if git diff --quiet "$prev_commit" "$GITHUB_SHA" -- database/migrations; then
              migrations=no
            else
              migrations=yes
            fi
          fi

          {
            echo "PREV_COMMIT=$prev_commit"
            echo "PREV_IMAGE=$prev_image"
            echo "MIGRATIONS_CHANGED=$migrations"
          } >> "$GITHUB_ENV"

          echo "Live commit       : ${prev_commit:-unknown}"
          echo "Live image        : ${prev_image:-unknown}"
          echo "Schema migrations : $migrations"

          if [ "$migrations" = "yes" ]; then
            echo "Migrations in this release:"
            git --no-pager diff --name-only "$prev_commit" "$GITHUB_SHA" -- database/migrations | sed 's/^/  - /'
            if git --no-pager diff "$prev_commit" "$GITHUB_SHA" -- database/migrations | grep -Eq '^\+.*(dropColumn|dropTable|renameColumn|dropIfExists|->drop\()'; then
              echo "::warning::This release drops or renames columns or tables. The new pod starts beside the old one, so the old code briefly sees the new schema. Prefer expand and contract: add and backfill now, drop in a later release."
            fi
          fi

      - name: 🧾 Render manifests at the pushed digest
        shell: bash
        run: |
          # Without pipefail a broken `kubectl kustomize` would be hidden by sed,
          # and whatever partial output made it through would deploy.
          set -o pipefail

          # The namespace already exists (created at `cloud:configure` time), and
          # this runner holds a NAMESPACE-SCOPED credential, so the cluster-scoped
          # Namespace doc is dropped. The rest is split in three, so the web pod
          # rolls out and proves healthy before the workers are touched.
          workdir=$(mktemp -d)
          echo "MANIFEST_DIR=$workdir" >> "$GITHUB_ENV"

          cd .infrastructure/k8s/overlays/{{ $environment }}
          # How its addresses get HTTPS certificates, as `larakube dotenv:push` or `cloud:configure` recorded it.
          cert_method=$(kubectl get configmap larakube-deploy -n {{ $namespace }} -o jsonpath='{.data.certificate-method}' 2>/dev/null || true)
          kubectl kustomize . | sed "s|image: {{ $appName }}:{{ $environment }}-latest|image: {!! $gha['image_ref'] !!}|g;s|router.tls.certresolver: letsencrypt\$|router.tls.certresolver: ${cert_method:-letsencrypt}|" > "$workdir/rendered.yaml"

          touch "$workdir/infra.yaml" "$workdir/web.yaml" "$workdir/workers.yaml"
          awk -v out="$workdir" -v web="{{ $podName }}" -v workers=" {{ implode(' ', $workers) }} " '
            function flush() {
              if (doc != "" && !drop && file != "") { printf "---\n%s", doc >> (out "/" file) }
              doc = ""; drop = 0; kind = ""; name = ""; file = ""
            }
            /^---[ \t\r]*$/ { flush(); next }
            {
              doc = doc $0 "\n"
              if ($0 ~ /^kind:[ \t]+/) { kind = $0; sub(/^kind:[ \t]+/, "", kind); sub(/[ \t\r]+$/, "", kind) }
              if ($0 ~ /^  name:[ \t]+/) { name = $0; sub(/^  name:[ \t]+/, "", name); sub(/[ \t\r]+$/, "", name) }
              if (kind == "Namespace") { drop = 1 }
              else if (kind == "Deployment" && name == web) { file = "web.yaml" }
              else if ((kind == "Deployment" && name != "" && index(workers, " " name " ")) || kind == "CronJob") { file = "workers.yaml" }
              else if (kind != "") { file = "infra.yaml" }
            }
            END { flush() }
          ' "$workdir/rendered.yaml"

          if [ ! -s "$workdir/web.yaml" ]; then
            echo "::error::The rendered manifests hold no deployment/{{ $podName }}. Refusing to deploy a partial set."
            exit 1
          fi
          if ! grep -qF "{!! $gha['image_ref'] !!}" "$workdir/web.yaml"; then
            echo "::error::The pushed digest was not substituted into deployment/{{ $podName }}."
            exit 1
          fi

          # Every document but the Namespace must land in exactly one file, or a
          # splitter bug would quietly deploy an incomplete application.
          expected=$(awk '/^kind:/{n++} /^kind:[ \t]+Namespace[ \t\r]*$/{n--} END{print n+0}' "$workdir/rendered.yaml")
          actual=$(cat "$workdir/infra.yaml" "$workdir/web.yaml" "$workdir/workers.yaml" | awk '/^kind:/{n++} END{print n+0}')
          if [ "$expected" -ne "$actual" ]; then
            echo "::error::Splitting the manifests lost objects: $actual of $expected were written."
            exit 1
          fi
          for f in infra.yaml web.yaml workers.yaml; do
            echo "  $f: $(awk '/^kind:/{n++} END{print n+0}' "$workdir/$f") objects"
          done

      - name: 🧱 Apply supporting objects
        shell: bash
        run: |
          # Services, Ingresses, volumes and the rest first: an invalid manifest
          # fails here, before the running app is touched.
          if [ -s "$MANIFEST_DIR/infra.yaml" ]; then
            kubectl apply -f "$MANIFEST_DIR/infra.yaml"
          fi

      - name: 🚀 Roll out {{ $podName }}
        shell: bash
        run: |
          kubectl apply -f "$MANIFEST_DIR/web.yaml"

          if kubectl rollout status deployment/{{ $podName }} -n "$NAMESPACE" --timeout=420s; then
            # The next run reads this to decide whether a revert is safe.
            kubectl annotate deployment/{{ $podName }} -n "$NAMESPACE" "larakube.app/commit=$GITHUB_SHA" --overwrite >/dev/null
            exit 0
          fi

          echo "::error::deployment/{{ $podName }} did not become ready within 420s."
          if [ "$MIGRATIONS_CHANGED" = "no" ]; then
            echo "::warning::This release changes no migrations, so deployment/{{ $podName }} goes back to its previous revision."
            if kubectl rollout undo deployment/{{ $podName }} -n "$NAMESPACE" && kubectl rollout status deployment/{{ $podName }} -n "$NAMESPACE" --timeout=240s; then
              echo "::warning::The previous revision is serving again. This release is NOT live."
            else
              echo "::error::Going back to the previous revision did not become ready either. This needs a person now."
            fi
          else
            echo "::error::Schema migrations changed: $MIGRATIONS_CHANGED. deployment/{{ $podName }} was NOT reverted automatically."
            echo "::error::Check the new pod (kubectl -n $NAMESPACE logs deploy/{{ $podName }} --tail=200), then roll back with:"
            echo "::error::  kubectl -n $NAMESPACE rollout undo deployment/{{ $podName }}"
          fi
          exit 1
@if($workers !== [])

      - name: ⚙️ Roll out workers
        shell: bash
        run: |
          kubectl apply -f "$MANIFEST_DIR/workers.yaml"

          failed=0
@foreach($workers as $worker)
          kubectl rollout status deployment/{{ $worker }} -n "$NAMESPACE" --timeout=240s || failed=1
@endforeach

          if [ "$failed" -eq 0 ]; then
@foreach($workers as $worker)
            kubectl annotate deployment/{{ $worker }} -n "$NAMESPACE" "larakube.app/commit=$GITHUB_SHA" --overwrite >/dev/null
@endforeach
            exit 0
          fi

          echo "::error::A worker did not become ready. deployment/{{ $podName }} is already on the new release."
          if [ "$MIGRATIONS_CHANGED" = "no" ]; then
            echo "::warning::Sending the workers back to their previous revision."
@foreach($workers as $worker)
            kubectl rollout undo deployment/{{ $worker }} -n "$NAMESPACE" || true
@endforeach
          else
            echo "::error::Schema migrations changed: $MIGRATIONS_CHANGED. The workers were NOT reverted automatically. To roll back:"
@foreach($workers as $worker)
            echo "::error::  kubectl -n $NAMESPACE rollout undo deployment/{{ $worker }}"
@endforeach
          fi
          exit 1
@else

      - name: ⚙️ Apply scheduled jobs
        shell: bash
        run: |
          if [ -s "$MANIFEST_DIR/workers.yaml" ]; then
            kubectl apply -f "$MANIFEST_DIR/workers.yaml"
          fi
@endif
@if($publicUrl)

      - name: 🩺 Smoke test the live site
        id: smoke
        shell: bash
        env:
          PUBLIC_URL: {{ $publicUrl }}
        run: |
          http_code() {
            local code
            code=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 "$1" 2>/dev/null) || true
            echo "${code:-000}"
          }

          # A rollout only proves the pod passed its probe inside the cluster.
          # Ask through the public route too, and give the ingress a moment.
@if($wordpress)
          path=/
@else
          path=/up
@endif
          code=000
          reachable=0
          for attempt in 1 2 3 4 5 6 7 8 9 10; do
            code=$(http_code "$PUBLIC_URL$path")
            echo "attempt $attempt: GET $PUBLIC_URL$path -> $code"
            if [ "$code" != "000" ]; then reachable=1; fi
            case "$code" in 2??|3??|401|403|404) break ;; esac
            sleep 10
          done

          if [ "$reachable" -eq 0 ]; then
            # A runner that cannot reach the site says nothing about the deploy.
            echo "::warning::The runner could not reach $PUBLIC_URL at all, so the smoke test is inconclusive."
            exit 0
          fi
          case "$code" in
            3??|401|403)
              echo "::notice::$PUBLIC_URL answers $code (a sign-in or redirect in front of the app), so only the route was checked."
              exit 0
              ;;
@if($wordpress)
            2??) echo "::notice::Smoke test passed." ;;
@else
            # 404: an app made before Laravel 11 may have no /up; the home page below still counts.
            2??|404) ;;
@endif
            *)
              echo "::error::$PUBLIC_URL$path answered $code after the rollout."
              exit 1
              ;;
          esac
@unless($wordpress)

          # /up only proves the framework booted. The home page touches the
          # database, cache and views, so a broken release shows up there.
          home=$(http_code "$PUBLIC_URL/")
          echo "GET $PUBLIC_URL/ -> $home"
          case "$home" in
            2??|3??|401|403) echo "::notice::Smoke test passed." ;;
            *)
              echo "::error::$PUBLIC_URL/ answered $home after a healthy rollout."
              exit 1
              ;;
          esac
@endunless
@endif

      - name: 📋 Deployment summary
        if: always()
        shell: bash
        run: |
          {
            echo "## {{ $environment }} deploy"
            echo ""
            echo "| | |"
            echo "|---|---|"
            echo "| Commit | \`$GITHUB_SHA\` |"
            echo "| New image | \`{!! $gha['image_ref'] !!}\` |"
            echo "| Previous image | \`${PREV_IMAGE:-unknown}\` |"
            echo "| Previous commit | \`${PREV_COMMIT:-unknown}\` |"
            echo "| Schema migrations changed | \`${MIGRATIONS_CHANGED:-unknown}\` |"
            echo ""
            echo "Roll back to the previous revision:"
            echo ""
            echo '```bash'
            echo "kubectl -n $NAMESPACE rollout undo deployment/{{ $podName }}"
@foreach($workers as $worker)
            echo "kubectl -n $NAMESPACE rollout undo deployment/{{ $worker }}"
@endforeach
            echo '```'
          } >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
