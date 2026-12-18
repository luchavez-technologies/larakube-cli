{{-- The app and its Vite server run in one pod, each behind its own host. --}}
@if($kind === 'service')
apiVersion: v1
kind: Service
metadata:
  name: {{ $webServiceName }}
spec:
  selector:
    app: {{ $webServiceName }}
  ports:
    - name: http
      protocol: TCP
      port: {{ $config->framework->containerPort() }}
      targetPort: {{ $config->framework->containerPort() }}
    - name: vite
      protocol: TCP
      port: 5173
      targetPort: 5173
  type: ClusterIP
@else
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: {{ $webServiceName }}
  annotations:
    traefik.ingress.kubernetes.io/router.entrypoints: websecure
    traefik.ingress.kubernetes.io/router.tls: "true"
spec:
  rules:
@foreach([...array_fill_keys($hosts, $config->framework->containerPort()), $config->getServiceHost('vite', 'local') => 5173] as $host => $port)
    - host: {{ $host }}
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: {{ $webServiceName }}
                port:
                  number: {{ $port }}
@endforeach
  tls:
    - hosts:
@foreach([...$hosts, $config->getServiceHost('vite', 'local')] as $host)
        - {{ $host }}
@endforeach
@endif
