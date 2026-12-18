{{-- node_modules: installed for Linux here, so the copy on the developer's computer stays its own.
     dev-cache: downloaded packages and compiled files, so a restart doesn't compile everything again. --}}
@foreach(['node-modules' => '2Gi', 'dev-cache' => '10Gi'] as $claim => $size)
@if(! $loop->first)
---
@endif
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: {{ $config->getName() }}-{{ $claim }}
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: {{ $size }}
@endforeach
