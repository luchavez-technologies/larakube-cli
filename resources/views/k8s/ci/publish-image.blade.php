name: Publish image

# Push a version tag, such as v1.2.0, to build the app's image and publish it to this repo's packages.
on:
  push:
    tags: [ "v*", "[0-9]*" ]

permissions:
  contents: read
  packages: write
  id-token: write
  attestations: write

concurrency:
  group: publish-image-$@{{ github.ref }}
  cancel-in-progress: false

jobs:
  publish:
    runs-on: ubuntu-latest
    timeout-minutes: 60
    steps:
      - uses: actions/checkout@v7
        with:
          persist-credentials: false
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
          images: ghcr.io/$@{{ github.repository }}
          flavor: latest=false
          tags: type=ref,event=tag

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

      - id: name
        run: echo "image=ghcr.io/${GITHUB_REPOSITORY,,}" >> "$GITHUB_OUTPUT"

      # Proves which commit and workflow built the image.
      - uses: actions/attest-build-provenance@v4
        with:
          subject-name: $@{{ steps.name.outputs.image }}
          subject-digest: $@{{ steps.build.outputs.digest }}
