apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $deployName }}
  namespace: {{ $namespace ?? \App\Enums\ClusterTool::DIRECTUS->namespace() }}
  labels:
    app: {{ $deployName }}
@foreach($labels ?? [] as $key => $value)
    {{ $key }}: {{ $value }}
@endforeach
    app.kubernetes.io/component: data
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: {{ $deployName }}
  template:
    metadata:
      labels:
        app: {{ $deployName }}
@foreach($labels ?? [] as $key => $value)
        {{ $key }}: {{ $value }}
@endforeach
        app.kubernetes.io/component: data
    spec:
      containers:
        - name: directus
          image: directus/directus:12.7.0
          ports:
            - containerPort: 8055
              name: http
          env:
            - name: PUBLIC_URL
              value: "https://{{ $host }}"
            - name: SECRET
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: secret
            - name: KEY
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: key
            - name: ADMIN_EMAIL
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: admin-email
            - name: ADMIN_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: admin-password
            - name: DB_CLIENT
              value: "pg"
            - name: DB_HOST
              value: "postgres.{{ $plexNamespace }}.svc.cluster.local"
            - name: DB_PORT
              value: "5432"
            - name: DB_DATABASE
              value: "{{ $dbName }}"
            - name: DB_USER
              value: "{{ $dbName }}"
            - name: DB_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: db-password
            - name: CACHE_ENABLED
              value: "true"
            - name: CACHE_STORE
              value: "redis"
            - name: REDIS
              value: "redis://redis.{{ $plexNamespace }}.svc.cluster.local:6379/{{ $redisIndex }}"
            - name: STORAGE_LOCATIONS
              value: "s3"
            - name: STORAGE_S3_DRIVER
              value: "s3"
            - name: STORAGE_S3_KEY
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: s3-key
            - name: STORAGE_S3_SECRET
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: s3-secret
            - name: STORAGE_S3_BUCKET
              value: "{{ $bucket }}"
            - name: STORAGE_S3_ENDPOINT
              value: "http://seaweedfs.{{ $plexNamespace }}.svc.cluster.local:8333"
            - name: STORAGE_S3_FORCE_PATH_STYLE
              value: "true"
            - name: EMAIL_TRANSPORT
              valueFrom:
                secretKeyRef:
                  name: {{ $smtpSecretName }}
                  key: EMAIL_TRANSPORT
                  optional: true
            - name: EMAIL_SMTP_HOST
              valueFrom:
                secretKeyRef:
                  name: {{ $smtpSecretName }}
                  key: EMAIL_SMTP_HOST
                  optional: true
            - name: EMAIL_SMTP_PORT
              valueFrom:
                secretKeyRef:
                  name: {{ $smtpSecretName }}
                  key: EMAIL_SMTP_PORT
                  optional: true
            - name: EMAIL_SMTP_USER
              valueFrom:
                secretKeyRef:
                  name: {{ $smtpSecretName }}
                  key: EMAIL_SMTP_USER
                  optional: true
            - name: EMAIL_SMTP_PASSWORD
              valueFrom:
                secretKeyRef:
                  name: {{ $smtpSecretName }}
                  key: EMAIL_SMTP_PASSWORD
                  optional: true
            - name: EMAIL_FROM
              valueFrom:
                secretKeyRef:
                  name: {{ $smtpSecretName }}
                  key: EMAIL_FROM
                  optional: true
            - name: AUTH_PROVIDERS
@if ($authProviders === 'local')
              value: "local"
@else
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName }}
                  key: AUTH_PROVIDERS
@endif
            - name: AUTH_ZITADEL_DRIVER
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName }}
                  key: AUTH_ZITADEL_DRIVER
                  optional: true
            - name: AUTH_ZITADEL_CLIENT_ID
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName }}
                  key: AUTH_ZITADEL_CLIENT_ID
                  optional: true
            - name: AUTH_ZITADEL_CLIENT_SECRET
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName }}
                  key: AUTH_ZITADEL_CLIENT_SECRET
                  optional: true
            - name: AUTH_ZITADEL_ISSUER_URL
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName }}
                  key: AUTH_ZITADEL_ISSUER_URL
                  optional: true
            - name: AUTH_ZITADEL_SCOPE
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName }}
                  key: AUTH_ZITADEL_SCOPE
                  optional: true
            - name: AUTH_ZITADEL_IDENTIFIER_KEY
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName }}
                  key: AUTH_ZITADEL_IDENTIFIER_KEY
                  optional: true
            - name: AUTH_ZITADEL_ALLOW_PUBLIC_REGISTRATION
              valueFrom:
                secretKeyRef:
                  name: {{ $oidcSecretName }}
                  key: AUTH_ZITADEL_ALLOW_PUBLIC_REGISTRATION
                  optional: true
          startupProbe:
            httpGet:
              path: /server/ping
              port: 8055
            periodSeconds: 10
            timeoutSeconds: 5
            failureThreshold: 30
          readinessProbe:
            httpGet:
              path: /server/ping
              port: 8055
            initialDelaySeconds: 15
            periodSeconds: 10
            timeoutSeconds: 5
            failureThreshold: 6
          livenessProbe:
            httpGet:
              path: /server/ping
              port: 8055
            initialDelaySeconds: 30
            periodSeconds: 15
            timeoutSeconds: 5
          resources:
            requests:
              memory: 256Mi
              cpu: 100m
            limits:
              memory: 1Gi
              cpu: 1000m
---
apiVersion: v1
kind: Service
metadata:
  name: {{ $deployName }}
  namespace: {{ $namespace ?? \App\Enums\ClusterTool::DIRECTUS->namespace() }}
  labels:
    app: {{ $deployName }}
@foreach($labels ?? [] as $key => $value)
    {{ $key }}: {{ $value }}
@endforeach
spec:
  selector:
    app: {{ $deployName }}
  ports:
    - protocol: TCP
      port: 80
      targetPort: 8055
  type: ClusterIP
---
@include('k8s.directus.ingress', ['ingressName' => $deployName, 'serviceName' => $deployName, 'labels' => $labels ?? []])
