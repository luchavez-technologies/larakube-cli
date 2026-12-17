<?php

namespace App\Services\Scaffolding;

use Illuminate\Support\Facades\Process;

/**
 * The Laravel CLI installed on this computer. Laravel Go and Rust apps are created with it when
 * their toolchain is here too: `laravel new` compiles the app, and only a compile on this
 * computer leaves something the developer's own `cargo run` or `go run .` can reuse.
 */
final class HostLaravelCli
{
    /** @param  'go'|'rust'  $language */
    public static function canCreate(string $language): bool
    {
        $compiler = $language === 'rust' ? 'cargo' : 'go';
        $help = Process::run("command -v {$compiler} >/dev/null && command -v npm >/dev/null && laravel new --help");

        // The older Composer installer is also called `laravel`, and only creates PHP apps.
        return $help->successful() && str_contains($help->output(), "--{$language}");
    }

    /**
     * @param  'go'|'rust'  $language
     * @param  list<string>  $flags
     */
    public static function command(string $directory, string $appName, string $language, array $flags = []): string
    {
        $arguments = implode(' ', array_map(escapeshellarg(...), [$appName, "--{$language}", ...$flags]));

        return 'cd '.escapeshellarg($directory)." && laravel new {$arguments}";
    }
}
