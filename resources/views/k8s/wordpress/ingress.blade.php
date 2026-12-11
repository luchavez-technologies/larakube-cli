@php
    // `up` reconciles this Ingress with only the host; tool:init --tool=wordpress derives the
    // instance from the host the same way and passes these names in.
    $wordpressNames = \App\Data\ToolInstance::forInstance(
        \App\Enums\ClusterTool::WORDPRESS,
        $instance ?? \App\Enums\ClusterTool::WORDPRESS->instanceSlugFromHost((string) $host),
        'wordpress',
    );
    $namespace ??= \App\Enums\ClusterTool::WORDPRESS->namespace();
    $ingressName ??= $wordpressNames->deployment();
    $serviceName ??= $wordpressNames->deployment();
    $labels ??= $wordpressNames->labels();
@endphp
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: {{ $ingressName }}
  namespace: {{ $namespace }}
  labels:
@foreach($labels ?? [] as $key => $value)
    {{ $key }}: {{ $value }}
@endforeach
  annotations:
    traefik.ingress.kubernetes.io/router.entrypoints: websecure
    traefik.ingress.kubernetes.io/router.tls: "true"
@unless($isLocal ?? false)
    traefik.ingress.kubernetes.io/router.tls.certresolver: letsencrypt
@if($proxied ?? false)
    external-dns.alpha.kubernetes.io/cloudflare-proxied: "true"
@endif
@endunless
spec:
  rules:
    - host: {{ $host }}
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: {{ $serviceName }}
                port:
                  number: 80
@foreach($aliasHosts ?? [] as $aliasHost)
    - host: {{ $aliasHost }}
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: {{ $serviceName }}
                port:
                  number: 80
@endforeach
  tls:
    - hosts:
        - {{ $host }}
@foreach($aliasHosts ?? [] as $aliasHost)
        - {{ $aliasHost }}
@endforeach
