{{-- The renter's own apps. Backup pods are left out: the server owner provides their room
     (guest-backup below), so a renter whose apps fill the space is still backed up. --}}
apiVersion: v1
kind: ResourceQuota
metadata:
  name: guest-quota
  namespace: {{ $namespace }}
  labels:
    app.kubernetes.io/managed-by: larakube
    larakube.app/guest: "{{ $token }}"
  {{-- The plan itself. The ceilings below add room to replace an app, which is not for installing more. --}}
  annotations:
    {{ \App\Services\GuestSpace::PLAN_MEMORY }}: "{{ $quota->memory }}"
    {{ \App\Services\GuestSpace::PLAN_CPU }}: "{{ $quota->cpu }}"
spec:
  hard:
    requests.memory: "{{ $quota->memoryCeiling() }}"
    limits.memory: "{{ $quota->memoryLimitCeiling() }}"
    {{-- Processor time is counted by what parts reserve only. A part's maximum just caps its speed,
         and a busy server shares processor time by reservation, so adding maximums up would refuse
         apps that fit. --}}
    requests.cpu: "{{ $quota->cpuCeiling() }}"
    pods: "{{ $quota->pods }}"
  scopeSelector:
    matchExpressions:
      - scopeName: PriorityClass
        operator: NotIn
        values: ["{{ \App\Services\GuestBackup::PRIORITY_CLASS }}"]
---
{{-- A quota scoped by priority class may only count CPU, memory and pods, so disk is its own. --}}
apiVersion: v1
kind: ResourceQuota
metadata:
  name: guest-storage
  namespace: {{ $namespace }}
  labels:
    app.kubernetes.io/managed-by: larakube
    larakube.app/guest: "{{ $token }}"
spec:
  hard:
    requests.storage: "{{ $quota->storage }}"
    persistentvolumeclaims: "{{ $quota->pvcs }}"
---
{{-- Room for the space's own backup and a restore at the same time, and nothing else:
     a pod can't use the backup priority class to get past the renter's limits. --}}
apiVersion: v1
kind: ResourceQuota
metadata:
  name: guest-backup
  namespace: {{ $namespace }}
  labels:
    app.kubernetes.io/managed-by: larakube
    larakube.app/guest: "{{ $token }}"
spec:
  hard:
    pods: "2"
    requests.cpu: "100m"
    requests.memory: "128Mi"
    limits.cpu: "1"
    limits.memory: "512Mi"
  scopeSelector:
    matchExpressions:
      - scopeName: PriorityClass
        operator: In
        values: ["{{ \App\Services\GuestBackup::PRIORITY_CLASS }}"]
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
