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
          # A version is made once and never again. So when the list of versions cannot be read, stop:
          # guessing would publish over a version that exists.
          set -euo pipefail
          stop() { echo "::error::$1"; exit 1; }
          number='^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$'
          auth="Authorization: Bearer $(printf %s "$TOKEN" | base64 -w0)"
          url="https://ghcr.io/v2/{{ $imagePath }}/tags/list?n=1000"
          tags=''
          page=1
          while [ -n "$url" ]; do
            code=$(curl -sS -o page.json -D head.txt -w '%{http_code}' -H "$auth" "$url") || stop "GitHub's package list does not answer. Nothing was built. Try again later."
            # No package yet: this is its first version.
            if [ "$code" = 404 ] && [ "$page" = 1 ]; then break; fi
            [ "$code" = 200 ] || stop "GitHub's package list answered $code. Nothing was built."
            tags+=$(jq -er '(.tags // []) | if type == "array" then join("\n") else error("no list") end' page.json)$'\n' || stop "GitHub's package list cannot be read. Nothing was built."
            next=$(tr -d '\r' < head.txt | sed -nE 's/^[Ll]ink: *<([^>]+)>; *rel="?next"?.*/\1/p')
            case "$next" in
              '') url='' ;;
              /v2/{{ $imagePath }}/*) url="https://ghcr.io$next" ;;
              *) stop "GitHub's package list has a next page that is not this package's." ;;
            esac
            page=$((page + 1))
          done
          latest=$(printf '%s' "$tags" | grep -E "$number" | sort -V | tail -n 1 || true)
          if [ -n "$WANTED" ]; then
            tag="v${WANTED#v}"
            [[ "$tag" =~ $number ]] || stop "Use a version like v1.2.0."
            if printf '%s' "$tags" | grep -qxF "$tag"; then stop "$tag exists already. Pick another version."; fi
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
