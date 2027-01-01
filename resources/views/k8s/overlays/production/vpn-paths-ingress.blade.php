{{--
    Paths of the web app that only NetBird VPN peers may reach (vpn:wire <env> --path=/admin).

    A second Ingress on the same hosts carrying only those paths and the VPN-only Middleware.
    Traefik ranks routers by rule length, so `PathPrefix(/admin)` wins over the main Ingress's
    `/` and every other path stays public. PHP also answers `/index.php/admin` as `/admin`, so
    that spelling is restricted with it.

    TLS mirrors ingress-patch.blade.php but shares its certificate: the main Ingress already
    asks for `{name}-tls`, so this one carries no cert-manager annotation of its own (two
    Ingresses requesting one Secret would fight over it).
--}}
apiVersion: traefik.io/v1alpha1
kind: Middleware
metadata:
  name: vpn-only-paths
spec:
  ipAllowList:
    sourceRange:
@foreach (\App\Support\VpnPeerRanges::all() as $range)
      - {{ $range }}
@endforeach
---
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: {{ $config->getServerVariation()->getPodName($config) }}-vpn-paths
  annotations:
@if($view = $config->getIngress($environment)?->getAnnotationView())
{!! preg_replace('/^/m', '    ', trim(view($view, ['config' => $config])->render())) !!}
@else
    traefik.ingress.kubernetes.io/router.entrypoints: websecure
    traefik.ingress.kubernetes.io/router.tls: "true"
@if($config->getStrategy($environment) === \App\Enums\DeploymentStrategy::SINGLE_NODE && !($config->environments[$environment]?->offline ?? false))
    traefik.ingress.kubernetes.io/router.tls.certresolver: letsencrypt
@endif
@endif
    traefik.ingress.kubernetes.io/router.middlewares: {{ $config->getNamespace($environment) }}-vpn-only-paths@kubernetescrd
@if($extraAnnotations = $config->getIngressAnnotations($environment))
@foreach($extraAnnotations as $key => $value)
    {{ $key }}: {!! json_encode($value) !!}
@endforeach
@endif
spec:
@if($config->getIngress($environment)?->getIngressClass())
  ingressClassName: {{ $config->getIngress($environment)->getIngressClass() }}
@endif
  rules:
@foreach($config->getWebHosts($environment) as $host)
    - host: {{ $host }}
      http:
        paths:
@foreach($config->environments[$environment]->vpnOnlyPaths as $restricted)
@foreach([$restricted, "/index.php{$restricted}"] as $path)
          - path: {{ $path }}
            pathType: Prefix
            backend:
              service:
                name: {{ $config->getServerVariation()->getPodName($config) }}
                port:
                  number: 80
@endforeach
@endforeach
@endforeach
  tls:
    - hosts:
@foreach($config->getWebHosts($environment) as $host)
        - {{ $host }}
@endforeach
@if($config->getStrategy($environment) === \App\Enums\DeploymentStrategy::SINGLE_NODE && !($config->environments[$environment]?->offline ?? false))
      secretName: {{ $config->getName() }}-tls
@endif
