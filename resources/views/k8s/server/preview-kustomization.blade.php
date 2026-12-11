apiVersion: kustomize.config.k8s.io/v1beta1
kind: Kustomization

namespace: {{ $namespace }}

{{-- The cloud workload on the local cluster: the same image and probes as
     production, tagged {name}:preview and named web-preview so it runs next to
     the dev server. --}}
resources:
  - deployment.yaml
@if($workerCommand)
  - worker-deployment.yaml
@endif
@if($schedulerCommand)
  - scheduler-cronjob.yaml
@endif
@if($selfHostedDatabase)
  - database.yaml
  - database-volumes.yaml
@endif
@if($selfHostedRedis)
  - redis.yaml
@endif
  - service.yaml
  - ingress.yaml
  - secret.yaml
@if($config->getDatabase() === \App\Enums\DatabaseDriver::SQLITE)
  - sqlite-pvc.yaml
@endif

images:
  - name: {{ $config->getName() }}:latest
    newName: {{ $config->getName() }}
    newTag: preview
