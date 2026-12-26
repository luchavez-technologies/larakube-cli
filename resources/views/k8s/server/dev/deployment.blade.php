{{-- A Deployment that runs the project from its own folder and rebuilds it on every save.
     No liveness check: a compile can take minutes, and restarting the pod would only start it over.
     A rendered view loses its first line's indentation, so the partials are indented here. --}}
apiVersion: apps/v1
kind: Deployment
metadata:
  name: {{ $name }}
spec:
  replicas: 1
  strategy:
    type: Recreate
  selector:
    matchLabels:
      app: {{ $name }}
  template:
    metadata:
      labels:
        app: {{ $name }}
    spec:
@if(! empty($setupOnly))
@if($devSetupCommand)
      initContainers:
        {!! view('k8s.server.dev.container', ['container' => ['name' => 'setup', 'command' => $devSetupCommand]] + get_defined_vars())->render() !!}
@endif
@elseif($waitForWeb)
      initContainers:
        - name: wait-for-web
          image: busybox:1.36
          command: ["sh", "-c", "until wget -q --spider http://{{ $webServiceName }}:{{ $config->framework->containerPort() }}/up; do echo 'Waiting for web...'; sleep 2; done"]
@else
      initContainers:
@if($waitForDatabase)
        - name: wait-for-database
          image: busybox:1.36
          command: ["sh", "-c", "until nc -z -w 2 {{ $config->getDatabase()->getPodName($config) }} {{ $config->getDatabase()->dbPort() }}; do echo 'Waiting for database...'; sleep 2; done"]
@endif
@if($waitForRedis)
        - name: wait-for-redis
          image: busybox:1.36
          command: ["sh", "-c", "until nc -z -w 2 redis {{ \App\Enums\CacheDriver::REDIS->dbPort() }}; do echo 'Waiting for Valkey...'; sleep 2; done"]
@endif
        {!! view('k8s.server.dev.container', ['container' => ['name' => 'install', 'command' => $devInstallCommand]] + get_defined_vars())->render() !!}
@endif
      containers:
@foreach($containers as $container)
        {!! view('k8s.server.dev.container', ['container' => $container] + get_defined_vars())->render() !!}
@endforeach
      {!! view('k8s.server.dev.volumes', ['config' => $config])->render() !!}
