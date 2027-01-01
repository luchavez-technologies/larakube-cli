apiVersion: v1
kind: Namespace
metadata:
  name: traefik
---
apiVersion: v1
kind: ServiceAccount
metadata:
  name: traefik-ingress-controller
  namespace: traefik
---
kind: ClusterRole
apiVersion: rbac.authorization.k8s.io/v1
metadata:
  name: traefik-ingress-controller
rules:
  - apiGroups:
      - ""
    resources:
      - services
      - endpoints
      - secrets
      - nodes
      - namespaces
      - configmaps
    verbs:
      - get
      - list
      - watch
  - apiGroups:
      - discovery.k8s.io
    resources:
      - endpointslices
    verbs:
      - get
      - list
      - watch
  - apiGroups:
      - extensions
      - networking.k8s.io
    resources:
      - ingresses
      - ingressclasses
    verbs:
      - get
      - list
      - watch
  - apiGroups:
      - extensions
      - networking.k8s.io
    resources:
      - ingresses/status
    verbs:
      - update
  - apiGroups:
      - traefik.io
    resources:
      - ingressroutes
      - ingressroutetcps
      - ingressrouteudps
      - middlewaress
      - middlewares
      - tlsoptions
      - tlsstores
      - traefikservices
      - serverstransports
    verbs:
      - get
      - list
      - watch
---
kind: ClusterRoleBinding
apiVersion: rbac.authorization.k8s.io/v1
metadata:
  name: traefik-ingress-controller
roleRef:
  apiGroup: rbac.authorization.k8s.io
  kind: ClusterRole
  name: traefik-ingress-controller
subjects:
  - kind: ServiceAccount
    name: traefik-ingress-controller
    namespace: traefik
---
kind: Deployment
apiVersion: apps/v1
metadata:
  name: traefik
  namespace: traefik
  labels:
    app: traefik
  annotations:
    # Which template made this router, so an update can be offered when the template changes (ADR 0069).
    {{ \App\Support\RouterRevision::ANNOTATION }}: "{{ \App\Support\RouterRevision::of('k8s.traefik-install') }}"
spec:
  replicas: 1
@if($hostNetwork ?? false)
  strategy:
    type: Recreate
@endif
  selector:
    matchLabels:
      app: traefik
  template:
    metadata:
      labels:
        app: traefik
    spec:
      serviceAccountName: traefik-ingress-controller
@if($hostNetwork ?? false)
      hostNetwork: true
      dnsPolicy: ClusterFirstWithHostNet
@endif
      containers:
        - name: traefik
          image: {{ \App\Data\ConfigData::TRAEFIK_IMAGE }}
          # Requests make Traefik visible to the capacity guard (it used to
          # declare none, so its memory counted as free). Sized from a live
          # reading of ~50Mi at idle; no CPU limit, so ingress is never
          # throttled under a traffic spike.
          resources:
            requests:
              cpu: 50m
              memory: 64Mi
            limits:
              memory: 256Mi
          args:
            - --api.insecure
            - --accesslog
            # The visit log never holds a visitor's address (ADR 0068): JSON, so fields can be left
            # out, and request headers stay out by default, which covers X-Forwarded-For.
            - --accesslog.format=json
            - --accesslog.fields.names.ClientAddr=drop
            - --accesslog.fields.names.ClientHost=drop
            - --accesslog.fields.names.ClientPort=drop
            - --entrypoints.web.Address=:80
            - --entrypoints.web.http.redirections.entrypoint.to=websecure
            - --entrypoints.web.http.redirections.entrypoint.scheme=https
            - --entrypoints.websecure.Address=:443
            # Connections that stay open and uploads may take longer than Traefik's one minute (ADR 0078).
            - --entrypoints.websecure.transport.respondingTimeouts.readTimeout=0
            - --entrypoints.websecure.http.tls=true
            - --providers.kubernetesingress
            - --providers.file.directory=/config
            - --providers.file.watch=true
            - --serverstransport.insecureSkipVerify=true
          ports:
            - name: web
              containerPort: 80
            - name: websecure
              containerPort: 443
            - name: admin
              containerPort: 8080
          volumeMounts:
            - name: config
              mountPath: /config
            - name: certificates
              mountPath: /certs
      volumes:
        - name: config
          configMap:
            name: traefik-config
        - name: certificates
          secret:
            secretName: traefik-certificates
---
apiVersion: v1
kind: Service
metadata:
  name: traefik
  namespace: traefik
  labels:
    app.kubernetes.io/name: traefik
    app.kubernetes.io/component: ingress-controller
    app.kubernetes.io/managed-by: larakube
spec:
  type: {{ ($hostNetwork ?? false) ? 'ClusterIP' : 'LoadBalancer' }}
  selector:
    app: traefik
  ports:
    - protocol: TCP
      port: 80
      name: web
    - protocol: TCP
      port: 443
      name: websecure
    - protocol: TCP
      port: 8080
      name: admin

{{-- The traefik-dashboard Ingress (traefik.{tld}) is intentionally NOT here.
     Its host carries the TLD, so it must be re-applied on every `up` (not
     written once at install) or a `config:tld` change leaves it stale. It
     lives in k8s/traefik-dashboard.blade.php (the SharedClusterService::TRAEFIK_DASHBOARD
     case), reconciled by InteractsWithTraefik::reconcileSharedCluster(). --}}
