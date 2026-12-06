@php
    // Every name comes from ToolInstance (ADR 0021).
    $instance = ($instance ?? '') !== ''
        ? $instance
        : \App\Enums\ClusterTool::VAULTWARDEN->instanceSlugFromHost(\App\Data\ToolInstance::normalizeHost((string) $host));
    $names = \App\Data\ToolInstance::forInstance(\App\Enums\ClusterTool::VAULTWARDEN, $instance);
    $deploymentName = $names->deployment();
    $serviceName = $deploymentName;
    $secretName = $names->secret();
    $volume = $names->volume();
    $labels = '';
    foreach ($names->labels() as $key => $value) {
        $labels .= "\n    {$key}: {$value}";
    }
    $podLabels = str_replace("\n    ", "\n        ", $labels);
@endphp
apiVersion: v1
kind: Secret
metadata:
  name: {{ $secretName }}
  namespace: {{ $names->namespace() }}
  labels:{!! $labels !!}
type: Opaque
data:
  plain-token: {{ base64_encode($adminToken) }}
  admin-token: {{ base64_encode($hashedAdminToken ?? $adminToken) }}
@if(isset($databaseUrl) && $databaseUrl)
  VAULTWARDEN_DATABASE_URL: {{ base64_encode($databaseUrl) }}
@endif
---
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: {{ $volume }}
  namespace: {{ $names->namespace() }}
  labels:{!! $labels !!}
spec:
  accessModes: [ReadWriteOnce]
  resources:
    requests:
      storage: {{ $volumeSize($volume, '2Gi', true) }}
---
apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $deploymentName }}
  namespace: {{ $names->namespace() }}
  labels:{!! $labels !!}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: {{ $deploymentName }}
  template:
    metadata:
      labels:
        app: {{ $deploymentName }}
        instance: {{ $instance }}{!! $podLabels !!}
    spec:
      containers:
        - name: vaultwarden
          image: vaultwarden/server:1.37.5
          # Idle reading ~30Mi / 1m; requests only, so the capacity
          # guard counts it. No limit: a spike must not OOM-kill it.
          resources:
            requests:
              cpu: 10m
              memory: 48Mi
          ports:
            - containerPort: 80
              name: http
          env:
            # Vaultwarden derives its SSO callback (…/identity/connect/oidc-signin)
            # and other absolute URLs from DOMAIN — SSO fails without it.
            - name: DOMAIN
              value: "https://{{ $host }}"
            - name: ADMIN_TOKEN
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: admin-token
@if(isset($databaseUrl) && $databaseUrl)
            - name: DATABASE_URL
              valueFrom:
                secretKeyRef:
                  name: {{ $secretName }}
                  key: VAULTWARDEN_DATABASE_URL
@endif
            {{-- No `envFrom: secretRef` here — a synced Secret mirroring every
                 key stored in the cluster backend would inject every OTHER
                 tool's credentials into this container for no benefit. --}}
          volumeMounts:
            - name: vaultwarden-volume
              mountPath: /data
          startupProbe:
            httpGet:
              path: /
              port: 80
            periodSeconds: 10
            timeoutSeconds: 5
            failureThreshold: 30
          readinessProbe:
            httpGet:
              path: /
              port: 80
            initialDelaySeconds: 5
            periodSeconds: 5
          livenessProbe:
            httpGet:
              path: /
              port: 80
            initialDelaySeconds: 10
            periodSeconds: 10
      volumes:
        - name: vaultwarden-volume
          persistentVolumeClaim:
            claimName: {{ $volume }}
---
apiVersion: v1
kind: Service
metadata:
  name: {{ $serviceName }}
  namespace: {{ $names->namespace() }}
  labels:{!! $labels !!}
spec:
  selector:
    app: {{ $deploymentName }}
  ports:
    - protocol: TCP
      port: 80
      targetPort: 80
  type: ClusterIP
---
@include('k8s.vaultwarden.ingress')
