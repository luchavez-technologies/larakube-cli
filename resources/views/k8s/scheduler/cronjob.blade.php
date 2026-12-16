apiVersion: batch/v1
kind: CronJob
metadata:
  name: {{ $feature->getPodName($config) }}
spec:
  schedule: "* * * * *"
  concurrencyPolicy: Replace
  # Stated outright so a deploy after `larakube stop` resumes the scheduler,
  # the same way it restores the Deployments' replica counts.
  suspend: false
  jobTemplate:
    spec:
      template:
        spec:
          # A Service named reverb would otherwise inject REVERB_PORT=tcp://... over the app's port.
          enableServiceLinks: false
          # fsGroup so www-data can write the mounted PVC on block storage (DOKS
          # etc.); harmless on k3s local-path. See base/deployment.blade.php.
          securityContext:
            fsGroup: 33
@if($config->isSystem())
          serviceAccountName: larakube-dashboard
@endif
@if($waitCmd = $config->buildWaitForCommand($feature->getDependencies($config), waitForWeb: true))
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
              args: {!! $feature->getK8sDeploymentArgs() !!}
@php($resources = $config->getResources($environment ?? 'local', 'scheduler'))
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
              env:
                - name: AUTORUN_ENABLED
                  value: "false"
                - name: AUTORUN_LARAVEL_MIGRATION
                  value: "false"
              volumeMounts:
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
@if($config->hasDatabase(\App\Enums\DatabaseDriver::SQLITE))
                - name: data
                  mountPath: /var/lib/larakube
@endif
@if($config->isSystem())
                - name: larakube-config
                  mountPath: /var/lib/larakube-config
                - name: larakube-workspace
                  mountPath: /var/lib/larakube-workspace
                  readOnly: true
@endif
          restartPolicy: OnFailure
          volumes:
            - name: storage
              persistentVolumeClaim:
                claimName: {{ $config->getName() }}-laravel-storage-pvc
@if($config->hasDatabase(\App\Enums\DatabaseDriver::SQLITE))
            - name: data
              persistentVolumeClaim:
                claimName: {{ $config->getName() }}-laravel-data-pvc
@endif
@if($config->isSystem())
            - name: larakube-config
              hostPath:
                path: {{ $_SERVER['HOME'] }}/.larakube
                type: DirectoryOrCreate
            - name: larakube-workspace
              hostPath:
                path: {{ $workspacePath }}
                type: Directory
@endif
