name: Publish image

@if($branch)
# Every push to {{ $branch }} builds a new version of the app's image and publishes it as {{ $image }}.
# Versions count up from the latest one: v0.0.1, v0.0.2 and so on. To pick the number, such as v1.0.0,
# run this workflow from the Actions tab and type it in.
on:
  push:
    branches: [ "{{ $branch }}" ]
  workflow_dispatch:
    inputs:
      version:
        description: Version, such as v1.0.0. Leave it empty for the next one.
        required: false
  repository_dispatch:
    types: [ larakube-publish ]
@else
# Push a version tag, such as v1.2.0, to build the app's image and publish it as {{ $image }}.
on:
  push:
    tags: [ "v*", "[0-9]*" ]
@endif

permissions:
  contents: read
  packages: write
  id-token: write
  attestations: write

@if($branch)
env:
  BRANCH: "{{ $branch }}"

@endif
concurrency:
@if($branch)
  # One at a time, so two pushes never get the same number.
  group: publish-image
@else
  group: publish-image-$@{{ github.ref }}
@endif
  cancel-in-progress: false

jobs:
  version:
    runs-on: ubuntu-latest
    timeout-minutes: 5
    outputs:
      tag: $@{{ steps.pick.outputs.tag }}
    steps:
@if($branch)
      - id: pick
        env:
          WANTED: $@{{ inputs.version || github.event.client_payload.version }}
          TOKEN: $@{{ secrets.GITHUB_TOKEN }}
        run: |
          tags=$(curl -fsS -H "Authorization: Bearer $(printf %s "$TOKEN" | base64 -w0)" "https://ghcr.io/v2/{{ $imagePath }}/tags/list?n=10000" | jq -r '.tags[]?' || true)
          latest=$(printf '%s\n' "$tags" | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1 || true)
          if [ -n "$WANTED" ]; then
            tag="v${WANTED#v}"
            if ! printf '%s' "$tag" | grep -Eq '^v[0-9]+\.[0-9]+\.[0-9]+$'; then echo "::error::Use a version like v1.2.0."; exit 1; fi
            if printf '%s\n' "$tags" | grep -qxF "$tag"; then echo "::error::$tag exists already. Pick another version."; exit 1; fi
          elif [ -z "$latest" ]; then
            tag=v0.0.1
          else
            IFS=. read -r major minor patch <<< "${latest#v}"
            tag="v$major.$minor.$((patch + 1))"
          fi
          echo "tag=$tag" >> "$GITHUB_OUTPUT"
@else
      - id: pick
        run: echo "tag=$GITHUB_REF_NAME" >> "$GITHUB_OUTPUT"
@endif

  publish:
    # LaraKube Cloud reads the version from this name.
    name: Publish $@{{ needs.version.outputs.tag }}
    needs: version
    runs-on: ubuntu-latest
    timeout-minutes: 60
@if($deploy ?? null)
    outputs:
      digest: $@{{ steps.build.outputs.digest }}
@endif
    steps:
      - uses: actions/checkout@v7
        with:
          persist-credentials: false
@if($branch)
          ref: $@{{ github.event_name == 'push' && github.sha || env.BRANCH }}
@endif
@if($config->framework->isPhp())

      - uses: shivammathur/setup-php@v2
        with:
          php-version: '{{ $config->getPhpVersion()->value }}'
          extensions: {{ implode(', ', array_unique(['ctype', 'dom', 'fileinfo', 'filter', 'hash', 'mbstring', 'openssl', 'pcre', 'pdo', 'session', 'tokenizer', 'xml', 'zip', ...$config->getAllPhpExtensions()])) }}
          coverage: none
          tools: composer:v2

      - name: Install Composer packages
        run: composer install{{ $devPackages ? '' : ' --no-dev' }} --optimize-autoloader --no-interaction --no-progress --ignore-platform-reqs

      # Only the frontend build reads this file. It never ends up in the image.
      - name: Prepare the build settings
        run: |
          touch .env.example
          grep -v '^APP_KEY=' .env.example > .env || true
          echo "APP_KEY=base64:$(openssl rand -base64 32)" >> .env
@elseif($config->framework->bakesEnvIntoBuild())

      # The site's public values are built into its pages. They come from the repo's .env.production,
      # then from this repo's GitHub variables named {{ implode('* or ', $config->framework->publicEnvPrefixes()) }}*, which win.
      # Only the build reads this file. It never ends up in the image.
      - name: Prepare the build settings
        env:
          REPO_VARIABLES: $@{{ toJSON(vars) }}
        run: |
          touch .env.production
          cp .env.production .env.build
          echo "$REPO_VARIABLES" | jq -r 'to_entries[] | select(.key | test("^({{ implode('|', $config->framework->publicEnvPrefixes()) }})")) | "\(.key)=\(.value | @@json)"' >> .env.build
@endif

      - uses: docker/setup-buildx-action@v4

      - uses: docker/login-action@v4
        with:
          registry: ghcr.io
          username: $@{{ github.actor }}
          password: $@{{ secrets.GITHUB_TOKEN }}

      - id: meta
        uses: docker/metadata-action@v6
        with:
          images: {{ $image }}
          flavor: latest=false
          tags: type=raw,value=$@{{ needs.version.outputs.tag }}

      - id: build
        uses: docker/build-push-action@v7
        with:
          context: .
          file: {{ $dockerfile }}
@if(($target ?? 'deploy') !== false)
          target: {{ $target ?? 'deploy' }}
@endif
          platforms: linux/amd64
          push: true
          tags: $@{{ steps.meta.outputs.tags }}
          labels: $@{{ steps.meta.outputs.labels }}
          cache-from: type=gha
          cache-to: type=gha,mode=max
@if($config->framework->isPhp())
          build-args: BUILD_ENV_HASH=$@{{ github.sha }}
          secret-files: dotenv=./.env
@elseif($config->framework->bakesEnvIntoBuild())
          build-args: BUILD_ENV_HASH=$@{{ hashFiles('.env.build') }}
          secret-files: dotenv=./.env.build
@endif

      # Proves which commit and workflow built the image. GitHub keeps this record for public repos only
      # (private ones need GitHub Enterprise), and refusing it would fail the build.
      - uses: actions/attest-build-provenance@v4
        if: $@{{ !github.event.repository.private }}
        with:
          subject-name: {{ $image }}
          subject-digest: $@{{ steps.build.outputs.digest }}
@if($deploy ?? null)

  # Updates the app at {{ $deploy->host }} to the version just built. The key in {{ $deploy->secret }} can
  # only update this app's own space on the server.
  deploy:
    name: Deploy $@{{ needs.version.outputs.tag }}
    needs: [ version, publish ]
    runs-on: ubuntu-latest
    timeout-minutes: 20
    permissions:
      contents: read
    concurrency:
      group: deploy-{{ $deploy->host }}
      cancel-in-progress: false
    env:
      APP_HOST: "{{ $deploy->host }}"
    steps:
      - uses: actions/checkout@v7
        with:
          persist-credentials: false
@if($branch)
          ref: $@{{ github.event_name == 'push' && github.sha || env.BRANCH }}
@endif

      - name: Install the LaraKube CLI
        run: |
          curl -fsSL -o "$RUNNER_TEMP/larakube" "https://github.com/luchavez-technologies/larakube-cli/releases/download/{{ $deploy->cliVersion }}/larakube-linux-x64"
          echo "{{ $deploy->cliSha256 }}  $RUNNER_TEMP/larakube" | sha256sum --check --strict
          chmod +x "$RUNNER_TEMP/larakube"
          echo "$RUNNER_TEMP" >> "$GITHUB_PATH"

      - name: Use the deploy key
        env:
          DEPLOY_KUBECONFIG: {!! '${'.'{ secrets.'.$deploy->secret.' }'.'}' !!}
        run: |
          if [ -z "$DEPLOY_KUBECONFIG" ]; then
            echo "::error::The secret {{ $deploy->secret }} is missing. Turn on deploying from GitHub again in LaraKube Cloud."
            exit 1
          fi
          mkdir -p "$HOME/.kube"
          ( umask 077 && printf '%s\n' "$DEPLOY_KUBECONFIG" > "$HOME/.kube/config" )

      - name: Package this version
        run: |
          larakube app:package \
            --repository="{{ $image }}" \
            --tag="$@{{ needs.version.outputs.tag }}" \
            --digest="$@{{ needs.publish.outputs.digest }}" \
            --output="$RUNNER_TEMP/package"

      - name: Update the app
        run: |
          larakube app:update production \
            --path="$RUNNER_TEMP/package" \
            --domain="$APP_HOST" \
            --context="$(kubectl config current-context)" \
            --no-interaction

      - name: Wait for the new version to start
        run: |
          failed=0
          for deployment in $(kubectl get deployments -l "{{ \App\Support\Labels::TOOL }}={{ $deploy->slug }},{{ \App\Support\Labels::INSTANCE }}={{ \LaraKube\AppSchema\AppSpec::instanceSlugFromHost($deploy->host) }}" -o name); do
            kubectl rollout status "$deployment" --timeout=420s || failed=1
          done
          if [ "$failed" -ne 0 ]; then
            echo "::error::The new version was applied but didn't start. Kubernetes keeps the old pods running until new ones are ready. Check the app's logs, then push a fix."
            exit 1
          fi

      - name: Check the app answers
        run: |
          for attempt in 1 2 3 4 5 6; do
            if curl -fsS -o /dev/null --max-time 10 "https://$APP_HOST{{ $config->framework?->healthProbePath() ?? '/' }}"; then
              echo "✅ $APP_HOST answers."
              exit 0
            fi
            sleep 10
          done
          echo "::error::$APP_HOST did not answer after the update."
          exit 1
@endif
