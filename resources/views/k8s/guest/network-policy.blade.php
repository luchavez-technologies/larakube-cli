apiVersion: networking.k8s.io/v1
kind: NetworkPolicy
metadata:
  name: guest-isolation
  namespace: {{ $namespace }}
  labels:
    app.kubernetes.io/managed-by: larakube
    larakube.app/guest: "{{ $token }}"
spec:
  podSelector: {}
  policyTypes:
    - Ingress
    - Egress
  ingress:
    - from:
        - podSelector: {}
    - from:
        - namespaceSelector:
            matchLabels:
              kubernetes.io/metadata.name: traefik
    - from:
        - namespaceSelector:
            matchLabels:
              kubernetes.io/metadata.name: kube-system
          podSelector:
            matchLabels:
              app.kubernetes.io/name: traefik
  egress:
    - to:
        - podSelector: {}
    - to:
        - namespaceSelector:
            matchLabels:
              kubernetes.io/metadata.name: kube-system
      ports:
        - protocol: UDP
          port: 53
        - protocol: TCP
          port: 53
@if ($plexPorts !== [])
    - to:
        - namespaceSelector:
            matchLabels:
              kubernetes.io/metadata.name: larakube-plex
      ports:
@foreach ($plexPorts as $port)
        - protocol: TCP
          port: {{ $port }}
@endforeach
@endif
    - to:
        - ipBlock:
            cidr: 0.0.0.0/0
            except:
              - 10.0.0.0/8
              - 172.16.0.0/12
              - 192.168.0.0/16
              - 169.254.0.0/16
              - 100.64.0.0/10
      ports:
        - protocol: TCP
          port: 1
          endPort: 24
        - protocol: TCP
          port: 26
          endPort: 464
        - protocol: TCP
          port: 466
          endPort: 586
        - protocol: TCP
          port: 588
          endPort: 65535
        - protocol: UDP
          port: 1
          endPort: 65535
