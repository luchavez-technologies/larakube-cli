<?php

namespace App\Apps;

use App\Http\Integrations\LaraKubeCloud\LaraKubeCloudConnector;
use App\Http\Integrations\LaraKubeCloud\Requests\LatestRelease;
use App\Http\Integrations\LaraKubeCloud\Requests\ShowRelease;
use App\Http\Integrations\LaraKubeCloud\Requests\SigningKeys;
use App\Support\Templates\ReleaseVerifier;
use App\Support\Templates\TrustedKeys;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Saloon\Http\Response;
use Throwable;

/**
 * Downloads, verifies (Ed25519 signature + SHA-256 file hashes), and caches
 * signed `app.yaml` packages under `~/.larakube/apps/{slug}/{version}/`.
 */
final class AppReleaseStore
{
    public function __construct(
        private readonly ?LaraKubeCloudConnector $connector = null,
    ) {}

    public function root(): string
    {
        return home_path('.larakube/apps');
    }

    /**
     * Downloads and verifies a signed data-app release from LaraKube Cloud and returns its local directory.
     */
    public function download(string $slug, ?string $version = null, string $engine = 'default'): string
    {
        $cleanSlug = strtolower(trim($slug));
        if ($cleanSlug === '' || preg_match('/^[a-z0-9][a-z0-9-]*$/', $cleanSlug) !== 1) {
            throw new RuntimeException("Invalid app slug '{$slug}'.");
        }

        $trimmedVersion = $version !== null ? trim($version) : null;
        if ($trimmedVersion === '') {
            $trimmedVersion = null;
        }

        $connector = $this->connector ?? new LaraKubeCloudConnector;
        $request = ($trimmedVersion !== null && $trimmedVersion !== 'latest')
            ? new ShowRelease($cleanSlug, $trimmedVersion, $engine, [1])
            : new LatestRelease($cleanSlug, $engine, [1], 'app-yaml');

        try {
            $response = $connector->send($request);
        } catch (Throwable $e) {
            throw new RuntimeException("Failed to fetch app release for '{$cleanSlug}': {$e->getMessage()}", 0, $e);
        }

        if ($response->status() === 402) {
            throw new RuntimeException('This app needs a LaraKube Cloud plan.');
        }

        if (! $response->successful()) {
            throw new RuntimeException($this->extractErrorMessage($response, "LaraKube Cloud returned HTTP {$response->status()} for '{$cleanSlug}'."));
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw new RuntimeException('Invalid release payload from LaraKube Cloud.');
        }

        [$manifestVersion, $files] = $this->verified($payload, $cleanSlug, TrustedKeys::withoutRevoked($this->fetchRevokedKeyIds($connector)), null);

        if ($trimmedVersion !== null && $trimmedVersion !== 'latest' && $manifestVersion !== $trimmedVersion) {
            throw new RuntimeException("Requested version '{$trimmedVersion}' does not match signed version '{$manifestVersion}'.");
        }

        return $this->writeVerifiedRelease($cleanSlug, $manifestVersion, $files, $trimmedVersion === null || $trimmedVersion === 'latest');
    }

    /**
     * Verifies a team release LaraKube Cloud handed over for one install, and caches it like a downloaded
     * release. Only a team key verifies it, and only for the team its signed manifest names: a team
     * release is never served for download, and installs for no other team.
     *
     * @return array{0: string, 1: string} the version, then its local directory
     */
    public function teamRelease(string $slug, string $payloadFile, string $team): array
    {
        $cleanSlug = strtolower(trim($slug));
        if ($cleanSlug === '' || preg_match('/^[a-z0-9][a-z0-9-]*$/', $cleanSlug) !== 1) {
            throw new RuntimeException("Invalid app slug '{$slug}'.");
        }
        if (trim($team) === '') {
            throw new RuntimeException('A team release needs the team installing it.');
        }
        if (! is_file($payloadFile)) {
            throw new RuntimeException("Release file '{$payloadFile}' does not exist.");
        }

        $payload = json_decode((string) file_get_contents($payloadFile), true);
        if (! is_array($payload)) {
            throw new RuntimeException('The release file is not a release.');
        }

        $connector = $this->connector ?? new LaraKubeCloudConnector;
        [$version, $files] = $this->verified($payload, $cleanSlug, TrustedKeys::withoutRevoked($this->fetchRevokedKeyIds($connector), team: true), trim($team));

        return [$version, $this->writeVerifiedRelease($cleanSlug, $version, $files, false)];
    }

    /**
     * Checks a release's signature against the keys given, then its app, version, team and files.
     *
     * @param  array<mixed>  $payload
     * @param  array<string, string>  $trustedKeys
     * @param  string|null  $team  The installing team for a team release; null for a store release
     * @return array{0: string, 1: array<string, string>}
     */
    private function verified(array $payload, string $slug, array $trustedKeys, ?string $team): array
    {
        $manifest = $payload['manifest'] ?? null;
        $signature = $payload['signature'] ?? null;
        $keyId = $payload['key_id'] ?? null;

        if (! is_array($manifest) || ! is_string($signature) || $signature === '' || ! is_string($keyId) || $keyId === '') {
            throw new RuntimeException('Release response is missing manifest, signature, or key_id.');
        }

        $publicKey = $trustedKeys[$keyId] ?? null;
        if ($publicKey === null) {
            throw new RuntimeException("Untrusted or revoked signing key '{$keyId}'.");
        }

        if (! ReleaseVerifier::verify($manifest, $signature, $publicKey)) {
            throw new RuntimeException('Release signature verification failed.');
        }

        if (($manifest['app'] ?? null) !== $slug) {
            throw new RuntimeException("Manifest app mismatch for '{$slug}'.");
        }

        // A store release names no team. A team release must name the one installing it.
        $signedTeam = $manifest['team'] ?? null;
        if ($team === null && $signedTeam !== null) {
            throw new RuntimeException("Release '{$slug}' belongs to one team and can't be installed from the store.");
        }
        if ($team !== null && (! is_string($signedTeam) || ! hash_equals($signedTeam, $team))) {
            throw new RuntimeException("Release '{$slug}' was made for another team.");
        }

        $manifestVersion = (string) ($manifest['version'] ?? '');
        if ($manifestVersion === '' || str_contains($manifestVersion, '..') || str_contains($manifestVersion, '/') || str_contains($manifestVersion, '\\')) {
            throw new RuntimeException('Manifest version is missing or invalid.');
        }

        $manifestFiles = $manifest['files'] ?? null;
        if (! is_array($manifestFiles) || ! array_key_exists('app.yaml', $manifestFiles)) {
            throw new RuntimeException("Release '{$slug}' v{$manifestVersion} is not an app.yaml package.");
        }

        $files = $this->normalizeFiles($payload['files'] ?? null);
        $this->verifyFilesMatchManifest($manifestFiles, $files);

        return [$manifestVersion, $files];
    }

    /**
     * @return array<string, string>
     */
    private function normalizeFiles(mixed $rawFiles): array
    {
        if (! is_array($rawFiles) || $rawFiles === []) {
            throw new RuntimeException('Release payload contains no files.');
        }

        $normalized = [];
        if (array_is_list($rawFiles)) {
            foreach ($rawFiles as $item) {
                if (! is_array($item) || ! is_string($item['path'] ?? null) || ! is_string($item['content'] ?? null)) {
                    throw new RuntimeException('Malformed file entry in release payload.');
                }
                $normalized[$item['path']] = $item['content'];
            }

            return $normalized;
        }

        foreach ($rawFiles as $path => $value) {
            if (! is_string($path)) {
                throw new RuntimeException('Malformed file path key in release payload.');
            }
            if (is_string($value)) {
                $normalized[$path] = $value;
            } elseif (is_array($value) && is_string($value['content'] ?? null)) {
                $normalized[$path] = $value['content'];
            } else {
                throw new RuntimeException("Malformed content for file '{$path}'.");
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $manifestFiles
     * @param  array<string, string>  $returnedFiles
     */
    private function verifyFilesMatchManifest(array $manifestFiles, array $returnedFiles): void
    {
        $expectedPaths = array_map('strval', array_keys($manifestFiles));
        $actualPaths = array_map('strval', array_keys($returnedFiles));
        sort($expectedPaths, SORT_STRING);
        sort($actualPaths, SORT_STRING);

        if ($expectedPaths !== $actualPaths) {
            throw new RuntimeException('Returned files do not match manifest file list.');
        }

        foreach ($manifestFiles as $path => $expectedDigest) {
            $path = (string) $path;
            $validPath = $path === 'app.yaml' || preg_match('#^manifests/[a-z0-9][a-z0-9_./-]*\.yaml$#', $path) === 1;
            if (! $validPath || str_contains($path, '..')) {
                throw new RuntimeException("Invalid app release file path '{$path}'.");
            }

            $actualDigest = 'sha256:'.hash('sha256', $returnedFiles[$path]);
            if (! is_string($expectedDigest) || ! hash_equals($expectedDigest, $actualDigest)) {
                throw new RuntimeException("File hash mismatch for '{$path}'.");
            }
        }
    }

    /**
     * @param  array<string, string>  $files
     */
    private function writeVerifiedRelease(string $slug, string $version, array $files, bool $updateLatest): string
    {
        $baseDir = "{$this->root()}/{$slug}";
        $versionDir = "{$baseDir}/{$version}";
        File::ensureDirectoryExists($baseDir, 0755);

        $tempDir = "{$this->root()}/.tmp-{$slug}-".bin2hex(random_bytes(8));
        File::ensureDirectoryExists($tempDir, 0755);

        try {
            foreach ($files as $rel => $content) {
                $target = "{$tempDir}/{$rel}";
                File::ensureDirectoryExists(dirname($target), 0755);
                File::put($target, $content);
            }

            if (is_dir($versionDir)) {
                File::deleteDirectory($versionDir);
            }

            if (! @rename($tempDir, $versionDir)) {
                throw new RuntimeException("Failed to write verified release to '{$versionDir}'.");
            }

            if ($updateLatest) {
                $latestDir = "{$baseDir}/latest";
                if (is_dir($latestDir)) {
                    File::deleteDirectory($latestDir);
                }
                File::copyDirectory($versionDir, $latestDir);
            }
        } catch (Throwable $e) {
            if (is_dir($tempDir)) {
                File::deleteDirectory($tempDir);
            }

            throw $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e);
        }

        return $versionDir;
    }

    /**
     * @return list<string>
     */
    private function fetchRevokedKeyIds(LaraKubeCloudConnector $connector): array
    {
        try {
            $response = $connector->send(new SigningKeys);
            if (! $response->successful()) {
                return [];
            }

            $body = $response->json();
            $items = $body['keys'] ?? $body['data'] ?? (is_array($body) && array_is_list($body) ? $body : []);
            if (! is_array($items)) {
                return [];
            }

            $revoked = [];
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $id = $item['key_id'] ?? $item['id'] ?? null;
                $isRevoked = ($item['revoked'] ?? false) === true || ! empty($item['revoked_at']);
                if (is_string($id) && $id !== '' && $isRevoked) {
                    $revoked[] = $id;
                }
            }

            return $revoked;
        } catch (Throwable) {
            return [];
        }
    }

    private function extractErrorMessage(Response $response, string $fallback): string
    {
        $json = $response->json();
        if (is_array($json) && is_string($json['message'] ?? null) && $json['message'] !== '') {
            return $json['message'];
        }

        return $fallback;
    }
}
