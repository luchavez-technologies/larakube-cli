<?php

namespace App\Services\Development;

use LaraKube\Frameworks\Framework;

/**
 * The shell that local development pods run when a framework compiles: one container builds the app
 * on every save and publishes the result, and the server, the queue worker and the scheduler run
 * that published program. So an edit compiles once however many parts the app has, and each part
 * keeps running the last good build while the next one compiles or fails.
 */
class SourceBuild
{
    /** The published program, on the volume every local development container mounts. */
    public const PROGRAM = '/dev-cache/bin/app';

    /**
     * @param  list<string>  $watch
     * @param  list<string>  $extensions
     * @param  list<string>  $exclude
     */
    public function __construct(
        private string $command,
        private string $artifact,
        private array $watch,
        private array $extensions,
        private array $exclude,
    ) {}

    public static function for(?Framework $framework): ?self
    {
        if ($framework?->developmentBuildCommand === null || $framework->developmentBuildArtifact === null) {
            return null;
        }

        return new self(
            $framework->developmentBuildCommand,
            $framework->developmentBuildArtifact,
            $framework->developmentBuildWatch,
            $framework->developmentBuildExtensions,
            $framework->developmentBuildExclude,
        );
    }

    /**
     * Builds now, then again whenever a watched file is newer than the last build. Files are checked
     * by their time and not by events: events from the developer's computer don't reliably cross the mount.
     */
    public function builder(): string
    {
        $program = self::PROGRAM;
        $paths = implode(' ', array_map(escapeshellarg(...), $this->watch));
        $names = implode(' -o ', array_map(fn (string $extension): string => '-name '.escapeshellarg('*.'.$extension), $this->extensions));
        $prune = $this->exclude === [] ? '' : '\( '.implode(' -o ', array_map(fn (string $path): string => '-path '.escapeshellarg('./'.ltrim($path, './')), $this->exclude)).' \) -prune -o ';

        return <<<SH
        mkdir -p "$(dirname {$program})"
        stamp=/tmp/build-stamp
        build() {
          touch "\$stamp.next"
          echo "[build] compiling..."
          if {$this->command}; then
            artifact="{$this->artifact}"
            if cmp -s "\$artifact" {$program}; then
              echo "[build] nothing changed in the program"
            else
              cp "\$artifact" {$program}.next && mv -f {$program}.next {$program} && echo "[build] ready"
            fi
          else
            echo "[build] failed. The app keeps running the last good build; save again to retry."
          fi
          mv -f "\$stamp.next" "\$stamp"
        }
        changed() {
          [ -n "$(find {$paths} {$prune}-type f \( {$names} \) -newer "\$stamp" -print 2>/dev/null | head -n 1)" ]
        }
        build
        while sleep 1; do
          if changed; then
            sleep 0.3
            build
          fi
        done
        SH;
    }

    /**
     * Runs the published program with these arguments and starts it again when a new build is
     * published or .env changes. A program that stops on its own waits for the next change
     * instead of starting over and over.
     *
     * @param  string|null  $before  arguments for a run that must finish first, such as the migrations
     */
    public function runner(string $arguments = '', ?string $before = null): string
    {
        $program = self::PROGRAM;
        $run = trim("{$program} {$arguments}");
        $prepare = $before === null ? ':' : "{$program} {$before} || echo \"[run] '{$before}' failed\"";

        // The step before a start (migrations) runs while the old program still serves, so the only
        // moment nothing answers is the new program's own start.
        return <<<SH
        until [ -x {$program} ]; do echo "[run] waiting for the first build..."; sleep 3; done
        seen() { stat -c '%y' {$program} .env 2>/dev/null; }
        pid=
        trap 'kill -TERM "\$pid" 2>/dev/null; exit 0' TERM INT
        {$prepare}
        while true; do
          started="$(seen)"
          {$run} &
          pid=\$!
          while kill -0 "\$pid" 2>/dev/null && [ "$(seen)" = "\$started" ]; do sleep 1; done
          if kill -0 "\$pid" 2>/dev/null; then
            echo "[run] starting again: there is a new build, or .env changed"
            {$prepare}
            kill -TERM "\$pid"
            wait "\$pid" 2>/dev/null
          else
            echo "[run] the program stopped; waiting for a change"
            until [ "$(seen)" != "\$started" ]; do sleep 1; done
            {$prepare}
          fi
        done
        SH;
    }

    /** Runs one console command with the published program, for the scheduler. */
    public function once(string $arguments): string
    {
        $program = self::PROGRAM;

        return "if [ -x {$program} ]; then exec {$program} {$arguments}; else echo 'Not built yet.'; fi";
    }
}
