apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $driver->getPodName($config) }}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: {{ $driver->getPodName($config) }}
  template:
    metadata:
      labels:
        app: {{ $driver->getPodName($config) }}
    spec:
      containers:
        - name: {{ $driver->getPodName($config) }}
          image: {{ $driver->getDockerImage($config) }}
          ports:
            - containerPort: {{ $driver->dbPort() }}
          env:
            - name: MYSQL_DATABASE
@if($envSecret ?? null)
              valueFrom:
                secretKeyRef:
                  name: {{ $envSecret }}
                  key: DB_DATABASE
@else
              valueFrom:
                configMapKeyRef:
                  name: laravel-config
                  key: DB_DATABASE
@endif
            - name: MYSQL_USER
@if($envSecret ?? null)
              valueFrom:
                secretKeyRef:
                  name: {{ $envSecret }}
                  key: DB_USERNAME
@else
              valueFrom:
                configMapKeyRef:
                  name: laravel-config
                  key: DB_USERNAME
@endif
            - name: MYSQL_PASSWORD
              valueFrom:
                secretKeyRef:
@if($envSecret ?? null)
                  name: {{ $envSecret }}
@else
                  name: laravel-secrets
@endif
                  key: DB_PASSWORD
            - name: MYSQL_ROOT_PASSWORD
              valueFrom:
                secretKeyRef:
@if($envSecret ?? null)
                  name: {{ $envSecret }}
@else
                  name: laravel-secrets
@endif
                  key: DB_PASSWORD
          readinessProbe:
            tcpSocket:
              port: {{ $driver->dbPort() }}
            initialDelaySeconds: 5
            periodSeconds: 10
          livenessProbe:
            tcpSocket:
              port: {{ $driver->dbPort() }}
            initialDelaySeconds: 15
            periodSeconds: 20
          volumeMounts:
            - name: db-data
              mountPath: /var/lib/mysql
      volumes:
        - name: db-data
          persistentVolumeClaim:
            claimName: {{ $config->getName() }}-{{ $driver->value }}-pvc
---
apiVersion: v1
kind: Service
metadata:
  name: {{ $driver->getPodName($config) }}
spec:
  selector:
    app: {{ $driver->getPodName($config) }}
  ports:
    - protocol: TCP
      port: {{ $driver->dbPort() }}
      targetPort: {{ $driver->dbPort() }}
  type: ClusterIP
