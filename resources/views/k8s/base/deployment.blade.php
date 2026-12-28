apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $config->getServerVariation()->getPodName($config) }}
  annotations:
    # Restart when laravel-secrets or laravel-config change, e.g. after OpenBao rotates the database password.
    reloader.stakater.com/auto: "true"
spec:
  replicas: {{ $config->getReplicas($environment ?? 'local', 'web') }}
  strategy:
@if($config->hasDatabase(\App\Enums\DatabaseDriver::SQLITE))
    # SQLite is one file, so only one pod may have it open: stop the old pod first.
    type: Recreate
@else
    # Start the new pod and wait until it's ready before stopping the old one: no gap on a
    # deploy, a dotenv:push or a rotated database password. The storage PVC is shared the
    # same way Horizon already shares it (same node for ReadWriteOnce, any node for NFS).
    type: RollingUpdate
    rollingUpdate:
      maxSurge: 1
      maxUnavailable: 0
@endif
  selector:
    matchLabels:
      app: {{ $config->getServerVariation()->getPodName($config) }}
  template:
    metadata:
      labels:
        app: {{ $config->getServerVariation()->getPodName($config) }}
    spec:
      # A Service named reverb would otherwise inject REVERB_PORT=tcp://... over the app's port.
      enableServiceLinks: false
      # The app runs as www-data; mounted PVCs (storage/) come up
      # root-owned on real block storage (e.g. DOKS do-block-storage), so without
      # this they'd be read-only to the app. fsGroup makes the kubelet chown the
      # volume to this GID and add it to the container's supplementary groups, so
      # www-data can write. Harmless on k3s local-path (VPS), so it's identical
      # across VPS and managed clusters.
      securityContext:
        fsGroup: 33
@if($config->isSystem())
      serviceAccountName: larakube-dashboard
@endif
@if($waitCmd = $config->buildWaitForCommand($config->getCoreDependencies($environment)))
      initContainers:
        - name: wait-for-deps
          image: {{ $config->getName() }}:latest
          imagePullPolicy: IfNotPresent
          command: ["sh", "-c", "{!! $waitCmd !!}"]
@endif
      containers:
        - name: php
          image: {{ $config->getName() }}:latest
          imagePullPolicy: IfNotPresent
          args: {!! $command !!}
          ports:
            - containerPort: {{ $config->getServerVariation()->containerPort() }}
          env:
@if($config->framework === \App\Enums\AppFramework::WORDPRESS)
            # WordPress shares the serversideup image but has no artisan to autorun.
            - name: AUTORUN_ENABLED
              value: "false"
            # Bedrock's document root is web/, not the image's default public/.
            - name: NGINX_WEBROOT
              value: /var/www/html/web
            # Bedrock's names for the database keys every writer, the Commons included, fills.
            - name: DB_NAME
              value: "$(DB_DATABASE)"
            - name: DB_USER
              value: "$(DB_USERNAME)"
@else
            - name: AUTORUN_ENABLED
              value: "true"
            - name: AUTORUN_LARAVEL_MIGRATION
              value: "true"
@endif
@if($config->getServerVariation() === \App\Enums\ServerVariation::FRANKENPHP)
            # Octane's state file stays in the pod. In the shared storage volume, a pod that
            # stops deletes the file the pod replacing it wrote, and octane:reload then
            # reports that the server is not running.
            - name: OCTANE_STATE_FILE
              value: /tmp/octane-server-state.json
@endif
@if($config->isSystem())
            - name: LARAKUBE_HOST_WORKSPACE
              value: {{ $workspacePath }}
@endif
@php($resources = $config->getResources($environment ?? 'local', 'web'))
@if(!empty($resources['requests']) || !empty($resources['limits']))
          resources:
@if(!empty($resources['requests']))
            requests:
@foreach($resources['requests'] as $dim => $val)
              {{ $dim }}: "{{ $val }}"
@endforeach
@endif
@if(!empty($resources['limits']))
            limits:
@foreach($resources['limits'] as $dim => $val)
              {{ $dim }}: "{{ $val }}"
@endforeach
@endif
@endif
          envFrom:
            - configMapRef:
                name: laravel-config
            - secretRef:
                name: laravel-secrets
            - secretRef:
                name: database-login
                optional: true
            - secretRef:
                name: storage-login
                optional: true
            - secretRef:
                name: redis-login
                optional: true
          # Gate liveness/readiness behind startup so a slow first boot
          # (composer/artisan migrate before the server binds) can't be
          # SIGKILLed mid-flight. failureThreshold 30 x 10s = up to 5 min.
          startupProbe:
            httpGet:
              path: {{ ($config->framework ?? \App\Enums\AppFramework::LARAVEL)->healthProbePath() }}
              port: {{ $config->getServerVariation()->containerPort() }}
            periodSeconds: 10
            timeoutSeconds: 30
            failureThreshold: 30
          livenessProbe:
            httpGet:
              path: {{ ($config->framework ?? \App\Enums\AppFramework::LARAVEL)->healthProbePath() }}
              port: {{ $config->getServerVariation()->containerPort() }}
            initialDelaySeconds: 120
            periodSeconds: 60
            timeoutSeconds: 30
          readinessProbe:
            httpGet:
              path: {{ ($config->framework ?? \App\Enums\AppFramework::LARAVEL)->healthProbePath() }}
              port: {{ $config->getServerVariation()->containerPort() }}
            initialDelaySeconds: 30
            periodSeconds: 20
            timeoutSeconds: 30
          volumeMounts:
@if($config->framework === \App\Enums\AppFramework::WORDPRESS)
            # Media outlives the image; Bedrock keeps it under web/app/uploads.
            - name: storage
              mountPath: /var/www/html/web/app/uploads
              subPath: uploads
@else
            # bootstrap/cache stays in the image: its package list is built with this release's vendor/.
            - name: storage
              mountPath: /var/www/html/storage/logs
              subPath: logs
            - name: storage
              mountPath: /var/www/html/storage/framework/sessions
              subPath: framework/sessions
            - name: storage
              mountPath: /var/www/html/storage/framework/views
              subPath: framework/views
            - name: storage
              mountPath: /var/www/html/storage/framework/cache
              subPath: framework/cache
            - name: storage
              mountPath: /var/www/html/storage/app/public
              subPath: app/public
@endif
@if($config->hasDatabase(\App\Enums\DatabaseDriver::SQLITE))
            - name: data
              mountPath: /var/lib/larakube
@endif
@if($config->isSystem())
            - name: larakube-workspace
              mountPath: /var/lib/larakube-workspace
              readOnly: true
@endif
      volumes:{{-- 'code' is hostPath-mounted only by the LOCAL overlay's deployment-patch; cloud envs use the image. --}}
        - name: storage
          persistentVolumeClaim:
            claimName: {{ $config->getName() }}-laravel-storage-pvc
@if($config->hasDatabase(\App\Enums\DatabaseDriver::SQLITE))
        - name: data
          persistentVolumeClaim:
            claimName: {{ $config->getName() }}-laravel-data-pvc
@endif
@if($config->isSystem())
        - name: larakube-workspace
          hostPath:
            path: {{ $workspacePath }}
            type: Directory
@endif
