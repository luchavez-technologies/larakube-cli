<?php

namespace App\Services\Storage;

use App\Data\KubectlResult;
use App\Services\Kubectl;

/**
 * Tries a bucket and copies files between buckets, from one short-lived pod in the app's own namespace:
 * what works there works for the app. Files go straight from one storage to the other, so a server
 * with a full disk can still move them off. Keys reach the pod on stdin, never in its spec.
 */
final readonly class BucketCopier
{
    /** rclone keeps each file's type and details, and continues where an earlier copy stopped. */
    public const IMAGE = 'rclone/rclone:1.76.1';

    private const COPY_TIMEOUT = 6 * 3600;

    /** Two files at a time in small parts, so the copy stays gentle on a small server. */
    private const GENTLE = '--transfers 2 --checkers 4 --s3-chunk-size 8M --s3-upload-concurrency 2 --buffer-size 4M --retries 5';

    public function __construct(private Kubectl $kube) {}

    /**
     * Writes, reads and deletes a small file, and opens it at the public address when there is one.
     *
     * @return array{ok: bool, public: bool|null, reason: string|null}
     */
    public function check(string $namespace, OutsideBucket $bucket): array
    {
        $file = '.larakube-check-'.bin2hex(random_bytes(6));
        $script = <<<'SH'
            set -e
            echo larakube | rclone rcat "to:$1/$2"
            [ "$(rclone cat "to:$1/$2")" = larakube ]
            if [ -n "$3" ]; then
              if [ "$(wget -q -T 15 -O - "$3/$2" 2>/dev/null)" = larakube ]; then echo PUBLIC=yes; else echo PUBLIC=no; fi
            fi
            rclone deletefile "to:$1/$2"
            echo CHECKED=yes
            SH;

        $result = $this->run($namespace, $script, ['to' => $bucket], [$bucket->bucket, $file, (string) $bucket->publicUrl], 300);
        $ok = $result->ok && str_contains($result->output, 'CHECKED=yes');

        return [
            'ok' => $ok,
            'public' => $bucket->publicUrl === null ? null : str_contains($result->output, 'PUBLIC=yes'),
            'reason' => $ok ? null : $this->reason($result, [$bucket]),
        ];
    }

    /**
     * Copies what the new bucket doesn't have yet. A file changed there since is newer, and is left alone.
     * Nothing is deleted on either side.
     *
     * @return array{ok: bool, files: int|null, bytes: int|null, reason: string|null}
     */
    public function copy(string $namespace, OutsideBucket $from, OutsideBucket $to): array
    {
        $script = 'set -e; rclone copy "from:$1" "to:$2" --update --use-server-modtime --metadata '.self::GENTLE
            .'; echo "SIZE=$(rclone size "from:$1" --json)"';
        $result = $this->run($namespace, $script, ['from' => $from, 'to' => $to], [$from->bucket, $to->bucket], self::COPY_TIMEOUT);

        preg_match('/^SIZE=(\{.*\})\s*$/m', $result->output, $found);
        $size = json_decode($found[1] ?? '', true);
        $ok = $result->ok && is_array($size);

        return [
            'ok' => $ok,
            'files' => is_array($size) ? (int) ($size['count'] ?? 0) : null,
            'bytes' => is_array($size) ? (int) ($size['bytes'] ?? 0) : null,
            'reason' => $ok ? null : $this->reason($result, [$from, $to]),
        ];
    }

    /**
     * @param  array<string, OutsideBucket>  $buckets  by the name the script calls them
     * @param  list<string>  $arguments
     */
    private function run(string $namespace, string $script, array $buckets, array $arguments, int $timeout): KubectlResult
    {
        $lines = [];
        $read = '';
        foreach ($buckets as $name => $bucket) {
            $settings = [
                'TYPE' => 's3',
                'PROVIDER' => $bucket->isCloudflare() ? 'Cloudflare' : 'Other',
                'ENDPOINT' => $bucket->endpoint,
                'REGION' => $bucket->region,
                'ACCESS_KEY_ID' => $bucket->accessKey,
                'SECRET_ACCESS_KEY' => $bucket->secretKey,
                // A key for one bucket may not ask whether the bucket exists, or create it.
                'NO_CHECK_BUCKET' => 'true',
            ];
            foreach ($settings as $key => $value) {
                $variable = 'RCLONE_CONFIG_'.strtoupper($name).'_'.$key;
                $read .= "IFS= read -r {$variable}; export {$variable}; ";
                $lines[] = str_replace(["\r", "\n"], '', $value);
            }
        }

        return $this->kube->raw([
            'run', 'storage-copy-'.bin2hex(random_bytes(3)), '-n', $namespace,
            '--rm', '-i', '--restart=Never', '--quiet', '--image='.self::IMAGE,
            '--command', '--', 'sh', '-c', $read.$script, 'sh', ...$arguments,
        ], implode("\n", $lines)."\n", $timeout);
    }

    /** @param  list<OutsideBucket>  $buckets */
    private function reason(KubectlResult $result, array $buckets): string
    {
        $text = $result->error."\n".$result->output;
        $known = match (true) {
            str_contains($text, 'InvalidAccessKeyId'), str_contains($text, 'SignatureDoesNotMatch') => 'The access key or its secret is not right.',
            str_contains($text, 'NoSuchBucket'), str_contains($text, 'directory not found') => 'There is no bucket with that name there.',
            str_contains($text, 'AccessDenied'), str_contains($text, '403') => 'The key may not read, write and delete files in this bucket.',
            str_contains($text, 'no such host'), str_contains($text, 'connection refused') => 'Nothing answers at that endpoint.',
            default => null,
        };
        if ($known !== null) {
            return $known;
        }

        // kubectl adds its own line about the pod; rclone's is the one that explains.
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn (string $line): bool => $line !== '' && ! str_starts_with($line, 'pod ')));
        $last = $lines === [] ? 'The storage gave no reason.' : (string) end($lines);
        foreach ($buckets as $bucket) {
            $last = str_replace([$bucket->secretKey, $bucket->accessKey], '***', $last);
        }

        return $last;
    }
}
