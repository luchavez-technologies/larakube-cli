apiVersion: traefik.io/v1alpha1
kind: Middleware
metadata:
  name: {{ $name }}
  namespace: {{ $namespace }}
spec:
  ipAllowList:
    sourceRange:
@foreach (\App\Support\VpnPeerRanges::all() as $range)
      - {{ $range }}
@endforeach
