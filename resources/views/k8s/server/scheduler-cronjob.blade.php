apiVersion: batch/v1
kind: CronJob
metadata:
  name: {{ $schedulerName }}
spec:
  schedule: "* * * * *"
  concurrencyPolicy: Forbid
  # Stated outright so a deploy after `larakube stop` resumes the scheduler,
  # the same way it restores the Deployments' replica counts.
  suspend: false
  jobTemplate:
    spec:
      template:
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
            - name: scheduler
              image: {{ $config->getName() }}:latest
              imagePullPolicy: IfNotPresent
              command: ["sh", "-c", {!! json_encode($schedulerCommand, JSON_UNESCAPED_SLASHES) !!}]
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
@php($resources = $config->getResources($environment, 'scheduler'))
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
          restartPolicy: OnFailure
@if($config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE)
          volumes:
            - name: sqlite-data
              persistentVolumeClaim:
                claimName: {{ $config->getName() }}-sqlite-data
@endif
