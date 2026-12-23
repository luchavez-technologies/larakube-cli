<?php

/*
 * The nightly starter check's helper. LaraKube Cloud starts new apps from each framework's official
 * starter release; this does the same on a CI runner so a starter that changed under us shows up here
 * first, not when a customer presses Create.
 *
 *   php .github/scripts/starter-check.php list              The slugs with a starter, as JSON.
 *   php .github/scripts/starter-check.php prepare <slug> <dir>
 *       Unpacks the newest release into <dir> (without its top folder), names it as Cloud does, and
 *       writes <dir>.json: the repo snapshot `cloud:repo:questions` and `cloud:repo:files` read.
 */

require __DIR__.'/../../vendor/autoload.php';

use LaraKube\Frameworks\Frameworks;

const NAME = 'starter-check';

function fail(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

function github(string $path): string
{
    $headers = ['User-Agent: larakube-starter-check', 'Accept: application/vnd.github+json'];
    if (($token = getenv('GITHUB_TOKEN')) !== false && $token !== '') {
        $headers[] = "Authorization: Bearer {$token}";
    }

    $curl = curl_init("https://api.github.com{$path}");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 120]);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if (! is_string($body) || $status >= 400) {
        fail("GitHub answered {$status} for {$path}.");
    }

    return $body;
}

$frameworks = (new Frameworks)->all();

if (($argv[1] ?? '') === 'list') {
    echo json_encode(array_values(array_keys(array_filter($frameworks, fn ($framework): bool => $framework->starter !== null)))), PHP_EOL;
    exit(0);
}

[$command, $slug, $dir] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];
if ($command !== 'prepare' || $dir === '') {
    fail('Usage: starter-check.php list | prepare <slug> <dir>');
}
$starter = ($frameworks[$slug] ?? null)?->starter ?? fail("{$slug} has no starter.");

$tag = (string) (json_decode(github("/repos/{$starter->repository}/releases/latest"), true)['tag_name'] ?? '');
$tag !== '' || fail("{$starter->repository} has no release.");
echo "{$slug}: {$starter->repository} {$tag}", PHP_EOL;

$tarball = tempnam(sys_get_temp_dir(), 'starter').'.tar.gz';
file_put_contents($tarball, github("/repos/{$starter->repository}/tarball/{$tag}"));

$files = [];
foreach (new RecursiveIteratorIterator(new PharData($tarball)) as $entry) {
    $path = substr($entry->getPathname(), strlen('phar://'.$tarball) + 1);
    $path = explode('/', $path, 2)[1] ?? '';
    if ($path !== '' && $entry->isFile()) {
        $files[$path] = (string) file_get_contents($entry->getPathname());
    }
}
unlink($tarball);

$files = $starter->name($files, NAME);
$snapshot = ['name' => 'larakube/'.NAME, 'framework' => $slug, 'files' => [], 'paths' => []];
foreach ($files as $path => $contents) {
    @mkdir(dirname("{$dir}/{$path}"), 0755, true);
    file_put_contents("{$dir}/{$path}", $contents);
    if (mb_check_encoding($contents, 'UTF-8')) {
        $snapshot['files'][$path] = $contents;
    } else {
        $snapshot['paths'][] = $path;
    }
}

file_put_contents("{$dir}.json", json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo count($files), ' files', PHP_EOL;
