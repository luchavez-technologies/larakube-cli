apiVersion: kustomize.config.k8s.io/v1beta1
kind: Kustomization

namespace: {{ $namespace }}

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
    newTag: local
