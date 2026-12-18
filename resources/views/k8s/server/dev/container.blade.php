{{-- One container of the local development pods: the project's own folder and the language's toolchain.
     $container has name, command, and optionally port, path (an HTTP readiness check) and memory.
     Blade @if directives stay at column 0; an indented one leaks whitespace into the following key. --}}
        - name: {{ $container['name'] }}
          image: {{ $devImage }}
          imagePullPolicy: IfNotPresent
          workingDir: /app
          command: ["sh", "-c", {!! json_encode($container['command'], JSON_UNESCAPED_SLASHES) !!}]
          env:
@foreach($devEnv as $key => $value)
            - name: {{ $key }}
              value: {!! json_encode($value, JSON_UNESCAPED_SLASHES) !!}
@endforeach
          envFrom:
@foreach(['laravel-secrets', 'database-login', 'storage-login', 'redis-login'] as $secret)
            - secretRef:
                name: {{ $secret }}
                optional: true
@endforeach
@isset($container['port'])
          ports:
            - containerPort: {{ $container['port'] }}
          # The server is down while it recompiles, so only a long outage counts as not ready.
          readinessProbe:
@isset($container['path'])
            httpGet:
              path: {{ $container['path'] }}
              port: {{ $container['port'] }}
@else
            tcpSocket:
              port: {{ $container['port'] }}
@endisset
            periodSeconds: 3
            timeoutSeconds: 3
            failureThreshold: 200
@endisset
          volumeMounts:
            - name: source
              mountPath: /app
            - name: node-modules
              mountPath: /app/node_modules
@foreach($devCacheMounts as $mountPath => $subPath)
            - name: dev-cache
              mountPath: {{ $mountPath }}
              subPath: {{ $subPath }}
@endforeach
