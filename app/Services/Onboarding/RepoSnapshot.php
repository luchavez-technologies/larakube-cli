<?php

namespace App\Services\Onboarding;

use App\Enums\AppFramework;
use InvalidArgumentException;

/**
 * The few files of a repo that LaraKube Cloud read through its GitHub App, handed over as one JSON file:
 * `{"name": "owner/repo", "framework": "laravel", "paths": ["go.sum"], "files": {"composer.json": "…"}}`. `paths` lists files that
 * exist but whose contents aren't needed, such as lockfiles. An optional `"publish": {"image": "owner/repo-app", "branch": "main"}`
 * says what the publisher picked: the image's name, and the branch whose pushes make versions (null for version tags).
 *
 * It's written to an empty folder, so the code that reads a project on disk reads this one the same way.
 * Nothing in it is ever run.
 */
final readonly class RepoSnapshot
{
    private const int MAX_BYTES = 2_000_000;

    /**
     * @param  array<string, string>  $files
     * @param  list<string>  $paths
     */
    private function __construct(
        public string $repository,
        public AppFramework $framework,
        public array $files,
        public array $paths,
        public ?PublishSettings $publish = null,
    ) {}

    public static function fromFile(string $path): self
    {
        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The repo file is missing or too large.');
        }

        $data = json_decode((string) file_get_contents($path), true);
        $name = is_array($data) ? ($data['name'] ?? null) : null;

        if (! is_string($name) || preg_match('#^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$#', $name) !== 1) {
            throw new InvalidArgumentException('The repo file needs a "name" like owner/repo.');
        }

        $framework = AppFramework::tryFrom(is_string($data['framework'] ?? null) ? $data['framework'] : '');
        if ($framework === null || ! RepoQuestions::covers($framework)) {
            throw new InvalidArgumentException('Only these kinds of repo can be set up this way: '.RepoQuestions::coveredLabels().'.');
        }

        $files = [];
        foreach ((array) ($data['files'] ?? []) as $file => $contents) {
            if (! is_string($contents)) {
                throw new InvalidArgumentException("The contents of '{$file}' must be text.");
            }
            $files[self::safePath((string) $file)] = $contents;
        }

        $paths = [];
        foreach ((array) ($data['paths'] ?? []) as $file) {
            $paths[] = self::safePath(is_string($file) ? $file : '');
        }

        $publish = isset($data['publish']) ? PublishSettings::fromArray($name, (array) $data['publish']) : null;

        return new self($name, $framework, $files, $paths, $publish);
    }

    /** The image's name when the publisher picked none: the repo's, which is all GitHub allows in lowercase. */
    public function image(): string
    {
        return $this->publish->image ?? strtolower($this->repository);
    }

    /** Whether the repo has the file, even when its contents weren't handed over. */
    public function has(string $path): bool
    {
        return isset($this->files[$path]) || in_array($path, $this->paths, true);
    }

    public function writeTo(string $directory): void
    {
        foreach ([...array_fill_keys($this->paths, ''), ...$this->files] as $path => $contents) {
            $target = "{$directory}/{$path}";
            if (! is_dir(dirname($target))) {
                mkdir(dirname($target), 0700, true);
            }
            file_put_contents($target, $contents);
        }
    }

    /**
     * Of the given paths, those the folder now holds with other contents than the repo's, by path.
     *
     * @param  list<string>  $candidates
     * @return array<string, string>
     */
    public function changedIn(string $directory, array $candidates): array
    {
        $changed = [];
        foreach ($candidates as $path) {
            if (! is_file("{$directory}/{$path}")) {
                continue;
            }

            $contents = (string) file_get_contents("{$directory}/{$path}");
            // A file the repo has but whose contents weren't handed over was written empty by writeTo().
            $before = $this->files[$path] ?? ($this->has($path) ? '' : null);
            if ($before !== $contents) {
                $changed[$path] = $contents;
            }
        }

        return $changed;
    }

    private static function safePath(string $path): string
    {
        $segments = explode('/', $path);
        if ($path === '' || str_contains($path, '\\') || str_contains($path, "\0") || array_intersect(['', '.', '..', '.git'], $segments) !== []) {
            throw new InvalidArgumentException("'{$path}' is not a path inside a repo.");
        }

        return $path;
    }
}
