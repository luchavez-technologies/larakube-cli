<?php

namespace App\Traits;

use App\Facades\State;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Machine-readable output mode for commands driven headlessly (LaraKube
 * Cloud job containers): stdout is reserved for one jsonOutput() result and
 * every human-readable channel goes to stderr. Lives apart from
 * LaraKubeOutput because it needs $this->output/$this->input — that trait is
 * also mixed into enums and data classes, which have neither.
 */
trait EmitsJsonOutput
{
    /**
     * Emit one machine-readable JSON result on the command's ORIGINAL stdout —
     * under JSON mode $this->output has been rerouted to stderr, so this is
     * the only writer that still reaches stdout. The single line a headless
     * caller parses.
     */
    protected function jsonOutput(array $data): void
    {
        // Raw: the console formatter rewrites `\<` and `\>`, which breaks the JSON when a value ends in a backslash before them.
        (State::stdout() ?? $this->output)->writeln((string) json_encode($data, JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
    }

    /**
     * Reserve stdout for one jsonOutput() result and reroute every
     * human-readable channel to stderr: Termwind's render() sink (all
     * laraKube* helpers, including ones in shared traits) and $this->output
     * ($this->line()/newLine()/task()). Raw-echo sites (laraKubeLine,
     * renderHeader, runStreaming) check State::isJsonMode() themselves. Under
     * tests the output isn't a ConsoleOutputInterface, so everything stays
     * on the capturable buffer.
     */
    protected function enableJsonMode(): void
    {
        State::setJsonMode(true);
        State::setStdout($this->output);

        $out = $this->output->getOutput();
        $stderr = $out instanceof ConsoleOutputInterface
            ? $out->getErrorOutput()
            : $out;

        \Termwind\renderUsing($stderr);
        $this->setOutput(new OutputStyle($this->input, $stderr));
    }
}
