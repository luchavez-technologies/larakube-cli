{{-- An extra service of the project (ADR 0066): an image that is already built, kept running beside the app.
     Settings are written here; secrets come from the app's own Secret by key, never as values.
     Blade directives stay at column 0; an indented one leaks whitespace into the following key. --}}
apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $service->name }}
  labels:
    app: {{ $service->name }}
    larakube.dev/extra-service: "true"
  annotations:
    reloader.stakater.com/auto: "true"
spec:
  replicas: {{ $environment === 'local' ? 1 : $service->replicas }}
  selector:
    matchLabels:
      app: {{ $service->name }}
  template:
    metadata:
      labels:
        app: {{ $service->name }}
        larakube.dev/extra-service: "true"
    spec:
      enableServiceLinks: false
@if($service->serviceAccount)
      serviceAccountName: {{ $service->serviceAccount }}
@else
      automountServiceAccountToken: false
@endif
      securityContext:
        seccompProfile:
          type: RuntimeDefault
      containers:
        - name: {{ $service->name }}
          image: {{ $service->image }}
          imagePullPolicy: IfNotPresent
          ports:
            - name: http
              containerPort: {{ $service->port }}
          securityContext:
            allowPrivilegeEscalation: false
            capabilities:
              drop: ["ALL"]
@if($env !== [] || $service->secrets !== [])
          env:
@foreach($env as $key => $value)
            - name: {{ $key }}
              value: {!! json_encode($value, JSON_UNESCAPED_SLASHES) !!}
@endforeach
@foreach($service->secrets as $key => $from)
            - name: {{ $key }}
              valueFrom:
                secretKeyRef:
                  name: {{ $config->getSecretName() }}
                  key: {{ $from }}
@endforeach
@endif
          readinessProbe:
@if($service->healthPath)
            httpGet:
              path: {{ $service->healthPath }}
              port: http
@else
            tcpSocket:
              port: http
@endif
            periodSeconds: 5
          resources:
            requests:
              cpu: 10m
              memory: 32Mi
            limits:
              memory: {{ $service->memory }}
---
apiVersion: v1
kind: Service
metadata:
  name: {{ $service->name }}
  labels:
    app: {{ $service->name }}
spec:
  selector:
    app: {{ $service->name }}
  ports:
    - name: http
      port: {{ $service->port }}
      targetPort: http
@if($host)
---
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: {{ $service->name }}
  annotations:
@if($environment !== 'local' && ($view = $config->getIngress($environment)?->getAnnotationView()))
{!! preg_replace('/^/m', '    ', trim(view($view, ['config' => $config])->render())) !!}
@else
    traefik.ingress.kubernetes.io/router.entrypoints: websecure
    traefik.ingress.kubernetes.io/router.tls: "true"
@if($issuesOwnCertificate)
    traefik.ingress.kubernetes.io/router.tls.certresolver: letsencrypt
@endif
@endif
@if($environment !== 'local')
@if($config->environments[$environment]->certManagerIssuer)
    cert-manager.io/cluster-issuer: {{ $config->environments[$environment]->certManagerIssuer }}
@endif
@foreach($config->getIngressAnnotations($environment) ?? [] as $key => $value)
    {{ $key }}: {!! json_encode($value) !!}
@endforeach
@endif
spec:
@if($environment !== 'local' && $config->getIngress($environment)?->getIngressClass())
  ingressClassName: {{ $config->getIngress($environment)->getIngressClass() }}
@endif
  rules:
    - host: {{ $host }}
      http:
        paths:
          - path: /
            pathType: Prefix
            backend:
              service:
                name: {{ $service->name }}
                port:
                  number: {{ $service->port }}
  tls:
    - hosts:
        - {{ $host }}
@if($issuesOwnCertificate)
      secretName: {{ $config->getName() }}-{{ $service->name }}-tls
@endif
@endif
