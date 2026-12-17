apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $workerName }}
  annotations:
    # Restart when the app's Secret or ConfigMap change, e.g. after a dotenv:push.
    reloader.stakater.com/auto: "true"
spec:
  replicas: {{ $config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE ? 1 : $config->getReplicas($environment, 'worker') }}
  selector:
    matchLabels:
      app: {{ $workerName }}
  template:
    metadata:
      labels:
        app: {{ $workerName }}
    spec:
@if($environment !== 'local' && $config->getRegistry($environment) && ($pullSecret = $config->getImagePullSecret($environment)))
      imagePullSecrets:
        - name: {{ $pullSecret }}
@endif
      initContainers:
        - name: wait-for-web
          image: busybox:1.36
          command: ["sh", "-c", "until wget -q --spider http://{{ $webServiceName }}:{{ $config->framework->containerPort() }}/up; do echo 'Waiting for web...'; sleep 2; done"]
      containers:
        - name: worker
          image: {{ $config->getName() }}:latest
          imagePullPolicy: IfNotPresent
          command: ["sh", "-c", {!! json_encode($workerCommand, JSON_UNESCAPED_SLASHES) !!}]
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
@php($resources = $config->getResources($environment, 'worker'))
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
@if($config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE)
          volumeMounts:
            - name: sqlite-data
              mountPath: /app/storage
@endif
@if($config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE)
      volumes:
        - name: sqlite-data
          persistentVolumeClaim:
            claimName: {{ $config->getName() }}-sqlite-data
@endif
