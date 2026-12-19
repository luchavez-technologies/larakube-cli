{{-- The shared "Commons" services for Plex. Applied with `-n larakube-plex`.
     The plex-commons ConfigMap embeds the spec (self-describing — see plex:export).
     The admin Secret (plex-admin) and the plex-registry ConfigMap are managed by
     the CLI separately so re-running plex:init never rotates the password nor
     wipes tenant allocations. --}}
apiVersion: v1
kind: ConfigMap
metadata:
  name: plex-commons
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
data:
  commons.json: |
{!! $specJsonIndented !!}
@if(($spec['services']['postgres']['enabled'] ?? false))
---
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: postgres-data
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: {{ $spec['services']['postgres']['storage'] }}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: postgres
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  replicas: {{ in_array('postgres', $paused ?? [], true) ? 0 : 1 }}
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: postgres
  template:
    metadata:
      labels:
        app: postgres
      annotations:
        prometheus.io/scrape: "true"
        prometheus.io/port: "9187"
    spec:
      containers:
        - name: postgres
          image: {{ $spec['services']['postgres']['image'] }}
          ports:
            - containerPort: {{ $spec['services']['postgres']['port'] }}
@if(! empty($spec['services']['postgres']['max_connections']) || ! empty($spec['services']['postgres']['shared_buffers']))
          args:
@if(! empty($spec['services']['postgres']['max_connections']))
            - "-c"
            - "max_connections={{ $spec['services']['postgres']['max_connections'] }}"
@endif
@if(! empty($spec['services']['postgres']['shared_buffers']))
            - "-c"
            - "shared_buffers={{ $spec['services']['postgres']['shared_buffers'] }}"
@endif
@endif
          env:
            - name: POSTGRES_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: POSTGRES_PASSWORD
            - name: PGDATA
              value: /var/lib/postgresql/data/pgdata
          resources:
            requests:
              memory: "128Mi"
              cpu: "100m"
            limits:
              # Shared DB ceiling — raise via the spec's postgres.memory if it OOMs
              # (a Commons serving many tenant databases needs headroom).
              memory: "{{ $spec['services']['postgres']['memory'] }}"
              cpu: "{{ $spec['services']['postgres']['cpu'] ?? '500m' }}"
          readinessProbe:
            tcpSocket:
              port: {{ $spec['services']['postgres']['port'] }}
            initialDelaySeconds: 5
            periodSeconds: 10
          livenessProbe:
            tcpSocket:
              port: {{ $spec['services']['postgres']['port'] }}
            initialDelaySeconds: 15
            periodSeconds: 20
          volumeMounts:
            - name: data
              mountPath: /var/lib/postgresql/data
@if($withMonitoring ?? false)
        - name: postgres-exporter
          image: {{ \App\Enums\DatabaseDriver::POSTGRESQL->exporterImage() }}
          ports:
            - containerPort: 9187
          env:
            - name: POSTGRES_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: POSTGRES_PASSWORD
            - name: DATA_SOURCE_NAME
              value: "postgresql://postgres:$(POSTGRES_PASSWORD)@127.0.0.1:5432/postgres?sslmode=disable"
          resources:
            requests:
              memory: "32Mi"
              cpu: "25m"
            limits:
              memory: "64Mi"
              cpu: "100m"
@endif
      volumes:
        - name: data
          persistentVolumeClaim:
            claimName: postgres-data
---
{{-- See plans/active/commons-connection-pooling.md. Tenants always connect to
     `postgres.larakube-plex.svc.cluster.local` — that string is baked into
     ~20 tools — so THIS Service is what moves when pooling turns on, not a
     new hostname. The `postgres` Deployment/pod label above are untouched
     either way: kubectl exec-based admin paths (commonsAdminClient() et al.)
     target the Deployment by name, not the Service, so they already bypass
     the pool with no code changes needed. --}}
@php($pgPoolerEnabled = $spec['services']['postgres']['pooler']['enabled'] ?? false)
apiVersion: v1
kind: Service
metadata:
  name: postgres
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  selector:
    app: {{ $pgPoolerEnabled ? 'pgbouncer' : 'postgres' }}
  ports:
    - protocol: TCP
      port: {{ $spec['services']['postgres']['port'] }}
      targetPort: {{ $pgPoolerEnabled ? \App\Enums\DatabaseDriver::POSTGRESQL->poolerPort() : $spec['services']['postgres']['port'] }}
  type: ClusterIP
@if($pgPoolerEnabled)
---
{{-- Stable, always-direct route to the engine — for anything that must
     bypass the pool over the network rather than via kubectl exec (nothing
     needs this yet; it exists so the option doesn't require another
     migration later). --}}
apiVersion: v1
kind: Service
metadata:
  name: {{ \App\Enums\DatabaseDriver::POSTGRESQL->poolerPrimaryServiceName() }}
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  selector:
    app: postgres
  ports:
    - protocol: TCP
      port: {{ $spec['services']['postgres']['port'] }}
      targetPort: {{ $spec['services']['postgres']['port'] }}
  type: ClusterIP
---
{{-- edoburu/pgbouncer generates pgbouncer.ini from env vars at container
     start — no config file/Secret to author or keep in sync. auth_query
     (not userlist.txt) is what resolves per-TENANT client logins dynamically
     against live pg_shadow, since tenants are created on the fly by
     allocateDatabase() and a static file would need regenerating + a
     restart on every plex:join/{tool}:init. userlist.txt still gets exactly
     one entry, written automatically from DATABASE_URL: AUTH_USER's own
     credential, which PgBouncer needs to open its OWN backend connections
     to run auth_query in the first place — that entry is infrastructure the
     image manages, not a tenant list we maintain. --}}
apiVersion: apps/v1
kind: Deployment
metadata:
  name: pgbouncer
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  replicas: {{ in_array('pgbouncer', $paused ?? [], true) ? 0 : 1 }}
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: pgbouncer
  template:
    metadata:
      labels:
        app: pgbouncer
    spec:
      containers:
        - name: pgbouncer
          image: {{ \App\Enums\DatabaseDriver::POSTGRESQL->poolerImage() }}
          ports:
            - containerPort: {{ \App\Enums\DatabaseDriver::POSTGRESQL->poolerPort() }}
          env:
            - name: POSTGRES_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: POSTGRES_PASSWORD
            {{-- Trailing slash, no db name: DB_NAME parses empty, and the
                 image falls back to `*` — every tenant database routes
                 through this one entry rather than needing one per tenant. --}}
            {{-- '@' immediately before '{{' is Blade's own escape sequence
                 (@{{ prints a literal "{{" instead of evaluating it) — one
                 expression sidesteps that trap instead of leaving the pooler
                 pointed at un-interpolated template text. --}}
            - name: DATABASE_URL
              value: "postgresql://postgres:$(POSTGRES_PASSWORD){{ '@'.\App\Enums\DatabaseDriver::POSTGRESQL->poolerPrimaryServiceName().':'.$spec['services']['postgres']['port'] }}/"
            - name: LISTEN_PORT
              value: "{{ \App\Enums\DatabaseDriver::POSTGRESQL->poolerPort() }}"
            {{-- Postgres 17 (this image) defaults to scram-sha-256 password
                 encryption, not md5 — md5 here made PgBouncer's own backend
                 connection (as AUTH_USER) fail with "cannot do SCRAM
                 authentication: wrong password type", taking down every
                 tenant at once (confirmed live 2026-08-09, reverted within
                 minutes). scram-sha-256 also makes the image's entrypoint
                 store AUTH_USER's raw password in userlist.txt instead of a
                 pre-hashed md5 digest — required for it to complete either
                 side of a SCRAM exchange (PgBouncer→Postgres for its own
                 backend connection, and client→PgBouncer for auth_query'd
                 tenants, whose pg_shadow.passwd is also SCRAM-format). --}}
            - name: AUTH_TYPE
              value: "scram-sha-256"
            - name: AUTH_USER
              value: "postgres"
            - name: AUTH_QUERY
              value: "SELECT usename, passwd FROM pg_shadow WHERE usename=$1"
            - name: POOL_MODE
              value: "{{ $spec['services']['postgres']['pooler']['mode'] }}"
            - name: DEFAULT_POOL_SIZE
              value: "{{ $spec['services']['postgres']['pooler']['poolSize'] }}"
            - name: MAX_CLIENT_CONN
              value: "{{ $spec['services']['postgres']['pooler']['maxClients'] }}"
            {{-- Transaction mode drops session state between statements
                 (SET, LISTEN/NOTIFY, temp tables) unless prepared statements
                 are explicitly kept — see the plan's PgBouncer-specifics
                 section. Left at 0 this silently breaks anything relying on
                 protocol-level prepare. --}}
            - name: MAX_PREPARED_STATEMENTS
              value: "200"
            - name: ADMIN_USERS
              value: "postgres"
          resources:
            requests:
              memory: "20Mi"
              cpu: "25m"
            limits:
              memory: "64Mi"
              cpu: "200m"
          readinessProbe:
            tcpSocket:
              port: {{ \App\Enums\DatabaseDriver::POSTGRESQL->poolerPort() }}
            initialDelaySeconds: 5
            periodSeconds: 10
          livenessProbe:
            tcpSocket:
              port: {{ \App\Enums\DatabaseDriver::POSTGRESQL->poolerPort() }}
            initialDelaySeconds: 15
            periodSeconds: 20
@endif
@endif
@foreach(['mysql', 'mariadb'] as $engine)
@if(($spec['services'][$engine]['enabled'] ?? false))
---
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: {{ $engine }}-data
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: {{ $spec['services'][$engine]['storage'] }}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $engine }}
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  replicas: {{ in_array($engine, $paused ?? [], true) ? 0 : 1 }}
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: {{ $engine }}
  template:
    metadata:
      labels:
        app: {{ $engine }}
      annotations:
        prometheus.io/scrape: "true"
        prometheus.io/port: "9104"
    spec:
      containers:
        - name: {{ $engine }}
          image: {{ $spec['services'][$engine]['image'] }}
          ports:
            - containerPort: {{ $spec['services'][$engine]['port'] }}
          env:
            # Root creds the CLI uses to provision tenant DBs (commonsAdminClient).
            # MariaDB 11+ uses the `mariadb` binary; MySQL uses `mysql`. Both
            # engines honour MYSQL_ROOT_PASSWORD as the root password env var.
            - name: MYSQL_ROOT_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: MYSQL_ROOT_PASSWORD
          resources:
            requests:
              memory: "256Mi"
              cpu: "100m"
            limits:
              # Shared DB ceiling — raise via the spec's {{ $engine }}.memory if it OOMs.
              memory: "{{ $spec['services'][$engine]['memory'] }}"
              cpu: "{{ $spec['services'][$engine]['cpu'] ?? '500m' }}"
          readinessProbe:
            tcpSocket:
              port: {{ $spec['services'][$engine]['port'] }}
            initialDelaySeconds: 10
            periodSeconds: 10
          livenessProbe:
            tcpSocket:
              port: {{ $spec['services'][$engine]['port'] }}
            initialDelaySeconds: 30
            periodSeconds: 20
          volumeMounts:
            - name: data
              mountPath: /var/lib/mysql
@if($withMonitoring ?? false)
        - name: mysqld-exporter
          image: {{ \App\Enums\DatabaseDriver::MYSQL->exporterImage() }}
          args:
            - "--mysqld.username=root"
            - "--mysqld.address=127.0.0.1:3306"
            - "--config.my-cnf="
          ports:
            - containerPort: 9104
          env:
            - name: MYSQLD_EXPORTER_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: MYSQL_ROOT_PASSWORD
          resources:
            requests:
              memory: "32Mi"
              cpu: "25m"
            limits:
              memory: "64Mi"
              cpu: "100m"
@endif
      volumes:
        - name: data
          persistentVolumeClaim:
            claimName: {{ $engine }}-data
---
apiVersion: v1
kind: Service
metadata:
  name: {{ $engine }}
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  selector:
    app: {{ $engine }}
  ports:
    - protocol: TCP
      port: {{ $spec['services'][$engine]['port'] }}
      targetPort: {{ $spec['services'][$engine]['port'] }}
  type: ClusterIP
@endif
@endforeach
@if(($spec['services']['redis']['enabled'] ?? false))
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: redis
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  replicas: {{ in_array('redis', $paused ?? [], true) ? 0 : 1 }}
  selector:
    matchLabels:
      app: redis
  template:
    metadata:
      labels:
        app: redis
      annotations:
        prometheus.io/scrape: "true"
        prometheus.io/port: "9121"
    spec:
      initContainers:
        # Each app's own login, from the {{ \App\Services\Redis\RedisLogins::OWNER_SECRET }} Secret:
        # it may use only its own index and no admin commands. Logins added
        # while Valkey runs are applied live too; this rebuilds them on start.
        # The `{{ \App\Services\Redis\RedisLogins::ADMIN_USER }}` login is the LaraKube CLI's and the exporter's.
        # The open default login is switched off only once every tenant has a
        # login of its own; the LaraKube CLI records that in the same Secret.
        - name: acl-users
          image: {{ $spec['services']['redis']['image'] }}
          command: ["sh", "-c"]
          args:
            - |
              set -e
              : > /acl/users.acl
              if [ -n "${ADMIN_PASSWORD:-}" ]; then
                HASH=$(printf '%s' "$ADMIN_PASSWORD" | sha256sum | cut -d' ' -f1)
                echo "user {{ \App\Services\Redis\RedisLogins::ADMIN_USER }} on #${HASH} ~* &* +@all" >> /acl/users.acl
                if [ "$(cat /users/{{ \App\Services\Redis\RedisLogins::DEFAULT_KEY }} 2>/dev/null || true)" = "off" ]; then
                  echo "user default off" >> /acl/users.acl
                fi
              fi
              for PASSWORD_FILE in /users/*.password; do
                [ -f "$PASSWORD_FILE" ] || continue
                NAME=$(basename "$PASSWORD_FILE" .password)
                echo "$NAME" | grep -qE '^[a-z0-9][a-z0-9_-]{0,62}$' || continue
                DB=$(cat "/users/${NAME}.db" 2>/dev/null || true)
                echo "$DB" | grep -qE '^[0-9]+$' || continue
                HASH=$(printf '%s' "$(cat "$PASSWORD_FILE")" | sha256sum | cut -d' ' -f1)
                echo "user ${NAME} on #${HASH} ~* &* +@all -@admin db=${DB}" >> /acl/users.acl
              done
          env:
            - name: ADMIN_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: {{ \App\Services\Redis\RedisLogins::ADMIN_PASSWORD_KEY }}
                  optional: true
          volumeMounts:
            - name: acl
              mountPath: /acl
            - name: app-users
              mountPath: /users
      containers:
        - name: redis
          image: {{ $spec['services']['redis']['image'] }}
          command:
            - "redis-server"
            - "--aclfile"
            - "/acl/users.acl"
@if(! empty($spec['services']['redis']['maxclients']))
            - "--maxclients"
            - "{{ $spec['services']['redis']['maxclients'] }}"
@endif
@if(! empty($spec['services']['redis']['maxmemory_policy']))
            - "--maxmemory-policy"
            - "{{ $spec['services']['redis']['maxmemory_policy'] }}"
@endif
@if(! empty($spec['services']['redis']['timeout']))
            - "--timeout"
            - "{{ $spec['services']['redis']['timeout'] }}"
@endif
          volumeMounts:
            - name: acl
              mountPath: /acl
          ports:
            - containerPort: {{ $spec['services']['redis']['port'] }}
          resources:
            requests:
              memory: "32Mi"
              cpu: "50m"
            limits:
              memory: "{{ $spec['services']['redis']['memory'] }}"
              cpu: "{{ $spec['services']['redis']['cpu'] ?? '250m' }}"
          readinessProbe:
            tcpSocket:
              port: {{ $spec['services']['redis']['port'] }}
            initialDelaySeconds: 2
            periodSeconds: 5
            timeoutSeconds: 3
          livenessProbe:
            tcpSocket:
              port: {{ $spec['services']['redis']['port'] }}
            initialDelaySeconds: 10
            periodSeconds: 20
            timeoutSeconds: 3
            failureThreshold: 6
@if($withMonitoring ?? false)
        - name: redis-exporter
          image: {{ \App\Enums\CacheDriver::REDIS->exporterImage() }}
          ports:
            - containerPort: 9121
          env:
            - name: REDIS_ADDR
              value: "redis://127.0.0.1:6379"
            - name: REDIS_USER
              value: {{ \App\Services\Redis\RedisLogins::ADMIN_USER }}
            - name: REDIS_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: {{ \App\Services\Redis\RedisLogins::ADMIN_PASSWORD_KEY }}
                  optional: true
          resources:
            requests:
              memory: "16Mi"
              cpu: "25m"
            limits:
              memory: "32Mi"
              cpu: "50m"
@endif
      volumes:
        - name: acl
          emptyDir: {}
        - name: app-users
          secret:
            secretName: {{ \App\Services\Redis\RedisLogins::OWNER_SECRET }}
            optional: true
---
apiVersion: v1
kind: Service
metadata:
  name: redis
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  selector:
    app: redis
  ports:
    - protocol: TCP
      port: {{ $spec['services']['redis']['port'] }}
      targetPort: {{ $spec['services']['redis']['port'] }}
  type: ClusterIP
@endif
@if(($spec['services']['meilisearch']['enabled'] ?? false))
---
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: meilisearch-data
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: {{ $spec['services']['meilisearch']['storage'] }}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: meilisearch
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  replicas: {{ in_array('meilisearch', $paused ?? [], true) ? 0 : 1 }}
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: meilisearch
  template:
    metadata:
      labels:
        app: meilisearch
    spec:
      containers:
        - name: meilisearch
          image: {{ $spec['services']['meilisearch']['image'] }}
          ports:
            - containerPort: {{ $spec['services']['meilisearch']['port'] }}
          env:
            - name: MEILI_ENV
              value: production
            - name: MEILI_NO_ANALYTICS
              value: "true"
            - name: MEILI_MASTER_KEY
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: MEILI_MASTER_KEY
          resources:
            requests:
              memory: "256Mi"
              cpu: "100m"
            limits:
              memory: "{{ $spec['services']['meilisearch']['memory'] }}"
              cpu: "{{ $spec['services']['meilisearch']['cpu'] ?? '500m' }}"
          volumeMounts:
            - name: data
              mountPath: /meili_data
      volumes:
        - name: data
          persistentVolumeClaim:
            claimName: meilisearch-data
---
apiVersion: v1
kind: Service
metadata:
  name: meilisearch
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  selector:
    app: meilisearch
  ports:
    - protocol: TCP
      port: {{ $spec['services']['meilisearch']['port'] }}
      targetPort: {{ $spec['services']['meilisearch']['port'] }}
  type: ClusterIP
@endif
@if(($spec['services']['seaweedfs']['enabled'] ?? false))
---
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: seaweedfs-data
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: {{ $spec['services']['seaweedfs']['storage'] }}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: seaweedfs
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  replicas: {{ in_array('seaweedfs', $paused ?? [], true) ? 0 : 1 }}
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: seaweedfs
  template:
    metadata:
      labels:
        app: seaweedfs
      annotations:
        prometheus.io/scrape: "true"
        prometheus.io/port: "9333"
    spec:
      initContainers:
        # Without an -s3.config, SeaweedFS has NO S3 identities: it allows
        # anonymous access but REJECTS every SigV4-signed request with
        # "Signed request requires setting up SeaweedFS S3 authentication".
        # Since every S3 SDK signs once it is given credentials, that silently
        # broke uploads for every tool leasing a Commons bucket.
        # Built here from the plex-admin Secret so the keys never land in a
        # ConfigMap.
        # Once any identity exists, unsigned requests are refused, so an app's
        # Storage::url() links would never load. Buckets listed in the
        # {{ \App\Services\PlexService::PUBLIC_BUCKETS_CONFIGMAP }} ConfigMap get an anonymous
        # identity that may only read objects in those buckets: no listing, no
        # writes, and every other tenant's bucket stays private.
        # Each app's own key, from the {{ \App\Services\Storage\StorageLogins::OWNER_SECRET }} Secret,
        # may read, write and list only its own buckets. It may also set an object's ACL there
        # (WriteAcp): Laravel's S3 driver sends one with every upload, and SeaweedFS refuses the
        # upload without it.
        - name: s3-identities
          image: {{ $spec['services']['seaweedfs']['image'] }}
          command: ["sh", "-c"]
          args:
            - |
              set -e
              ANONYMOUS=""
              if [ -s /public/buckets ]; then
                ACTIONS=$(grep -E '^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$' /public/buckets | sed 's/.*/"Read:&"/' | tr '\n' ',' | sed 's/,$//')
                if [ -n "$ACTIONS" ]; then
                  ANONYMOUS=", { \"name\": \"anonymous\", \"actions\": [${ACTIONS}] }"
                fi
              fi
              APPS=""
              for ACCESS_FILE in /keys/*.access; do
                [ -f "$ACCESS_FILE" ] || continue
                BUCKET=$(basename "$ACCESS_FILE" .access)
                echo "$BUCKET" | grep -qE '^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$' || continue
                [ -f "/keys/${BUCKET}.secret" ] || continue
                ALLOWED="\"Read:${BUCKET}\", \"Write:${BUCKET}\", \"WriteAcp:${BUCKET}\", \"List:${BUCKET}\", \"Tagging:${BUCKET}\""
                # An app with several buckets lists the others in <bucket>.buckets, one per line.
                if [ -f "/keys/${BUCKET}.buckets" ]; then
                  for EXTRA in $(cat "/keys/${BUCKET}.buckets"); do
                    echo "$EXTRA" | grep -qE '^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$' || continue
                    ALLOWED="${ALLOWED}, \"Read:${EXTRA}\", \"Write:${EXTRA}\", \"WriteAcp:${EXTRA}\", \"List:${EXTRA}\", \"Tagging:${EXTRA}\""
                  done
                fi
                APPS="${APPS}, { \"name\": \"app-${BUCKET}\", \"credentials\": [ { \"accessKey\": \"$(cat "$ACCESS_FILE")\", \"secretKey\": \"$(cat "/keys/${BUCKET}.secret")\" } ], \"actions\": [${ALLOWED}] }"
              done
              cat > /s3/config.json <<JSON
              {
                "identities": [
                  {
                    "name": "larakube",
                    "credentials": [
                      { "accessKey": "${S3_ACCESS_KEY}", "secretKey": "${S3_SECRET_KEY}" }
                    ],
                    "actions": ["Admin", "Read", "Write", "List", "Tagging"]
                  }${ANONYMOUS}${APPS}
                ]
              }
              JSON
          env:
            - name: S3_ACCESS_KEY
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: S3_ACCESS_KEY
            - name: S3_SECRET_KEY
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: S3_SECRET_KEY
          volumeMounts:
            - name: s3-config
              mountPath: /s3
            - name: public-buckets
              mountPath: /public
            - name: app-keys
              mountPath: /keys
      containers:
        - name: seaweedfs
          image: {{ $spec['services']['seaweedfs']['image'] }}
          # All-in-one server with the S3 gateway enabled. S3 is in-cluster only
          # (ClusterIP) by default; tenants are isolated by their own bucket.
          # The master's own admin UI (9333) always binds too — only exposed
          # via Service/Ingress when admin_host is set (see below).
          {{-- Every bucket is its own collection with its own volumes. By default the volume
               count comes from free disk divided by the volume size (15 on a 15 GB disk), and a
               bucket's first write takes 7 of them, so a small Commons held two written buckets.
               One volume per growth step and a higher count ceiling fix that; volumes are sparse
               files, so the count doesn't reserve disk, and -volume.minFreeSpace still stops
               writes before the disk fills. --}}
          args: ["server", "-dir=/data", "-volume.max=200", "-s3", "-s3.config=/s3/config.json"]
          env:
            - name: WEED_MASTER_VOLUME_GROWTH_COPY_1
              value: "1"
          ports:
            - containerPort: {{ $spec['services']['seaweedfs']['port'] }}
            - containerPort: 9333
          resources:
            requests:
              memory: "256Mi"
              cpu: "100m"
            limits:
              memory: "{{ $spec['services']['seaweedfs']['memory'] }}"
              cpu: "{{ $spec['services']['seaweedfs']['cpu'] ?? '500m' }}"
          volumeMounts:
            - name: data
              mountPath: /data
            - name: s3-config
              mountPath: /s3
      volumes:
        - name: data
          persistentVolumeClaim:
            claimName: seaweedfs-data
        - name: s3-config
          emptyDir: {}
        - name: public-buckets
          configMap:
            name: {{ \App\Services\PlexService::PUBLIC_BUCKETS_CONFIGMAP }}
            optional: true
        - name: app-keys
          secret:
            secretName: {{ \App\Services\Storage\StorageLogins::OWNER_SECRET }}
            optional: true
---
apiVersion: v1
kind: Service
metadata:
  name: seaweedfs
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  selector:
    app: seaweedfs
  ports:
    - name: s3
      protocol: TCP
      port: {{ $spec['services']['seaweedfs']['port'] }}
      targetPort: {{ $spec['services']['seaweedfs']['port'] }}
    - name: master
      protocol: TCP
      port: 9333
      targetPort: 9333
  type: ClusterIP
@if(! empty($spec['services']['seaweedfs']['host']))
---
# Public S3 endpoint (so tenants can generate public file URLs via AWS_URL).
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: seaweedfs-s3
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
  annotations:
    traefik.ingress.kubernetes.io/router.entrypoints: websecure
    traefik.ingress.kubernetes.io/router.tls: "true"
@unless($isLocal ?? false)
    # Without this, Traefik serves its fallback self-signed cert on the public
    # S3 host — which browsers reject, breaking every presigned attachment URL
    # a tool hands out (locally the LaraKube Local CA covers it instead).
    traefik.ingress.kubernetes.io/router.tls.certresolver: letsencrypt
@endunless
spec:
  rules:
    - host: {{ $spec['services']['seaweedfs']['host'] }}
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: seaweedfs
                port:
                  number: {{ $spec['services']['seaweedfs']['port'] }}
  tls:
    - hosts:
        - {{ $spec['services']['seaweedfs']['host'] }}
@endif
@if(! empty($spec['services']['seaweedfs']['admin_host']))
---
# Master admin UI (port 9333) — separate from the S3 API host above. Only
# ever set for a LOCAL dev cluster (see ensurePublicHosts()): SeaweedFS's
# master UI has NO built-in authentication at all, and shows the whole
# cluster (all tenants' volumes), so exposing it on a real/shared Commons
# would let anyone who reaches the host browse everything with zero login.
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: seaweedfs-admin
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
  annotations:
    traefik.ingress.kubernetes.io/router.entrypoints: websecure
    traefik.ingress.kubernetes.io/router.tls: "true"
spec:
  rules:
    - host: {{ $spec['services']['seaweedfs']['admin_host'] }}
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: seaweedfs
                port:
                  number: 9333
  tls:
    - hosts:
        - {{ $spec['services']['seaweedfs']['admin_host'] }}
@endif
@endif
@if(($spec['services']['garage']['enabled'] ?? false))
---
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: garage-data
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: {{ $spec['services']['garage']['storage'] }}
---
# Single Commons-wide instance shared by every tenant (bucket-per-tenant
# isolation, like SeaweedFS) — single node, so replication_factor=1.
# No root_domain under [s3_api] (unlike the per-project version): the Commons
# is consumed path-style only (AWS_USE_PATH_STYLE_ENDPOINT=true, same as
# every other self-hosted S3 backend), and [s3_web] is omitted entirely since
# static-site bucket hosting isn't wired up for Commons tenants yet.
apiVersion: v1
kind: ConfigMap
metadata:
  name: garage-config
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
data:
  garage.toml: |
    metadata_dir = "/data/meta"
    data_dir = "/data/data"
    rpc_bind_addr = "[::]:3901"
    replication_factor = 1

    [s3_api]
    s3_region = "us-east-1"
    api_bind_addr = "[::]:3900"

    [admin]
    api_bind_addr = "0.0.0.0:3903"
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: garage
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  replicas: {{ in_array('garage', $paused ?? [], true) ? 0 : 1 }}
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: garage
  template:
    metadata:
      labels:
        app: garage
    spec:
      containers:
        - name: garage
          image: {{ $spec['services']['garage']['image'] }}
          args: ["/garage", "server"]
          env:
            - name: GARAGE_RPC_SECRET
              valueFrom:
                secretKeyRef:
                  name: plex-admin
                  key: GARAGE_RPC_SECRET
          ports:
            - name: s3
              containerPort: {{ $spec['services']['garage']['port'] }}
            - name: admin
              containerPort: 3903
          resources:
            requests:
              memory: "256Mi"
              cpu: "100m"
            limits:
              memory: "{{ $spec['services']['garage']['memory'] }}"
              cpu: "500m"
          volumeMounts:
            - name: config
              mountPath: /etc/garage.toml
              subPath: garage.toml
            - name: data
              mountPath: /data
      volumes:
        - name: config
          configMap:
            name: garage-config
        - name: data
          persistentVolumeClaim:
            claimName: garage-data
---
apiVersion: v1
kind: Service
metadata:
  name: garage
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  selector:
    app: garage
  ports:
    - name: s3
      protocol: TCP
      port: {{ $spec['services']['garage']['port'] }}
      targetPort: {{ $spec['services']['garage']['port'] }}
    - name: admin
      protocol: TCP
      port: 3903
      targetPort: 3903
  type: ClusterIP
@if(! empty($spec['services']['garage']['host']))
---
# Public S3 endpoint (so tenants can generate public file URLs via AWS_URL).
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: garage-s3
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
  annotations:
    traefik.ingress.kubernetes.io/router.entrypoints: websecure
    traefik.ingress.kubernetes.io/router.tls: "true"
spec:
  rules:
    - host: {{ $spec['services']['garage']['host'] }}
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: garage
                port:
                  number: {{ $spec['services']['garage']['port'] }}
  tls:
    - hosts:
        - {{ $spec['services']['garage']['host'] }}
@endif
@endif
@if(($spec['services']['headless-shell']['enabled'] ?? false))
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: headless-shell
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  replicas: {{ in_array('headless-shell', $paused ?? [], true) ? 0 : 1 }}
  selector:
    matchLabels:
      app: headless-shell
  template:
    metadata:
      labels:
        app: headless-shell
    spec:
      containers:
        - name: headless-shell
          image: {{ $spec['services']['headless-shell']['image'] }}
          {{-- No args: the image runs Chromium on 127.0.0.1:9223 and proxies
               it to 0.0.0.0:9222 itself. Passing --remote-debugging-* fights
               that entrypoint. --}}
          ports:
            - name: cdp
              containerPort: {{ $spec['services']['headless-shell']['port'] }}
          volumeMounts:
            - name: dshm
              mountPath: /dev/shm
          resources:
            requests:
              memory: 128Mi
              cpu: 50m
            limits:
              memory: "{{ $spec['services']['headless-shell']['memory'] }}"
              cpu: 500m
          readinessProbe:
            httpGet:
              path: /json/version
              port: {{ $spec['services']['headless-shell']['port'] }}
            initialDelaySeconds: 3
            periodSeconds: 10
          livenessProbe:
            httpGet:
              path: /json/version
              port: {{ $spec['services']['headless-shell']['port'] }}
            initialDelaySeconds: 5
            periodSeconds: 20
      volumes:
        {{-- /dev/shm defaults to 64Mi; Chromium crashes (SIGBUS) without more. --}}
        - name: dshm
          emptyDir:
            medium: Memory
            sizeLimit: 512Mi
---
apiVersion: v1
kind: Service
metadata:
  name: headless-shell
  labels:
    {{ \App\Support\Labels::MANAGED_BY }}: larakube
    {{ \App\Support\Labels::COMPONENT }}: plex
spec:
  type: ClusterIP
  selector:
    app: headless-shell
  ports:
    - name: cdp
      protocol: TCP
      port: {{ $spec['services']['headless-shell']['port'] }}
      targetPort: {{ $spec['services']['headless-shell']['port'] }}
@endif
