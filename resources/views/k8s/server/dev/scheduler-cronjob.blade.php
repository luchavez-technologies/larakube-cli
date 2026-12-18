apiVersion: batch/v1
kind: CronJob
metadata:
  name: {{ $schedulerName }}
spec:
  schedule: "* * * * *"
  concurrencyPolicy: Forbid
  suspend: false
  jobTemplate:
    spec:
      template:
        spec:
          restartPolicy: OnFailure
          initContainers:
            - name: wait-for-web
              image: busybox:1.36
              command: ["sh", "-c", "until wget -q --spider http://{{ $webServiceName }}:{{ $config->framework->containerPort() }}/up; do echo 'Waiting for web...'; sleep 2; done"]
          containers:
{!! preg_replace('/^(?=.)/m', '    ', '        '.view('k8s.server.dev.container', ['container' => ['name' => 'scheduler', 'command' => $devSchedulerCommand]] + get_defined_vars())->render()) !!}
{!! preg_replace('/^(?=.)/m', '    ', '      '.view('k8s.server.dev.volumes', ['config' => $config])->render()) !!}
