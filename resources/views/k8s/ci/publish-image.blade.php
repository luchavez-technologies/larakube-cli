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
          target: deploy
          platforms: linux/amd64
          push: true
          tags: $@{{ steps.meta.outputs.tags }}
          labels: $@{{ steps.meta.outputs.labels }}
          cache-from: type=gha
          cache-to: type=gha,mode=max
@if($config->framework->isPhp())
          build-args: BUILD_ENV_HASH=$@{{ github.sha }}
          secret-files: dotenv=./.env
@endif

      # Proves which commit and workflow built the image.
      - uses: actions/attest-build-provenance@v4
        with:
          subject-name: {{ $image }}
          subject-digest: $@{{ steps.build.outputs.digest }}
