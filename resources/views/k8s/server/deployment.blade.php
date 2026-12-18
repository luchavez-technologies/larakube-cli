{{-- A server-app framework's production workload (NestJS, and the frameworks
     that follow it onto this engine). Rendered for each cloud environment and
     for the local `preview` overlay; $resourceName tells them apart
     ({name}-{framework} vs web-preview).

     Runtime env: the preview overlay carries its own Secret ($envSecret), built
     from the local .env into the gitignored local overlay. Cloud overlays never
     commit credentials: they read laravel-config/laravel-secrets, which
     `larakube dotenv:push` writes straight to the cluster.

     Blade @if directives stay at column 0; an indented one leaks whitespace
     into the following key. --}}
@php($framework = $config->framework)
@php($port = $framework->containerPort())
@php($probe = $framework->healthProbePath())
apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $resourceName }}
  annotations:
    # Restart when the app's Secret or ConfigMap change, e.g. after a dotenv:push.
    reloader.stakater.com/auto: "true"
spec:
  replicas: {{ $config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE ? 1 : $config->getReplicas($environment, 'web') }}
  strategy:
@if($config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE)
    type: Recreate
@else
    type: RollingUpdate
    rollingUpdate:
      maxSurge: 1
      maxUnavailable: 0
@endif
  selector:
    matchLabels:
      app: {{ $resourceName }}
  template:
    metadata:
      labels:
        app: {{ $resourceName }}
    spec:
@if($environment !== 'local' && $config->getRegistry($environment) && ($pullSecret = $config->getImagePullSecret($environment)))
      imagePullSecrets:
        - name: {{ $pullSecret }}
@endif
@if($waitForDatabase || $waitForRedis || $migrate)
      initContainers:
@if($waitForDatabase)
        - name: wait-for-database
          image: busybox:1.36
          command: ["sh", "-c", "until nc -z -w 2 {{ $config->getDatabase()->getPodName($config) }} {{ $config->getDatabase()->dbPort() }}; do echo 'Waiting for database...'; sleep 2; done"]
@endif
@if($waitForRedis)
        - name: wait-for-redis
          image: busybox:1.36
          command: ["sh", "-c", "until nc -z -w 2 redis {{ \App\Enums\CacheDriver::REDIS->dbPort() }}; do echo 'Waiting for Valkey...'; sleep 2; done"]
@endif
@if($migrate)
        - name: migrate
          image: {{ $config->getName() }}:latest
          imagePullPolicy: IfNotPresent
          command: ["sh", "-c", {!! json_encode($migrate, JSON_UNESCAPED_SLASHES) !!}]
          envFrom:
@if($envSecret)
            - secretRef:
                name: {{ $envSecret }}
            - secretRef:
                name: laravel-secrets
                optional: true
            - secretRef:
                name: database-login
                optional: true
            - secretRef:
                name: storage-login
                optional: true
            - secretRef:
                name: redis-login
                optional: true
@else
            - configMapRef:
                name: laravel-config
                optional: true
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
@endif
@php($sqliteMount = in_array($framework, [\App\Enums\AppFramework::LARAVEL_GO, \App\Enums\AppFramework::LARAVEL_RUST], true) ? '/app/storage' : '/app/prisma')
@if($config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE)
          volumeMounts:
            - name: sqlite-data
              mountPath: {{ $sqliteMount }}
@endif
@endif
@endif
      containers:
        - name: {{ $framework->value }}
          image: {{ $config->getName() }}:latest
          imagePullPolicy: IfNotPresent
          ports:
            - containerPort: {{ $port }}
          env:
            - name: PORT
              value: "{{ $port }}"
          envFrom:
@if($envSecret)
            - secretRef:
                name: {{ $envSecret }}
            - secretRef:
                name: laravel-secrets
                optional: true
            - secretRef:
                name: database-login
                optional: true
            - secretRef:
                name: storage-login
                optional: true
            - secretRef:
                name: redis-login
                optional: true
@else
            - configMapRef:
                name: laravel-config
                optional: true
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
@endif
@php($resources = $config->getResources($environment, 'web'))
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
          startupProbe:
            httpGet:
              path: {{ $probe }}
              port: {{ $port }}
            periodSeconds: 10
            timeoutSeconds: 10
            failureThreshold: 30
          livenessProbe:
            httpGet:
              path: {{ $probe }}
              port: {{ $port }}
            initialDelaySeconds: 30
            periodSeconds: 30
            timeoutSeconds: 10
          readinessProbe:
            httpGet:
              path: {{ $probe }}
              port: {{ $port }}
            initialDelaySeconds: 5
            periodSeconds: 10
            timeoutSeconds: 10
@php($sqliteMount = in_array($framework, [\App\Enums\AppFramework::LARAVEL_GO, \App\Enums\AppFramework::LARAVEL_RUST], true) ? '/app/storage' : '/app/prisma')
@if($config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE)
          volumeMounts:
            - name: sqlite-data
              mountPath: {{ $sqliteMount }}
@endif
@if($config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE)
      volumes:
        - name: sqlite-data
          persistentVolumeClaim:
            claimName: {{ $config->getName() }}-sqlite-data
@endif
