{{-- Traefik for a MANAGED, multi-node cluster (DOKS/EKS/GKE/…). Unlike the VPS
     k3s manifest (hostPort + hostPath), this exposes Traefik through a cloud
     LoadBalancer Service (the provider assigns an external IP) and persists the
     Let's Encrypt acme.json on a PVC (the cluster's default StorageClass, e.g.
     do-block-storage). Installed with `kubectl apply` — no Helm. --}}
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
      - middlewares
      - middlewaretcps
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
apiVersion: networking.k8s.io/v1
kind: IngressClass
metadata:
  name: traefik
  annotations:
    ingressclass.kubernetes.io/is-default-class: "true"
spec:
  controller: traefik.io/ingress-controller
---
apiVersion: v1
kind: PersistentVolumeClaim
metadata:
  name: traefik-acme
  namespace: traefik
spec:
  accessModes:
    - ReadWriteOnce
  resources:
    requests:
      storage: {{ $volumeSize('traefik-acme', '1Gi', false) }}
@isset($storageClass)
  storageClassName: {{ $storageClass }}
@endisset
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
    {{ \App\Support\RouterRevision::ANNOTATION }}: "{{ \App\Support\RouterRevision::of('k8s.traefik-managed') }}"
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: traefik
  template:
    metadata:
      labels:
        app: traefik
    spec:
      serviceAccountName: traefik-ingress-controller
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
            - --accesslog
            # The visit log never holds a visitor's address (ADR 0068): JSON, so fields can be left
            # out, and request headers stay out by default, which covers X-Forwarded-For.
            - --accesslog.format=json
            - --accesslog.fields.names.ClientAddr=drop
            - --accesslog.fields.names.ClientHost=drop
            - --accesslog.fields.names.ClientPort=drop
            - --entrypoints.web.Address=:80
            - --entrypoints.websecure.Address=:443
            # Connections that stay open and uploads may take longer than Traefik's one minute (ADR 0078).
            - --entrypoints.websecure.transport.respondingTimeouts.readTimeout=0
@if(! empty($trustedIps))
            {{-- Cloudflare's edge: honor its X-Forwarded-For so apps see the
                 visitor. ipAllowList (--vpn-only) still matches the real
                 connection address, so this can't fake a VPN IP. --}}
            - --entrypoints.web.forwardedHeaders.trustedIPs={{ implode(',', $trustedIps) }}
            - --entrypoints.websecure.forwardedHeaders.trustedIPs={{ implode(',', $trustedIps) }}
@endif
            - --entrypoints.websecure.http.tls=true
            - --providers.kubernetesingress
            - --providers.kubernetesingress.ingressendpoint.publishedservice=traefik/traefik
            - --certificatesresolvers.letsencrypt.acme.email={{ $email }}
            - --certificatesresolvers.letsencrypt.acme.storage=/data/acme.json
@if($dnsChallenge ?? false)
            {{-- `larakube tls:init`: prove control through a provider TXT record,
                 so renewal works for proxied/wildcard hosts too. Checked
                 against public resolvers, not the node's. --}}
            - --certificatesresolvers.letsencrypt.acme.dnschallenge.provider={{ $dnsProvider->legoProviderFlag() }}
            - --certificatesresolvers.letsencrypt.acme.dnschallenge.resolvers=1.1.1.1:53,1.0.0.1:53
@else
            - --certificatesresolvers.letsencrypt.acme.httpchallenge.entrypoint=web
@endif
            {{-- For an address outside the DNS provider's domains: it only has to point here. --}}
            - --certificatesresolvers.letsencrypt-http.acme.email={{ $email }}
            - --certificatesresolvers.letsencrypt-http.acme.storage=/data/acme.json
            - --certificatesresolvers.letsencrypt-http.acme.httpchallenge.entrypoint=web
@if(($dnsChallenge ?? false) && isset($email))
          env:
@if($dnsProvider === \App\Enums\DnsProvider::CLOUDFLARE)
            - name: CF_DNS_API_TOKEN
              valueFrom:
                secretKeyRef:
                  name: traefik-acme-cloudflare
                  key: token
@elseif($dnsProvider === \App\Enums\DnsProvider::ROUTE53)
            - name: AWS_ACCESS_KEY_ID
              valueFrom:
                secretKeyRef:
                  name: traefik-acme-route53
                  key: access_key_id
            - name: AWS_SECRET_ACCESS_KEY
              valueFrom:
                secretKeyRef:
                  name: traefik-acme-route53
                  key: secret_access_key
            - name: AWS_REGION
              valueFrom:
                secretKeyRef:
                  name: traefik-acme-route53
                  key: region
@elseif($dnsProvider === \App\Enums\DnsProvider::GOOGLE)
            - name: GCE_PROJECT
              valueFrom:
                secretKeyRef:
                  name: traefik-acme-google
                  key: project_id
            - name: GCE_SERVICE_ACCOUNT_FILE
              value: /etc/traefik-acme/credentials.json
@endif
@endif
          ports:
            - name: web
              containerPort: 80
            - name: websecure
              containerPort: 443
          volumeMounts:
            - name: acme
              mountPath: /data
@if(($dnsChallenge ?? false) && $dnsProvider === \App\Enums\DnsProvider::GOOGLE)
            - name: traefik-acme-google
              mountPath: /etc/traefik-acme
              readOnly: true
@endif
      volumes:
        - name: acme
          persistentVolumeClaim:
            claimName: traefik-acme
@if(($dnsChallenge ?? false) && $dnsProvider === \App\Enums\DnsProvider::GOOGLE)
        - name: traefik-acme-google
          secret:
            secretName: traefik-acme-google
@endif
---
apiVersion: v1
kind: Service
metadata:
  name: traefik
  namespace: traefik
@isset($loadBalancerName)
  annotations:
    # Naming the LB lets the provider reuse the SAME load balancer (and its IP)
    # across reinstalls, instead of minting a new one — so DNS stays valid.
    service.beta.kubernetes.io/do-loadbalancer-name: {{ $loadBalancerName }}
@endisset
spec:
  type: LoadBalancer
  selector:
    app: traefik
  ports:
    - protocol: TCP
      port: 80
      targetPort: 80
      name: web
    - protocol: TCP
      port: 443
      targetPort: 443
      name: websecure
