@php
    $name = $driver->getPodName($config);
    $port = $driver->port();
    $resources = \App\Enums\RenderDriver::OWN_RESOURCES;
@endphp
apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $name }}
spec:
  replicas: 1
  selector:
    matchLabels:
      app: {{ $name }}
  template:
    metadata:
      labels:
        app: {{ $name }}
    spec:
      automountServiceAccountToken: false
      containers:
        - name: {{ $name }}
          image: {{ $driver->getDockerImage($config) }}
          {{-- No args: the image runs Chromium on 127.0.0.1 and proxies it to 0.0.0.0 itself. --}}
          ports:
            - name: cdp
              containerPort: {{ $port }}
          volumeMounts:
            - name: dshm
              mountPath: /dev/shm
          resources:
            requests:
              memory: "{{ $resources['requests']['memory'] }}"
              cpu: "{{ $resources['requests']['cpu'] }}"
            limits:
              memory: "{{ $resources['limits']['memory'] }}"
              cpu: "{{ $resources['limits']['cpu'] }}"
          readinessProbe:
            httpGet:
              path: /json/version
              port: {{ $port }}
            initialDelaySeconds: 3
            periodSeconds: 10
          livenessProbe:
            httpGet:
              path: /json/version
              port: {{ $port }}
            initialDelaySeconds: 5
            periodSeconds: 20
      volumes:
        {{-- Chromium crashes on the default 64Mi of shared memory. --}}
        - name: dshm
          emptyDir:
            medium: Memory
            sizeLimit: 256Mi
---
@include('k8s.browser.service', ['driver' => $driver, 'config' => $config])
---
{{-- Chrome's control port has no login: only this project's own pods may reach it. --}}
apiVersion: networking.k8s.io/v1
kind: NetworkPolicy
metadata:
  name: {{ $name }}
spec:
  podSelector:
    matchLabels:
      app: {{ $name }}
  policyTypes:
    - Ingress
  ingress:
    - from:
        - podSelector: {}
      ports:
        - protocol: TCP
          port: {{ $port }}
