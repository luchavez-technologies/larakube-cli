<?php

namespace App\Commands\App;

use App\Apps\AppFileSets;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * Copies folders into an app's folder set (from a local folder, an archive, or an archive
 * LaraKube Cloud hands over as a short-lived link with its SHA-256), replacing each folder whole,
 * then restarts the app.
 */
class AppFilesPushCommand extends AbstractAppFilesCommand
{
    protected $signature = 'app:files:push
        {environment=local : Environment the app is installed in}
        {--app= : Installed app slug}
        {--path= : A local folder holding one folder per item, or a zip/tar archive of them}
        {--url= : Download the archive from this https link instead of --path}
        {--sha256= : The downloaded archive\'s SHA-256; required with --url}
        {--folder=* : Push only these folders from the source}
        {--domain= : Host of the instance; needed when the app is installed more than once}
        {--set= : Folder set from the app\'s files: block; needed when it declares several}
        {--max-size-mb= : Size limit in MB, overriding the package\'s max_size_mb}
        {--context= : Target a specific kube-context}
        {--json : Emit machine-readable JSON output}';

    protected $description = 'Copy folders into an installed app (Edge Functions, say), replacing each whole, then restart it';

    public function handle(AppFileSets $files): int
    {
        $json = $this->begin();
        $path = trim((string) ($this->option('path') ?? ''));
        $url = trim((string) ($this->option('url') ?? ''));
        if (($path === '') === ($url === '')) {
            return $this->failWith('Pass either --path=<folder or archive> or --url=<link> with --sha256=.');
        }

        $download = null;

        try {
            $target = $this->target();
            $set = $target['set'];

            if ($url !== '') {
                $download = TemporaryDirectory::make();
                $path = $this->download($url, (string) ($this->option('sha256') ?? ''), $download->path('upload.bin'), $set['max_size_mb']);
            }

            if (! $json) {
                $this->line("  Copying into {$target['spec']->name} ({$set['name']}) and restarting it...");
            }
            $only = array_values(array_filter(array_map('strval', (array) $this->option('folder')), fn (string $f): bool => $f !== ''));
            $pushed = $files->push($target['kubectl'], $target['namespace'], $target['spec'], $target['instance'], $set, $path, $only);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->failWith($e->getMessage());
        } finally {
            $download?->delete();
        }

        $rows = array_map(fn (string $f): array => ['name' => $f, 'url' => AppFileSets::url($set['url'], $target['host'], $f)], $pushed);

        if ($json) {
            $this->jsonOutput(['success' => true, 'set' => $set['name'], 'folders' => $rows]);

            return 0;
        }

        $this->laraKubeInfo('Pushed '.count($pushed).' folder(s).');
        foreach ($rows as $row) {
            $this->line('  '.$row['name'].($row['url'] !== null ? "  <fg=blue>{$row['url']}</>" : ''));
        }

        return 0;
    }

    /** Download the archive, refusing anything over the limit or with a different checksum. */
    private function download(string $url, string $sha256, string $to, int $limitMb): string
    {
        if (! str_starts_with($url, 'https://')) {
            throw new InvalidArgumentException('--url must be an https link.');
        }
        if (preg_match('/^[a-f0-9]{64}$/i', $sha256) !== 1) {
            throw new InvalidArgumentException('Pass --sha256=<the archive\'s SHA-256> with --url.');
        }

        try {
            $limit = $limitMb * 1024 * 1024;
            $response = Http::timeout(120)->withOptions([
                'sink' => $to,
                // Stop before writing an archive that announces itself as too large, and stop
                // mid-download if one without a size grows past the limit.
                'on_headers' => function ($headers) use ($limit, $limitMb): void {
                    if ((int) $headers->getHeaderLine('Content-Length') > $limit) {
                        throw new InvalidArgumentException("The archive is larger than this app's {$limitMb} MB limit.");
                    }
                },
                'progress' => function ($total, $downloaded) use ($limit, $limitMb): void {
                    if ($downloaded > $limit) {
                        throw new InvalidArgumentException("The archive is larger than this app's {$limitMb} MB limit.");
                    }
                },
            ])->get($url);
        } catch (Throwable $e) {
            $tooLarge = $e instanceof InvalidArgumentException ? $e : ($e->getPrevious() instanceof InvalidArgumentException ? $e->getPrevious() : null);
            if ($tooLarge !== null) {
                throw $tooLarge;
            }
            throw new RuntimeException('Could not download the archive: '.$e->getMessage(), previous: $e);
        }
        if (! $response->successful()) {
            throw new RuntimeException("Could not download the archive (HTTP {$response->status()}).");
        }
        if (! is_file($to)) {
            file_put_contents($to, $response->body());
        }

        if (filesize($to) > $limitMb * 1024 * 1024) {
            throw new InvalidArgumentException("The archive is larger than this app's {$limitMb} MB limit.");
        }
        if (! hash_equals(strtolower($sha256), (string) hash_file('sha256', $to))) {
            throw new InvalidArgumentException('The downloaded archive does not match its SHA-256, so nothing was changed.');
        }

        return $to;
    }
}
