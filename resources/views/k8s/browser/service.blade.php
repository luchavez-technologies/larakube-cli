apiVersion: v1
kind: Service
metadata:
  name: {{ $driver->getPodName($config) }}
spec:
  type: ClusterIP
  selector:
    app: {{ $driver->getPodName($config) }}
  ports:
    - name: cdp
      protocol: TCP
      port: {{ $driver->port() }}
      targetPort: {{ $driver->port() }}
