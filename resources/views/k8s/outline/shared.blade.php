apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $deploymentName ?? 'notes-outline' }}
  namespace: {{ $namespace ?? ($names?->namespace() ?? \App\Enums\ClusterTool::OUTLINE->namespace()) }}
  labels:
    app: {{ $deploymentName ?? 'notes-outline' }}
@foreach($labels ?? [] as $key => $value)
    {{ $key }}: {{ $value }}
@endforeach
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: {{ $deploymentName ?? 'notes-outline' }}
  template:
    metadata:
      labels:
        app: {{ $deploymentName ?? 'notes-outline' }}
@foreach($labels ?? [] as $key => $value)
        {{ $key }}: {{ $value }}
@endforeach
    spec:
      containers:
        - name: outline
          image: outlinewiki/outline:1.9.2
          ports:
            - containerPort: 3000
              name: http
          env:
            - name: NODE_ENV
              value: production
            - name: SECRET_KEY
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName ?? 'notes-secrets' }}
                  key: secret-key
            - name: UTILS_SECRET
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName ?? 'notes-secrets' }}
                  key: utils-secret
            - name: DB_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName ?? 'notes-secrets' }}
                  key: db-password
            - name: DATABASE_URL
              value: "postgres://{{ $dbUser ?? 'outline' }}:$(DB_PASSWORD)@postgres.{{ $plexNamespace }}.svc.cluster.local:5432/{{ $dbName ?? 'outline' }}"
            - name: REDIS_URL
              value: "redis://redis.{{ $plexNamespace }}.svc.cluster.local:6379/{{ $redisIndex }}"
            - name: REDIS_COLLABORATION_URL
              value: "redis://redis.{{ $plexNamespace }}.svc.cluster.local:6379/{{ $redisIndex }}"
            # Outline only forces 1 worker process when REDIS_COLLABORATION_URL
            # is absent — since it's set above, pin this explicitly or throng
            # forks one Node process per CPU core and OOMKills this 512Mi pod.
            - name: WEB_CONCURRENCY
              value: "1"
            - name: URL
              value: "https://{{ $host }}"
            - name: PORT
              value: "3000"
            - name: FORCE_HTTPS
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName ?? 'notes-outline-oidc' }}
                  key: FORCE_HTTPS
                  optional: true
            - name: ENABLE_UPDATES
              value: "false"
            - name: DEFAULT_LANGUAGE
              value: en_US
            - name: FILE_STORAGE
              value: s3
            - name: AWS_ACCESS_KEY_ID
              value: "{{ $s3AccessKey }}"
            - name: AWS_SECRET_ACCESS_KEY
              value: "{{ $s3SecretKey }}"
            - name: AWS_REGION
              value: us-east-1
            - name: AWS_S3_UPLOAD_BUCKET_NAME
              value: "{{ $s3Bucket }}"
            - name: AWS_S3_UPLOAD_BUCKET_URL
              value: "{{ $s3Endpoint }}"
            - name: AWS_S3_ACL
              value: private
            - name: AWS_S3_FORCE_PATH_STYLE
              value: "true"
            - name: FILE_STORAGE_UPLOAD_MAX_SIZE
              value: "26214400"
            - name: PGSSLMODE
              value: disable
            - name: OIDC_CLIENT_ID
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName ?? 'notes-outline-oidc' }}
                  key: OIDC_CLIENT_ID
                  optional: true
            - name: OIDC_CLIENT_SECRET
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName ?? 'notes-outline-oidc' }}
                  key: OIDC_CLIENT_SECRET
                  optional: true
            - name: OIDC_AUTH_URI
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName ?? 'notes-outline-oidc' }}
                  key: OIDC_AUTH_URI
                  optional: true
            - name: OIDC_TOKEN_URI
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName ?? 'notes-outline-oidc' }}
                  key: OIDC_TOKEN_URI
                  optional: true
            - name: OIDC_USERINFO_URI
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName ?? 'notes-outline-oidc' }}
                  key: OIDC_USERINFO_URI
                  optional: true
            - name: OIDC_DISPLAY_NAME
              value: "SSO"
            - name: OIDC_SCOPES
              value: "openid profile email"
          # Outline runs 100+ migrations on first boot — some are data backfills
          # that take tens of seconds each — and only binds :3000 afterward. A
          # startupProbe holds liveness/readiness off until it's up so the slow
          # migration run can't be SIGKILLed mid-flight (the CrashLoop cause).
          # failureThreshold 60 x 10s = up to 10 min of first-boot runway.
          startupProbe:
            httpGet:
              path: /_health
              port: 3000
            periodSeconds: 10
            timeoutSeconds: 5
            failureThreshold: 60
          readinessProbe:
            httpGet:
              path: /_health
              port: 3000
            periodSeconds: 10
            timeoutSeconds: 5
            failureThreshold: 3
          livenessProbe:
            httpGet:
              path: /_health
              port: 3000
            periodSeconds: 15
            timeoutSeconds: 5
            failureThreshold: 3
          resources:
            requests:
              memory: 256Mi
              cpu: 100m
            limits:
              memory: 512Mi
              cpu: 250m
---
apiVersion: v1
kind: Service
metadata:
  name: {{ $serviceName ?? 'notes' }}
  labels:
@foreach($labels ?? [] as $key => $value)
    {{ $key }}: {{ $value }}
@endforeach
  namespace: {{ $namespace ?? ($names?->namespace() ?? \App\Enums\ClusterTool::OUTLINE->namespace()) }}
spec:
  selector:
    app: {{ $deploymentName ?? 'notes-outline' }}
  ports:
    - protocol: TCP
      port: 80
      targetPort: 3000
  type: ClusterIP
---
@include('k8s.outline.ingress')
