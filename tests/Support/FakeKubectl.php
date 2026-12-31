<?php

namespace Tests\Support;

use App\Data\ResourceRef;
use Closure;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * An in-memory cluster behind App\Services\Kubectl, for tests. It understands
 * the argument lists Kubectl sends, so tests assert on objects ("this Secret
 * exists with this value") rather than on command strings.
 *
 * Any command that isn't a Kubectl call gets an empty success, like a
 * catch-all Process::fake().
 */
final class FakeKubectl
{
    /** @var array<string, array<string, mixed>> key => object */
    private array $objects = [];

    /** @var list<ResourceRef> */
    private array $deleted = [];

    /** @var list<array{namespace: string, target: string, command: list<string>, stdin: ?string}> */
    private array $execs = [];

    /** @var list<list<string>> every argument list received */
    private array $calls = [];

    /** @var array<string, string> Ref key => failure log when a simulated Job should fail */
    private array $failedJobs = [];

    /** @var array<string, string> Ref key => failure error when `rollout status` should fail */
    private array $failedRollouts = [];

    /** @var array<string, array<string, mixed>|null> */
    private array $rolloutPods = [];

    /** @var (Closure(list<string>, ?string): string)|null what `exec` prints, from its command and stdin */
    private ?Closure $execReply = null;

    public static function install(): self
    {
        $fake = new self;
        Process::fake(['*' => fn (PendingProcess $process) => $fake->handle($process)]);

        return $fake;
    }

    /** Seed an object as if it already existed on the cluster. */
    public function with(array $object): self
    {
        $this->objects[$this->key($object)] = $object;

        return $this;
    }

    public function has(ResourceRef $ref): bool
    {
        return isset($this->objects[$this->refKey($ref)]);
    }

    public function object(ResourceRef $ref): ?array
    {
        return $this->objects[$this->refKey($ref)] ?? null;
    }

    /** A Secret's decoded value, as the cluster would hold it. */
    public function secretValue(string $namespace, string $name, string $key): ?string
    {
        $data = $this->object(new ResourceRef('Secret', $name, $namespace))['data'][$key] ?? null;

        return $data !== null ? (string) base64_decode((string) $data) : null;
    }

    /** @return list<ResourceRef> */
    public function deleted(): array
    {
        return $this->deleted;
    }

    /** @param  Closure(list<string>, ?string): string  $reply */
    public function onExec(Closure $reply): self
    {
        $this->execReply = $reply;

        return $this;
    }

    /** Mark a Job name as failing when applied, returning `$logs` from `kubectl logs job/<name>`. */
    public function failJob(string $namespace, string $name, string $logs = 'step failed'): self
    {
        $this->failedJobs[$this->refKey(new ResourceRef('Job', $name, $namespace))] = $logs;

        return $this;
    }

    /**
     * Mark a workload rollout status check as failing, and optionally the pod it leaves behind.
     *
     * @param  array<string, mixed>|null  $pod
     */
    public function failRollout(string $namespace, string $kind, string $name, string $error = 'rollout failed', ?array $pod = null): self
    {
        $key = $this->refKey(new ResourceRef($kind, $name, $namespace));
        $this->failedRollouts[$key] = $error;
        $this->rolloutPods[$key] = $pod;

        return $this;
    }

    /** @return list<array{namespace: string, target: string, command: list<string>, stdin: ?string}> */
    public function execs(): array
    {
        return $this->execs;
    }

    /** @return list<list<string>> */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * Split like the shell: words are separated by whitespace, and adjacent
     * bare and single-quoted pieces join into one word (jsonpath='{...}').
     *
     * @return list<string>
     */
    public static function shellWords(string $args): array
    {
        $words = [];
        $word = null;
        $length = strlen($args);

        for ($i = 0; $i < $length; $i++) {
            $char = $args[$i];

            if ($char === "'") {
                $end = strpos($args, "'", $i + 1);
                $end = $end === false ? $length : $end;
                $word = ($word ?? '').substr($args, $i + 1, $end - $i - 1);
                $i = $end;
            } elseif ($char === '\\' && $i + 1 < $length) {
                $word = ($word ?? '').$args[++$i];
            } elseif (ctype_space($char)) {
                if ($word !== null) {
                    $words[] = $word;
                    $word = null;
                }
            } else {
                $word = ($word ?? '').$char;
            }
        }

        if ($word !== null) {
            $words[] = $word;
        }

        return $words;
    }

    private function handle(PendingProcess $process)
    {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
        $args = $this->kubectlArgs($command);

        if ($args === null) {
            return Process::result(output: '');
        }

        $this->calls[] = $args;
        $namespace = $this->option($args, '-n');

        return match ($args[0] ?? '') {
            'apply' => $this->apply((string) $process->input, $namespace),
            'delete' => $this->delete($args, (string) $namespace),
            'get' => $this->get($args, (string) $namespace),
            'logs' => $this->logs($args, (string) $namespace),
            'exec' => $this->exec($args, (string) $namespace, $process->input !== null ? (string) $process->input : null),
            'patch' => $this->patch($args, (string) $namespace, (string) $process->input),
            'rollout' => $this->rollout($args, (string) $namespace),
            // What a command asks of a kubeconfig file it was handed: its context, then the merged file.
            'config' => Process::result(output: match (true) {
                in_array('--flatten', $args, true) => "apiVersion: v1\nkind: Config\n",
                in_array('--kubeconfig', $args, true) => 'larakube-cloud-installer',
                default => '',
            }),
            default => Process::result(output: ''),
        };
    }

    /**
     * The arguments after `kubectl` (and its `--context`), or null when the
     * command isn't a Kubectl call. Arguments are bare or single-quoted.
     *
     * @return list<string>|null
     */
    private function kubectlArgs(string $command): ?array
    {
        if (preg_match("/(?:^| )kubectl(?: --context '(?:[^']|'\\\\'')*')? (.*)$/s", $command, $m) !== 1) {
            return null;
        }

        return self::shellWords($m[1]);
    }

    /** `patch KIND NAME --type=merge|strategic --patch-file=/dev/stdin`: a merge patch on an object that must exist. */
    private function patch(array $args, string $namespace, string $patch)
    {
        $ref = new ResourceRef($args[1] ?? '', $args[2] ?? '', $namespace);
        $object = $this->object($ref);

        if ($object === null) {
            return Process::result(errorOutput: "Error from server (NotFound): {$args[1]} \"{$args[2]}\" not found", exitCode: 1);
        }

        $this->objects[$this->refKey($ref)] = in_array('--type=strategic', $args, true)
            ? self::strategicMerge($object, (array) json_decode($patch, true))
            : array_replace_recursive($object, (array) json_decode($patch, true));

        return Process::result(output: "{$args[1]}/{$args[2]} patched");
    }

    /** Named list items are matched by name, and null removes a field, as Kubernetes does. */
    private static function strategicMerge(array $object, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if ($value === null) {
                unset($object[$key]);
            } elseif (is_array($value) && array_is_list($value) && isset($value[0]['name'])) {
                foreach ($value as $item) {
                    $at = array_search($item['name'], array_column($object[$key] ?? [], 'name'), true);
                    $at === false ? $object[$key][] = $item : $object[$key][$at] = self::strategicMerge($object[$key][$at], $item);
                }
            } else {
                $object[$key] = is_array($value) ? self::strategicMerge((array) ($object[$key] ?? []), $value) : $value;
            }
        }

        return $object;
    }

    private function apply(string $manifest, ?string $namespace)
    {
        foreach (preg_split('/^---\s*$/m', $manifest) ?: [] as $document) {
            try {
                $object = json_decode($document, true) ?? Yaml::parse($document);
            } catch (Throwable) {
                continue;
            }

            if (is_array($object) && isset($object['kind'], $object['metadata']['name'])) {
                $object['metadata']['namespace'] ??= $namespace ?? 'default';
                $key = $this->key($object);
                if (($object['kind'] ?? '') === 'Job') {
                    $object['status'] = isset($this->failedJobs[$key]) ? ['failed' => 1] : ['succeeded' => 1];
                } elseif (($object['kind'] ?? '') === 'Service' && ($object['spec']['type'] ?? 'ClusterIP') === 'ClusterIP') {
                    // A cluster gives a Service an address, and keeps it for as long as the Service exists.
                    $object['spec']['clusterIP'] ??= $this->objects[$key]['spec']['clusterIP'] ?? '10.43.0.'.(count($this->objects) % 250 + 2);
                } elseif (in_array($object['kind'] ?? '', ['Deployment', 'StatefulSet'], true)) {
                    $replicas = (int) ($object['spec']['replicas'] ?? 1);
                    $object['status'] = ['replicas' => $replicas, 'readyReplicas' => $replicas];
                }
                $this->objects[$key] = $object;
            }
        }

        return Process::result(output: 'configured');
    }

    /** @param  list<string>  $args */
    private function delete(array $args, string $namespace)
    {
        foreach (array_slice($args, 1) as $arg) {
            if (! str_contains($arg, '/') || str_starts_with($arg, '-')) {
                continue;
            }

            [$kind, $name] = explode('/', $arg, 2);
            $ref = new ResourceRef($kind, $name, $namespace);
            $this->deleted[] = $ref;
            unset($this->objects[$this->refKey($ref)]);
        }

        return Process::result(output: 'deleted');
    }

    /** @param  list<string>  $args */
    private function get(array $args, string $namespace)
    {
        $target = $args[1] ?? '';
        $output = $this->option($args, '-o') ?? '';

        // `get secret NAME ... -o jsonpath={.data.KEY}`
        if ($target === 'secret' && str_starts_with($output, 'jsonpath={.data.')) {
            $key = str_replace('\.', '.', substr($output, strlen('jsonpath={.data.'), -1));
            $value = $this->object(new ResourceRef('Secret', $args[2], $namespace))['data'][$key] ?? '';

            return Process::result(output: (string) $value);
        }

        if (str_contains($target, '/')) {
            [$kind, $name] = explode('/', $target, 2);
            $object = $this->object(new ResourceRef($kind, $name, $namespace));

            return Process::result(output: match (true) {
                $object === null => '',
                $output === 'name' => "{$kind}/{$name}",
                default => (string) json_encode($object),
            });
        }

        // `get KIND NAME -n NS -o json`
        $name = $args[2] ?? '';
        if ($name !== '' && ! str_starts_with($name, '-') && $output === 'json') {
            $object = collect($this->objects)->first(fn (array $object): bool => in_array(strtolower($target), [strtolower((string) $object['kind']), strtolower((string) $object['kind']).'s'], true)
                && $object['metadata']['name'] === $name
                && $object['metadata']['namespace'] === $namespace);

            return Process::result(output: $object === null ? '' : (string) json_encode($object));
        }

        // `get KIND -n NS [-l k=v] -o json`, or every namespace with `--all-namespaces` / `-A`
        $selector = $this->option($args, '-l');
        $allNamespaces = in_array('--all-namespaces', $args, true) || in_array('-A', $args, true);
        $items = array_values(array_filter($this->objects, function (array $object) use ($target, $namespace, $selector, $allNamespaces): bool {
            $kind = strtolower((string) $object['kind']);
            $wanted = strtolower($target);
            if (! in_array($wanted, [$kind, "{$kind}s", "{$kind}es"], true) || (! $allNamespaces && $kind !== 'node' && ($object['metadata']['namespace'] ?? 'default') !== $namespace)) {
                return false;
            }

            foreach ($selector !== null ? explode(',', $selector) : [] as $pair) {
                [$k, $v] = explode('=', $pair, 2);
                if (($object['metadata']['labels'][$k] ?? null) !== $v) {
                    return false;
                }
            }

            return true;
        }));

        return Process::result(output: (string) json_encode(['items' => $items]));
    }

    /** @param  list<string>  $args */
    private function rollout(array $args, string $namespace)
    {
        $sub = $args[1] ?? '';
        $target = $args[2] ?? '';
        if ($sub === 'status' && str_contains($target, '/')) {
            [$kind, $name] = explode('/', $target, 2);
            $key = $this->refKey(new ResourceRef($kind, $name, $namespace));
            if (isset($this->failedRollouts[$key])) {
                if (($this->rolloutPods[$key] ?? null) !== null) {
                    $this->with($this->rolloutPods[$key]);
                }

                return Process::result(output: '', errorOutput: $this->failedRollouts[$key], exitCode: 1);
            }
        }

        return Process::result(output: '');
    }

    /** @param  list<string>  $args */
    private function logs(array $args, string $namespace)
    {
        $target = $args[1] ?? '';
        if (str_contains($target, '/')) {
            [$kind, $name] = explode('/', $target, 2);
            $key = $this->refKey(new ResourceRef(ucfirst($kind), $name, $namespace));
            if (isset($this->failedJobs[$key])) {
                return Process::result(output: $this->failedJobs[$key]);
            }
        }

        return Process::result(output: '');
    }

    /** @param  list<string>  $args */
    private function exec(array $args, string $namespace, ?string $stdin)
    {
        $separator = array_search('--', $args, true);
        $flags = array_slice($args, 1, $separator === false ? null : $separator - 1);
        $target = array_values(array_filter($flags, fn (string $a) => str_contains($a, '/')))[0] ?? '';

        $this->execs[] = [
            'namespace' => $namespace,
            'target' => $target,
            'command' => $separator === false ? [] : array_values(array_slice($args, $separator + 1)),
            'stdin' => $stdin,
        ];

        $command = $separator === false ? [] : array_values(array_slice($args, $separator + 1));

        return Process::result(output: $this->execReply !== null ? ($this->execReply)($command, $stdin) : '');
    }

    /** @param  list<string>  $args */
    private function option(array $args, string $flag): ?string
    {
        $index = array_search($flag, $args, true);

        return $index !== false ? ($args[$index + 1] ?? null) : null;
    }

    private function key(array $object): string
    {
        return $this->refKey(new ResourceRef($object['kind'], $object['metadata']['name'], $object['metadata']['namespace'] ?? 'default'));
    }

    private function refKey(ResourceRef $ref): string
    {
        return strtolower($ref->key());
    }
}
