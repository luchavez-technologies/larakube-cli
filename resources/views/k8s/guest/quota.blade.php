apiVersion: v1
kind: ResourceQuota
metadata:
  name: guest-quota
  namespace: {{ $namespace }}
  labels:
    app.kubernetes.io/managed-by: larakube
    larakube.app/guest: "{{ $token }}"
spec:
  hard:
    requests.memory: "{{ $quota->memory }}"
    limits.memory: "{{ $quota->memoryLimit() }}"
    requests.cpu: "{{ $quota->cpu }}"
    limits.cpu: "{{ $quota->cpuLimit() }}"
    requests.storage: "{{ $quota->storage }}"
    persistentvolumeclaims: "{{ $quota->pvcs }}"
    pods: "{{ $quota->pods }}"
---
apiVersion: v1
kind: LimitRange
metadata:
  name: guest-defaults
  namespace: {{ $namespace }}
  labels:
    app.kubernetes.io/managed-by: larakube
    larakube.app/guest: "{{ $token }}"
spec:
  limits:
    - type: Container
      defaultRequest:
        cpu: 50m
        memory: 64Mi
      default:
        cpu: 500m
        memory: 256Mi
