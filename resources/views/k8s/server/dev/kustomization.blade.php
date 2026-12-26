apiVersion: kustomize.config.k8s.io/v1beta1
kind: Kustomization

namespace: {{ $namespace }}

resources:
  - dev-volumes.yaml
  - deployment.yaml
@if($devBuilds)
  - build-deployment.yaml
@endif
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
