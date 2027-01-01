{{-- Folded into the config-checksum so a template-text-only edit still rolls
     the CronJob's next Job — the script lives in the manifest, not a mounted
     file, so nothing else would notice a change. --}}
@php
    $__tplHash = substr(hash_file('sha256', resource_path('views/k8s/backup/cronjob.blade.php')), 0, 12);

    // Rendered from InteractsWithBackup::backupVolumeTargets() so the schedule
    // and `backup:run` can never disagree about what is worth keeping.
    $secrets = $secrets ?? [];
    $namespaces = collect($volumes)->pluck('namespace')->push('larakube-plex')->unique()->sort()->values();
    $secretNamespaces = collect($secrets)->pluck('namespace')->unique()->sort()->values();
    $isSqlite = fn (array $v): bool => isset($v['sqlite'], $v['claim'], $v['mountPath'], $v['selector']);
    $sqliteNamespaces = collect($volumes)->filter($isSqlite)->pluck('namespace')->unique()->sort()->values();

    $pruneAfterDays = $pruneAfterDays ?? 0;
@endphp
apiVersion: v1
kind: ServiceAccount
metadata:
  name: larakube-backup
  namespace: larakube-shared
---
# The job streams dumps out through `kubectl exec` rather than mounting the six
# ReadWriteOnce volumes it would otherwise need — that would pin the job to one
# node and couple it to every tool's storage layout.
#
# The cost is this permission set. `pods/exec` is effectively root inside those
# pods, so it is scoped by RoleBinding to only the namespaces that actually hold
# backed-up data, and to no others.
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRole
metadata:
  labels:
    larakube.app/backup-access: "true"
  name: larakube-backup
rules:
  - apiGroups: [""]
    resources: ["pods"]
    verbs: ["get", "list"]
  - apiGroups: [""]
    resources: ["pods/exec"]
    verbs: ["create"]
  - apiGroups: ["apps"]
    resources: ["deployments", "statefulsets"]
    verbs: ["get", "list"]
@foreach($namespaces as $ns)
---
apiVersion: rbac.authorization.k8s.io/v1
kind: RoleBinding
metadata:
  labels:
    larakube.app/backup-access: "true"
  name: larakube-backup
  namespace: {{ $ns }}
roleRef:
  apiGroup: rbac.authorization.k8s.io
  kind: ClusterRole
  name: larakube-backup
subjects:
  - kind: ServiceAccount
    name: larakube-backup
    namespace: larakube-shared
@endforeach
@if($sqliteNamespaces->isNotEmpty())
---
# A volume holding live SQLite databases is archived from a short-lived helper
# pod on the app's node (SqliteSnapshot), so the job may create and delete
# pods, only in the namespaces that hold such a volume.
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRole
metadata:
  labels:
    larakube.app/backup-access: "true"
  name: larakube-backup-helper
rules:
  - apiGroups: [""]
    resources: ["pods"]
    verbs: ["create", "delete", "patch"]
@foreach($sqliteNamespaces as $ns)
---
apiVersion: rbac.authorization.k8s.io/v1
kind: RoleBinding
metadata:
  labels:
    larakube.app/backup-access: "true"
  name: larakube-backup-helper
  namespace: {{ $ns }}
roleRef:
  apiGroup: rbac.authorization.k8s.io
  kind: ClusterRole
  name: larakube-backup-helper
subjects:
  - kind: ServiceAccount
    name: larakube-backup
    namespace: larakube-shared
@endforeach
@endif
@if($secrets !== [])
---
# Read access to exactly the app Secrets that hold install-time keys (n8n's
# encryption key and the like), by name, in the namespaces that hold them.
apiVersion: rbac.authorization.k8s.io/v1
kind: ClusterRole
metadata:
  labels:
    larakube.app/backup-access: "true"
  name: larakube-backup-secrets
rules:
  - apiGroups: [""]
    resources: ["secrets"]
    resourceNames: [{!! collect($secrets)->pluck('name')->unique()->sort()->map(fn ($n) => '"'.$n.'"')->implode(', ') !!}]
    verbs: ["get"]
@foreach($secretNamespaces as $ns)
---
apiVersion: rbac.authorization.k8s.io/v1
kind: RoleBinding
metadata:
  labels:
    larakube.app/backup-access: "true"
  name: larakube-backup-secrets
  namespace: {{ $ns }}
roleRef:
  apiGroup: rbac.authorization.k8s.io
  kind: ClusterRole
  name: larakube-backup-secrets
subjects:
  - kind: ServiceAccount
    name: larakube-backup
    namespace: larakube-shared
@endforeach
@endif
---
apiVersion: batch/v1
kind: CronJob
metadata:
  name: larakube-backup
  namespace: larakube-shared
  labels:
    app: larakube-backup
  annotations:
    # Read back when an app install refreshes this CronJob, so the refresh
    # keeps the operator's choice.
    larakube.app/prune-after-days: "{{ $pruneAfterDays }}"
spec:
  schedule: "{{ $schedule }}"
  # Without this, Kubernetes interprets the schedule in the
  # kube-controller-manager's timezone — UTC on essentially every cluster. A
  # "3am" backup then lands mid-morning for anyone east of London, running
  # pg_dump and a multi-megabyte upload straight through their business hours.
  # Requires Kubernetes >= 1.27.
  timeZone: "{{ $timezone }}"
  # Two concurrent backups would interleave dumps into one corrupt archive.
  concurrencyPolicy: Forbid
  successfulJobsHistoryLimit: 1
  failedJobsHistoryLimit: 3
  jobTemplate:
    spec:
      backoffLimit: 2
      template:
        metadata:
          annotations:
            {{ \App\Support\Labels::CONFIG_CHECKSUM }}: "{{ substr(hash('sha256', $schedule.$timezone.$__tplHash.json_encode($volumes).json_encode($secrets).json_encode($skipDatabases ?? []).json_encode($ownerLookup ?? []).$pruneAfterDays), 0, 16) }}"
        spec:
          restartPolicy: OnFailure
          serviceAccountName: larakube-backup
          volumes:
            - name: work
              emptyDir: {}
          initContainers:
            # Every step runs LaraKube's backup-tools image (docker/backup-tools/).
            #
            # Dump. kubectl reaches each tool's own pod, so pg_dump and tar run
            # where the data already is.
            - name: dump
              image: {{ \App\Support\BackupTools::IMAGE }}
              command:
                - /bin/bash
                - -c
                - |
                  set -euo pipefail
                  cd /work

                  # Every stage reads this. Generating the stamp at upload time
                  # instead would name the prefix an hour after the dumps it
                  # holds, and two stages could disagree about where they are.
                  date +%Y-%m-%d-%H%M%S > STAMP
                  echo "› backup $(cat STAMP)"

                  echo "› databases ({{ $dbDriver }})"
                  DBS=$(kubectl exec deploy/{{ $dbService }} -n larakube-plex -c {{ $dbService }} -- \
                    sh -c {!! escapeshellarg($dbListCommand) !!})

                  if [ -z "$DBS" ]; then
                    echo "no databases found — refusing to upload an empty backup" >&2
                    exit 1
                  fi

                  # Databases of rented spaces whose renters back them up into their own storage.
                  SKIP_DBS={!! escapeshellarg(' '.implode(' ', $skipDatabases ?? []).' ') !!}
                  for db in $DBS; do
                    db=$(echo "$db" | tr -d '\r')
                    [ -z "$db" ] && continue
                    case "$SKIP_DBS" in *" $db "*) echo "  $db (backed up by its renter)"; continue ;; esac
                    echo "  $db"
                    CMD=$(printf '%s' {!! escapeshellarg($dbDumpTemplate) !!} | sed "s|__DB__|$db|g")
                    kubectl exec deploy/{{ $dbService }} -n larakube-plex -c {{ $dbService }} -- \
                      sh -c "$CMD" | gzip > "db-$db.sql.gz"
                    # A dump that exits 0 having written nothing is a real
                    # failure mode; treat a stub file as one.
                    [ "$(stat -c%s "db-$db.sql.gz")" -ge 100 ] || { echo "dump of $db is empty" >&2; exit 1; }
                  done

                  # A volume target is archived on its own terms: one that
                  # cannot be reached is recorded in MISSING and skipped, and
                  # the rest of the run continues.
                  #
                  # This list is frozen at `backup:schedule` time, so a tool
                  # renamed afterwards points at a Deployment that no longer
                  # exists. Aborting the whole run on the first such target is
                  # how one rename cost three consecutive nights of backups —
                  # databases already dumped, nothing uploaded, and the only
                  # symptom a Failed Job nobody was watching. Now the archive
                  # still lands, the manifest names what is absent from it, and
                  # the Job still fails so the alarm is real.
                  echo "› volumes"
                  : > MISSING
                  : > PAUSED
                  # Archive through a helper pod on the app's node that copies each
                  # live SQLite database with SQLite's online backup. Arguments:
                  # namespace, pod, app selector, pod manifest and script (base64).
                  sqlite_helper_archive() {
                    local ns=$1 pod=$2 sel=$3 node rc=0
                    node=$(kubectl get pods -n "$ns" -l "$sel" --field-selector=status.phase=Running -o jsonpath='{.items[0].spec.nodeName}')
                    [ -n "$node" ] || { echo "no running pod for $sel" >&2; return 1; }
                    kubectl delete pod "$pod" -n "$ns" --ignore-not-found --wait=true >&2 || true
                    echo "$4" | base64 -d | sed "s/__NODE__/$node/" | kubectl apply -f - >&2 || return 1
                    if kubectl wait --for=condition=Ready "pod/$pod" -n "$ns" --timeout=180s >&2; then
                      kubectl exec "pod/$pod" -n "$ns" -- bash -c "$(echo "$5" | base64 -d)" || rc=1
                    else
                      rc=1
                    fi
                    kubectl delete pod "$pod" -n "$ns" --ignore-not-found --wait=false >&2 || true
                    return $rc
                  }
@foreach($volumes as $v)
                  echo "  {{ $v['name'] }}"
                  # A paused app has no pod to archive from; its data is in the
                  # backups taken before it was paused. Named, not failed.
                  if [ "$(kubectl get {{ $v['kind'] ?? 'deploy' }} {{ $v['deployment'] }} -n {{ $v['namespace'] }} -o jsonpath='{.spec.replicas}' 2>/dev/null || true)" = "0" ]; then
                    echo "    paused, skipped"
                    echo "{{ $v['name'] }}" >> PAUSED
@if($isSqlite($v))
                  elif sqlite_helper_archive {{ $v['namespace'] }} {{ \App\Support\SqliteSnapshot::podName($v['claim']) }} {!! escapeshellarg($v['selector']) !!} \
                       {{ base64_encode((string) json_encode(\App\Support\SqliteSnapshot::helperPod($v, '__NODE__'))) }} \
                       {{ base64_encode(\App\Support\SqliteSnapshot::archiveScript($v['paths'], $v['sqlite'])) }} > "vol-{{ $v['name'] }}.tar.gz" 2> "err-{{ $v['name'] }}"; then
@else
                  elif kubectl exec {{ $v['kind'] ?? 'deploy' }}/{{ $v['deployment'] }} -n {{ $v['namespace'] }} -c {{ $v['container'] }} -- \
                       tar czf - -C {{ dirname($v['paths'][0]) }} {{ implode(' ', array_map('basename', $v['paths'])) }} > "vol-{{ $v['name'] }}.tar.gz" 2> "err-{{ $v['name'] }}"; then
@endif
                    [ "$(stat -c%s "vol-{{ $v['name'] }}.tar.gz")" -ge 50 ] && ARCHIVED=yes || ARCHIVED=no
                  else
                    ARCHIVED=no
                  fi
                  if [ "$ARCHIVED" = no ]; then
                    echo "    ✗ {{ $v['name'] }}: $(tr '\n' ' ' < "err-{{ $v['name'] }}" | tail -c 200)" >&2
                    rm -f "vol-{{ $v['name'] }}.tar.gz"
                    echo "{{ $v['name'] }}" >> MISSING
                  fi
                  rm -f "err-{{ $v['name'] }}"
@endforeach

                  echo "› keys"
@foreach($secrets as $sec)
                  echo "  {{ $sec['name'] }}"
                  if kubectl get secret {{ $sec['name'] }} -n {{ $sec['namespace'] }} -o json > "sec-{{ $sec['name'] }}.json" 2>/dev/null \
                       && [ "$(stat -c%s "sec-{{ $sec['name'] }}.json")" -ge 20 ] \
                       && grep -q '"data"' "sec-{{ $sec['name'] }}.json"; then
                    chmod 600 "sec-{{ $sec['name'] }}.json"
                  else
                    rm -f "sec-{{ $sec['name'] }}.json"
@unless($sec['optional'] ?? false)
                    echo "    ✗ {{ $sec['name'] }}: could not read" >&2
                    echo "{{ $sec['name'] }}" >> MISSING
@endunless
                  fi
@endforeach

                  if [ -s MISSING ]; then
                    echo "⚠ incomplete — could not archive: $(tr '\n' ' ' < MISSING)" >&2
                  else
                    rm -f MISSING
                  fi

                  ls -lh db-*.sql.gz vol-*.tar.gz sec-*.json 2>/dev/null || true
              volumeMounts:
                - name: work
                  mountPath: /work
              resources:
                requests: { memory: 128Mi, cpu: 100m }
                limits: { memory: 1Gi, cpu: 1000m }
            # Encrypt. Its own step so the passphrase is only in this container.
            #
            # This is not an isolation boundary: every container here shares the
            # same emptyDir, so the plaintext dumps are visible to all of them
            # until this step replaces them. The boundary that matters is that
            # nothing unencrypted is ever uploaded.
            - name: encrypt
              image: {{ \App\Support\BackupTools::IMAGE }}
              command:
                - /bin/sh
                - -c
                - |
                  set -eu
                  cd /work
                  for f in db-*.sql.gz vol-*.tar.gz sec-*.json; do
                    [ -e "$f" ] || continue
                    openssl enc -aes-256-cbc -pbkdf2 -salt -pass "env:PASSPHRASE" \
                      -in "$f" -out "$f.enc"
                    rm -f "$f"
                  done
                  ls -lh ./*.enc
              env:
                - name: PASSPHRASE
                  valueFrom:
                    secretKeyRef: { name: larakube-backup-config, key: passphrase }
              volumeMounts:
                - name: work
                  mountPath: /work
              resources:
                requests: { memory: 64Mi, cpu: 100m }
                limits: { memory: 512Mi, cpu: 1000m }
          containers:
            # Upload only. No plaintext dump exists by this point.
            - name: upload
              image: {{ \App\Support\BackupTools::IMAGE }}
              command:
                - /bin/sh
                - -c
                - |
                  set -eu
                  cd /work
                  PREFIX="larakube/$(cat STAMP)"
                  ITEMS=""

                  for f in ./*.enc; do
                    f="${f#./}"
                    base="${f%.enc}"
                    case "$base" in
                      db-*)  KIND=database; NAME="${base#db-}";  NAME="${NAME%.sql.gz}" ;;
                      vol-*) KIND=volume;   NAME="${base#vol-}"; NAME="${NAME%.tar.gz}" ;;
                      sec-*) KIND=secret;   NAME="${base#sec-}"; NAME="${NAME%.json}" ;;
                      *) continue ;;
                    esac
                    aws --endpoint-url "$ENDPOINT" --no-progress s3 cp "$f" "s3://$BUCKET/$PREFIX/$f"
@foreach($ownerLookup ?? ['  OWNER=""'] as $line)
                  {!! $line !!}
@endforeach
                    ITEMS="$ITEMS{\"kind\":\"$KIND\",\"name\":\"$NAME\",\"object\":\"$f\",\"bytes\":$(stat -c%s "$f")$OWNER},"
                  done

                  # Volume targets the dump stage could not reach. Named in
                  # the manifest so a restore can see what this archive is NOT
                  # a complete copy of, rather than discovering it mid-recovery.
                  MISSED=""
                  if [ -f MISSING ]; then
                    while IFS= read -r m; do
                      [ -n "$m" ] && MISSED="$MISSED\"$m\","
                    done < MISSING
                  fi

                  # LAST, and only if every object above landed: the manifest is
                  # the commit marker. Without it this prefix is invisible to
                  # backup:list and refused by backup:restore, which is exactly
                  # what a half-uploaded backup should be.
                  # Paused apps: skipped on purpose, named so a restore knows.
                  PAUSE=""
                  if [ -f PAUSED ]; then
                    while IFS= read -r p; do
                      [ -n "$p" ] && PAUSE="$PAUSE\"$p\","
                    done < PAUSED
                  fi

                  printf '{"version":1,"taken_at":"%s","engine":"%s","items":[%s],"missing":[%s],"paused":[%s]}' \
                    "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "{{ $dbDriver }}" "${ITEMS%,}" "${MISSED%,}" "${PAUSE%,}" > manifest.json
                  aws --endpoint-url "$ENDPOINT" --no-progress s3 cp manifest.json "s3://$BUCKET/$PREFIX/manifest.json"
                  echo "stored s3://$BUCKET/$PREFIX/ ($(echo "$ITEMS" | tr -cd ',' | wc -c) objects)"

@if($pruneAfterDays > 0)
                  # Prune LAST and only after this run's own manifest is safely
                  # uploaded — never risk deleting older archives before a
                  # newer one is confirmed to exist. Age-based only: a real
                  # GFS (daily/weekly/monthly) policy is `backup:prune`, run
                  # separately by choice, not folded in here.
                  echo "› pruning backups older than {{ $pruneAfterDays }}d"
                  # Plain arithmetic: the image's date (BusyBox) reads no "N days ago".
                  CUTOFF_EPOCH=$(( $(date -u +%s) - {{ (int) $pruneAfterDays }} * 86400 ))
                  PREFIXES=$(aws --endpoint-url "$ENDPOINT" --no-progress s3api list-objects-v2 \
                    --bucket "$BUCKET" --prefix "larakube/" --delimiter "/" \
                    --query 'CommonPrefixes[].Prefix' --output text 2>/dev/null || true)
                  [ "$PREFIXES" = "None" ] && PREFIXES=""
                  for p in $PREFIXES; do
                    STAMP_NAME=$(basename "$p")
                    [ "$STAMP_NAME" = "$(cat STAMP)" ] && continue
                    STAMP_ISO=$(echo "$STAMP_NAME" | sed -E 's/^([0-9]{4}-[0-9]{2}-[0-9]{2})-([0-9]{2})([0-9]{2})([0-9]{2})$/\1 \2:\3:\4/')
                    STAMP_EPOCH=$(date -u -d "$STAMP_ISO" +%s 2>/dev/null || echo 0)
                    if [ "$STAMP_EPOCH" -gt 0 ] && [ "$STAMP_EPOCH" -lt "$CUTOFF_EPOCH" ]; then
                      echo "  deleting $p"
                      aws --endpoint-url "$ENDPOINT" --no-progress s3 rm "s3://$BUCKET/$p" --recursive >/dev/null \
                        || echo "    ✗ failed to delete $p" >&2
                    fi
                  done
@endif

                  # Fail AFTER the upload, never before it. An incomplete backup
                  # in the bucket beats no backup at all, but the Job must still
                  # go red — a silent partial is how a gap survives unnoticed
                  # until the restore that needed it.
                  if [ -f MISSING ]; then
                    echo "INCOMPLETE — not in this backup: $(tr '\n' ' ' < MISSING)" >&2
                    exit 1
                  fi
              env:
                - name: ENDPOINT
                  valueFrom:
                    secretKeyRef: { name: larakube-backup-config, key: endpoint }
                - name: BUCKET
                  valueFrom:
                    secretKeyRef: { name: larakube-backup-config, key: bucket }
                - name: AWS_ACCESS_KEY_ID
                  valueFrom:
                    secretKeyRef: { name: larakube-backup-config, key: access-key }
                - name: AWS_SECRET_ACCESS_KEY
                  valueFrom:
                    secretKeyRef: { name: larakube-backup-config, key: secret-key }
                - name: AWS_DEFAULT_REGION
                  valueFrom:
                    secretKeyRef: { name: larakube-backup-config, key: region }
                # From aws-cli 2.23 the client sends x-amz-checksum-crc32 by
                # default, which R2 and B2 reject with an opaque error.
                - name: AWS_REQUEST_CHECKSUM_CALCULATION
                  value: "when_required"
                - name: AWS_RESPONSE_CHECKSUM_VALIDATION
                  value: "when_required"
              volumeMounts:
                - name: work
                  mountPath: /work
              resources:
                requests: { memory: 64Mi, cpu: 50m }
                limits: { memory: 512Mi, cpu: 500m }
