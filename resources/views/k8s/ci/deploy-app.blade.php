name: Deploy app

# Updates the app at {{ $deploy->host }} each time "{{ $publishName }}" publishes a version from {{ $branch }}.
# The key in {{ $deploy->secret }} can only update this app's own space on the server.
on:
  workflow_run:
    workflows: [ {!! json_encode($publishName, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !!} ]
    types: [ completed ]

permissions:
  contents: read
  actions: read
  packages: read

concurrency:
  group: deploy-{{ $deploy->host }}
  cancel-in-progress: false

jobs:
  deploy:
    name: Deploy
    if: {!! '${'."{ github.event.workflow_run.conclusion == 'success' && github.event.workflow_run.head_branch == '{$branch}' }}" !!}
    runs-on: ubuntu-latest
    timeout-minutes: 20
    env:
      APP_HOST: "{{ $deploy->host }}"
    steps:
      # The version is in the name of the job that published it; the image's digest is read from the
      # registry, so what is deployed is exactly what was published.
      - id: version
        name: Find the version that was published
        env:
          GH_TOKEN: $@{{ github.token }}
          RUN_ID: $@{{ github.event.workflow_run.id }}
        run: |
          set -euo pipefail
          stop() { echo "::error::$1"; exit 1; }
          tag=$(gh api "repos/$GITHUB_REPOSITORY/actions/runs/$RUN_ID/jobs" --paginate --jq '.jobs[].name' | sed -nE 's/^Publish (v[0-9]+\.[0-9]+\.[0-9]+)$/\1/p' | head -n 1)
          [ -n "$tag" ] || stop "The run that published has no job named \"Publish v1.2.3\", so its version is not known. Nothing was deployed."
          digest=$(curl -fsSI \
            -H "Authorization: Bearer $(printf %s "$GH_TOKEN" | base64 -w0)" \
            -H "Accept: application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json" \
            "https://ghcr.io/v2/{{ $imagePath }}/manifests/$tag" | tr -d '\r' | sed -nE 's/^[Dd]ocker-[Cc]ontent-[Dd]igest: *(sha256:[0-9a-f]{64})$/\1/p' | head -n 1) || stop "The registry does not answer for $tag. Nothing was deployed."
          [ -n "$digest" ] || stop "The registry has no image for $tag. Nothing was deployed."
          echo "tag=$tag" >> "$GITHUB_OUTPUT"
          echo "digest=$digest" >> "$GITHUB_OUTPUT"

      - uses: {!! 'actions/checkout@'.$checkout !!}
        with:
          persist-credentials: false
          ref: $@{{ github.event.workflow_run.head_sha }}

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
            --tag="$@{{ steps.version.outputs.tag }}" \
            --digest="$@{{ steps.version.outputs.digest }}" \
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
