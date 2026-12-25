<?php

namespace App\Commands\Cloud;

use App\Apps\AppFileSets;
use App\Http\Integrations\CloudUpload\CloudUploadConnector;
use App\Http\Integrations\CloudUpload\Requests\DownloadUploadRequest;
use InvalidArgumentException;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Throwable;

/**
 * Copies the folders in an archive a person uploaded to LaraKube Cloud into an installed app,
 * replacing each whole, then restarts it. LaraKube Cloud keeps the archive and names where to
 * fetch it, since a job's own files can't hold one.
 */
class CloudAppsFilesPushCommand extends AbstractCloudAppFilesCommand
{
    protected $signature = 'cloud:apps:files:push
        {--kubeconfig= : Kubeconfig with a short-lived token for this cluster}
        {--app= : Installed app slug}
        {--domain= : The app\'s host}
        {--guest= : Guest team token when the app is in an isolated guest namespace}
        {--set= : Folder set from the app\'s files: block; needed when it declares several}
        {--upload-file= : JSON file naming the archive: url, token and sha256}
        {--max-size-mb= : Size limit in MB, overriding the package\'s max_size_mb}
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'Copy uploaded folders into an installed app, for LaraKube Cloud with a short-lived kubeconfig';

    public function handle(AppFileSets $files): int
    {
        $this->begin();
        $result = ['success' => false, 'host' => null, 'set' => null, 'folders' => [], 'error' => null];
        $work = TemporaryDirectory::make();

        try {
            $upload = $this->upload();
            $target = $this->target();
            $set = $target['set'];
            $result = [...$result, 'host' => $target['host'], 'set' => $set['name']];

            $archive = $this->download($upload, $work->path('upload.bin'), $set['max_size_mb']);
            $pushed = $files->push($target['kubectl'], $target['namespace'], $target['spec'], $target['instance'], $set, $archive);

            $result['folders'] = array_map(fn (string $folder): array => ['name' => $folder, 'url' => AppFileSets::url($set['url'], $target['host'], $folder)], $pushed);
            $result['success'] = true;
        } catch (Throwable $e) {
            $result['error'] = $e->getMessage();
        } finally {
            $work->delete();
        }

        return $this->finish($result);
    }

    /** @return array{url: string, token: string, sha256: string} */
    private function upload(): array
    {
        $path = trim((string) ($this->option('upload-file') ?? ''));
        $data = $path !== '' && is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($data)) {
            throw new InvalidArgumentException('Pass --upload-file=<JSON file naming the archive>.');
        }

        $url = trim((string) ($data['url'] ?? ''));
        $token = trim((string) ($data['token'] ?? ''));
        $sha256 = strtolower(trim((string) ($data['sha256'] ?? '')));
        if (preg_match('#^https?://#', $url) !== 1 || $token === '' || preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            throw new InvalidArgumentException('The upload file needs a url, a token and the archive\'s sha256.');
        }

        return ['url' => $url, 'token' => $token, 'sha256' => $sha256];
    }

    /**
     * Fetch the archive, refusing one over the limit or with a different checksum.
     *
     * @param  array{url: string, token: string, sha256: string}  $upload
     */
    private function download(array $upload, string $to, int $limitMb): string
    {
        $limit = $limitMb * 1024 * 1024;
        $tooLarge = "The archive is larger than this app's {$limitMb} MB limit.";

        try {
            $response = (new CloudUploadConnector($upload['url']))->send(new DownloadUploadRequest($upload['token']));
        } catch (Throwable $e) {
            throw new RuntimeException('Could not download the archive: '.$e->getMessage(), previous: $e);
        }
        if (! $response->successful()) {
            throw new RuntimeException("Could not download the archive (HTTP {$response->status()}).");
        }
        if ((int) $response->header('Content-Length') > $limit) {
            throw new InvalidArgumentException($tooLarge);
        }

        $body = $response->stream();
        $file = fopen($to, 'wb');
        if ($file === false) {
            throw new RuntimeException('Could not keep the downloaded archive.');
        }

        try {
            $written = 0;
            while (! $body->eof()) {
                $chunk = $body->read(1024 * 64);
                $written += strlen($chunk);
                if ($written > $limit) {
                    throw new InvalidArgumentException($tooLarge);
                }
                fwrite($file, $chunk);
            }
        } finally {
            fclose($file);
        }

        if (! hash_equals($upload['sha256'], (string) hash_file('sha256', $to))) {
            throw new InvalidArgumentException('The downloaded archive does not match its SHA-256, so nothing was changed.');
        }

        return $to;
    }
}
