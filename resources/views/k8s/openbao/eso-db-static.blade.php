apiVersion: generators.external-secrets.io/v1alpha1
kind: VaultDynamicSecret
metadata:
  name: {{ $secretName }}-db
  namespace: {{ $namespace }}
@if (! empty($labels))
  labels:
@foreach ($labels as $key => $value)
    {{ $key }}: "{{ $value }}"
@endforeach
@endif
spec:
  path: "database/static-creds/{{ $roleName }}"
  method: GET
  provider:
    server: "{{ $openbaoServer }}"
    auth:
      kubernetes:
        mountPath: kubernetes
        role: eso-controller
---
apiVersion: external-secrets.io/v1
kind: ExternalSecret
metadata:
  name: {{ $secretName }}-db
  namespace: {{ $namespace }}
@if (! empty($labels))
  labels:
@foreach ($labels as $key => $value)
    {{ $key }}: "{{ $value }}"
@endforeach
@endif
spec:
  refreshInterval: 5m
  target:
    name: {{ $secretName }}
    creationPolicy: Merge
    template:
      engineVersion: v2
      metadata:
@if (! empty($labels))
        labels:
@foreach ($labels as $key => $value)
          {{ $key }}: "{{ $value }}"
@endforeach
@endif
        annotations:
          reloader.stakater.com/auto: "true"
      data:
@if(isset($usernameKey))
        {{ $usernameKey }}: "@{{ .username }}"
@endif
@if(isset($passwordTemplate))
        {{ $passwordKey }}: "{{ $passwordTemplate }}"
@else
        {{ $passwordKey ?? 'DB_PASSWORD' }}: "@{{ .password }}"
@endif
@if(!empty($databaseUrlTemplate))
        DATABASE_URL: "{!! $databaseUrlTemplate !!}"
@endif
  dataFrom:
  - sourceRef:
      generatorRef:
        apiVersion: generators.external-secrets.io/v1alpha1
        kind: VaultDynamicSecret
        name: {{ $secretName }}-db
