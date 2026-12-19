<?php

namespace App\Commands\Templates;

use App\Facades\State;
use App\Support\Templates\TrustedKeys;
use App\Traits\EmitsJsonOutput;
use App\Traits\LaraKubeOutput;
use App\Traits\ReadsCommandOptions;
use LaravelZero\Framework\Commands\Command;

/**
 * Lists the signing key ids this build trusts. The runner image stamps them on itself as a label, so
 * LaraKube Cloud only sends an install down the signed-release path when the runner can verify it.
 */
class TemplatesKeysCommand extends Command
{
    use EmitsJsonOutput, LaraKubeOutput, ReadsCommandOptions;

    protected $signature = 'templates:keys
        {--json : Emit one machine-readable JSON result on stdout}';

    protected $description = 'List the signing keys this LaraKube CLI build trusts for app releases';

    public function handle(): int
    {
        // Team-release keys too: Cloud sends a team release to a runner only when its label lists the key.
        $keys = [...array_keys(TrustedKeys::all()), ...array_keys(TrustedKeys::teamKeys())];

        if ($this->flag('json')) {
            $this->enableJsonMode();
            $this->jsonOutput(['success' => true, 'keys' => $keys]);

            return self::SUCCESS;
        }

        State::setJsonMode(false);
        State::setStdout(null);

        foreach ($keys as $key) {
            $this->line($key);
        }

        return self::SUCCESS;
    }
}
