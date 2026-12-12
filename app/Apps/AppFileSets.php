<?php

namespace App\Apps;

use LaraKube\AppSchema\Vocabulary;

use App\Services\Kubectl;
use FilesystemIterator;
use InvalidArgumentException;
use Phar;
use PharData;
use PharFileInfo;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use SplFileInfo;
use Throwable;
use ZipArchive;
use LaraKube\AppSchema\AppSpec;

/**
 * The folders an app lets people manage on one of its volumes, declared under `files:` in app.yaml
 * (Edge Functions on Supabase, say). Each set names the component and container holding the
 * folder, its path there, and the component to restart after a change.
 *
 * A push replaces each folder whole, so a file deleted locally goes on the server too. Folders
 * arrive from a local directory or an archive (zip or tar, optionally gzipped); archives are
 * refused if they hold links, absolute paths or `..`, and every push is held to the set's size cap.
 */
final class AppFileSets
{
    public const string FOLDER_PATTERN = Vocabulary::FILE_SET_FOLDER_PATTERN;

    public const int DEFAULT_MAX_SIZE_MB = 20;

    /**
     * The set to act on: the named one, or the only one the app declares.
     *
     * @return array{name: string, component: string, container: string, path: string, restart: ?string, max_size_mb: int, protected: list<string>, url: ?string}
     */
    public static function set(AppSpec $spec, ?string $name): array
    {
        $sets = $spec->files;
        if ($sets === []) {
            throw new InvalidArgumentException("{$spec->name} has no folders you can manage.");
        }

        if ($name === null || $name === '') {
            if (count($sets) > 1) {
                throw new InvalidArgumentException("{$spec->name} has several folder sets. Pass --set= with one of: ".implode(', ', array_keys($sets)).'.');
            }
            $name = (string) array_key_first($sets);
        }

        $def = $sets[$name] ?? null;
        if (! is_array($def)) {
            throw new InvalidArgumentException("{$spec->name} has no folder set '{$name}'. Use one of: ".implode(', ', array_keys($sets)).'.');
        }

        $component = (string) ($def['component'] ?? $spec->primaryComponentName());
        $restart = $def['restart'] ?? $component;

        return [
            'name' => $name,
            'component' => $component,
            'container' => (string) ($def['container'] ?? $component),
            'path' => rtrim((string) ($def['path'] ?? ''), '/'),
            'restart' => is_string($restart) && $restart !== '' ? $restart : null,
            'max_size_mb' => max(1, (int) ($def['max_size_mb'] ?? self::DEFAULT_MAX_SIZE_MB)),
            'protected' => array_values(array_map('strval', (array) ($def['protected'] ?? []))),
            'url' => isset($def['url']) && is_string($def['url']) ? $def['url'] : null,
        ];
    }

    /**
     * The folders in the set, as name => last-modified Unix time. Protected and hidden folders
     * are left out.
     *
     * @param  array{component: string, container: string, path: string, protected: list<string>}  $set
     * @return array<string, ?int>
     */
    public function list(Kubectl $kubectl, string $namespace, AppSpec $spec, string $instance, array $set): array
    {
        $result = $kubectl->exec(
            $namespace,
            'deploy/'.$spec->resourceStem($instance, $set['component']),
            ['find', $set['path'], '-mindepth', '1', '-maxdepth', '1', '-type', 'd', '-not', '-name', '.*', '-printf', "%f\t%T@\n"],
            container: $set['container'],
            timeoutSeconds: 60,
        );
        if (! $result->ok) {
            throw new RuntimeException('Could not read the folders: '.trim($result->error ?: $result->output));
        }

        $folders = [];
        foreach (array_filter(explode("\n", trim($result->output))) as $line) {
            [$folder, $modified] = array_pad(explode("\t", $line, 2), 2, '');
            if ($folder !== '' && ! in_array($folder, $set['protected'], true)) {
                $folders[$folder] = is_numeric($modified) ? (int) $modified : null;
            }
        }
        ksort($folders);

        return $folders;
    }

    /**
     * Copy folders into the set and restart its component. `$source` is a directory (each
     * subfolder is pushed) or an archive file whose top level holds the folders.
     *
     * @param  array{component: string, container: string, path: string, restart: ?string, max_size_mb: int, protected: list<string>}  $set
     * @param  list<string>  $only  Push just these folders of the source.
     * @return list<string> The folders pushed.
     */
    public function push(Kubectl $kubectl, string $namespace, AppSpec $spec, string $instance, array $set, string $source, array $only = []): array
    {
        $limit = $set['max_size_mb'] * 1024 * 1024;
        $work = TemporaryDirectory::make();

        try {
            if (is_file($source)) {
                if (filesize($source) > $limit) {
                    throw new InvalidArgumentException("The archive is larger than this app's {$set['max_size_mb']} MB limit.");
                }
                $root = $work->path('unpacked');
                $this->unpack($source, $root, $limit);
            } elseif (is_dir($source)) {
                $root = $source;
            } else {
                throw new InvalidArgumentException("'{$source}' is not a folder or an archive.");
            }

            $folders = $this->folders($root, $only, $set['protected']);
            $tar = $this->tar($root, $folders, $work->path('push.tar'), $limit, $set['max_size_mb']);

            $quoted = implode(' ', array_map('escapeshellarg', $folders));
            $copy = $kubectl->exec(
                $namespace,
                'deploy/'.$spec->resourceStem($instance, $set['component']),
                ['sh', '-c', 'cd '.escapeshellarg($set['path'])." && rm -rf -- {$quoted} && tar -xf -"],
                stdin: (string) file_get_contents($tar),
                container: $set['container'],
                timeoutSeconds: 300,
            );
            if (! $copy->ok) {
                throw new RuntimeException('Copying the folders failed: '.trim($copy->error ?: $copy->output));
            }
        } finally {
            $work->delete();
        }

        $this->restart($kubectl, $namespace, $spec, $instance, $set);

        return $folders;
    }

    /**
     * Delete one folder from the set and restart its component.
     *
     * @param  array{component: string, container: string, path: string, restart: ?string, protected: list<string>}  $set
     */
    public function remove(Kubectl $kubectl, string $namespace, AppSpec $spec, string $instance, array $set, string $folder): void
    {
        self::assertFolderName($folder, $set['protected']);

        $result = $kubectl->exec(
            $namespace,
            'deploy/'.$spec->resourceStem($instance, $set['component']),
            ['rm', '-rf', '--', $set['path'].'/'.$folder],
            container: $set['container'],
            timeoutSeconds: 60,
        );
        if (! $result->ok) {
            throw new RuntimeException("Could not delete '{$folder}': ".trim($result->error ?: $result->output));
        }

        $this->restart($kubectl, $namespace, $spec, $instance, $set);
    }

    /** A folder's public address from the set's `url` template, or null when it has none. */
    public static function url(?string $template, string $host, string $folder): ?string
    {
        return $template === null || $host === '' || str_starts_with($folder, '_')
            ? null
            : strtr($template, ['${host}' => $host, '${folder}' => $folder]);
    }

    /** @param  list<string>  $protected */
    public static function assertFolderName(string $folder, array $protected = []): void
    {
        if (preg_match(self::FOLDER_PATTERN, $folder) !== 1) {
            throw new InvalidArgumentException("'{$folder}' is not a valid folder name. Use letters, numbers, - and _.");
        }
        if (in_array($folder, $protected, true)) {
            throw new InvalidArgumentException("'{$folder}' is managed by the app and can't be changed.");
        }
    }

    /** @param  array{restart: ?string}  $set */
    private function restart(Kubectl $kubectl, string $namespace, AppSpec $spec, string $instance, array $set): void
    {
        if ($set['restart'] === null) {
            return;
        }

        $deployment = $spec->resourceStem($instance, $set['restart']);
        $restart = $kubectl->rolloutRestart($namespace, $deployment);
        $status = $restart->ok ? $kubectl->rolloutStatus($namespace, $deployment, 150) : $restart;
        if (! $status->ok) {
            throw new RuntimeException('The folders were changed, but the app did not come back up: '.trim($status->error ?: $status->output));
        }
    }

    /**
     * The source's top-level folders to push, checked.
     *
     * @param  list<string>  $only
     * @param  list<string>  $protected
     * @return list<string>
     */
    private function folders(string $root, array $only, array $protected): array
    {
        $found = [];
        foreach (new FilesystemIterator($root) as $entry) {
            /** @var SplFileInfo $entry */
            if ($entry->isDir() && ! $entry->isLink() && ! str_starts_with($entry->getFilename(), '.')) {
                $found[] = $entry->getFilename();
            }
        }
        sort($found);

        if ($only !== []) {
            $missing = array_diff($only, $found);
            if ($missing !== []) {
                throw new InvalidArgumentException('Not found in the source: '.implode(', ', $missing).'.');
            }
            $found = array_values(array_intersect($found, $only));
        }

        if ($found === []) {
            throw new InvalidArgumentException('There are no folders to push. Put each one in its own folder at the top level.');
        }

        foreach ($found as $folder) {
            self::assertFolderName($folder, $protected);
        }

        return $found;
    }

    /** Unpack a zip or tar archive, refusing links, absolute paths, `..` and anything over the limit. */
    private function unpack(string $archive, string $into, int $limit): void
    {
        if (! is_dir($into) && ! mkdir($into, 0700, true)) {
            throw new RuntimeException('Could not prepare a folder to unpack the archive.');
        }

        $zip = new ZipArchive;
        if ($zip->open($archive, ZipArchive::RDONLY) === true) {
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = (array) $zip->statIndex($i);
                $name = (string) ($stat['name'] ?? '');
                $this->assertSafeEntry($name);
                $opsys = 0;
                $attr = 0;
                $zip->getExternalAttributesIndex($i, $opsys, $attr);
                if ($opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                    throw new InvalidArgumentException("The archive holds a link ({$name}), which isn't allowed.");
                }
                $total += (int) ($stat['size'] ?? 0);
                if ($total > $limit) {
                    throw new InvalidArgumentException('The unpacked files are larger than '.intdiv($limit, 1048576).' MB.');
                }
            }
            $zip->extractTo($into);
            $zip->close();

            return;
        }

        // PharData picks the format from the file name, so give the archive one that matches
        // its content (a download arrives without a meaningful name).
        $named = dirname($into).'/archive'.(substr((string) file_get_contents($archive, length: 2), 0, 2) === "\x1f\x8b" ? '.tar.gz' : '.tar');
        if (! copy($archive, $named)) {
            throw new RuntimeException('Could not read the archive.');
        }
        $archive = $named;

        try {
            $tar = new PharData($archive);
        } catch (Throwable) {
            throw new InvalidArgumentException('The archive is not a zip or tar file.');
        }

        $total = 0;
        $prefix = 'phar://'.(realpath($archive) ?: $archive).'/';
        foreach (new RecursiveIteratorIterator($tar, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            /** @var PharFileInfo $entry */
            $pathname = $entry->getPathname();
            $relative = str_starts_with($pathname, $prefix) ? substr($pathname, strlen($prefix)) : $pathname;
            $this->assertSafeEntry($relative);
            $total += $entry->isFile() ? $entry->getSize() : 0;
            if ($total > $limit) {
                throw new InvalidArgumentException('The unpacked files are larger than '.intdiv($limit, 1048576).' MB.');
            }
        }
        $tar->extractTo($into, null, true);

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($into, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
            /** @var SplFileInfo $file */
            if ($file->isLink()) {
                throw new InvalidArgumentException("The archive holds a link ({$file->getFilename()}), which isn't allowed.");
            }
        }
    }

    private function assertSafeEntry(string $name): void
    {
        $normalized = str_replace('\\', '/', $name);
        if ($normalized === '' || str_starts_with($normalized, '/') || preg_match('#(^|/)\.\.(/|$)#', $normalized) === 1 || str_contains($normalized, "\0")) {
            throw new InvalidArgumentException("The archive holds a path outside its folder ({$name}), which isn't allowed.");
        }
    }

    /**
     * A tar of the given top-level folders, held to the limit. Links in a local directory are
     * refused too, so nothing outside the folders is copied.
     *
     * @param  list<string>  $folders
     */
    private function tar(string $root, array $folders, string $target, int $limit, int $limitMb): string
    {
        $tar = new PharData($target, 0, null, Phar::TAR);
        $total = 0;

        foreach ($folders as $folder) {
            $base = "{$root}/{$folder}";
            $tar->addEmptyDir($folder);
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
                /** @var SplFileInfo $file */
                $relative = $folder.'/'.substr($file->getPathname(), strlen($base) + 1);
                if ($file->isLink()) {
                    throw new InvalidArgumentException("{$relative} is a link, which isn't allowed.");
                }
                if (str_starts_with($file->getFilename(), '._') || $file->getFilename() === '.DS_Store') {
                    continue;
                }
                if ($file->isDir()) {
                    $tar->addEmptyDir($relative);

                    continue;
                }
                $total += (int) $file->getSize();
                if ($total > $limit) {
                    throw new InvalidArgumentException("The folders are larger than this app's {$limitMb} MB limit.");
                }
                $tar->addFile($file->getPathname(), $relative);
            }
        }

        return $target;
    }
}
