<?php

namespace App\Support\Console;

use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Captures a sub-command's output and streams it to a runner Job's log as it runs, masking the
 * value on any line that names a credential. An install prints the admin password it generated, and
 * LaraKube Cloud shows and keeps that log, so the value never reaches it. The capture is masked
 * too, because its last lines become the error LaraKube Cloud stores.
 */
final class MaskedLogOutput extends BufferedOutput
{
    private const CREDENTIAL = '/\bpass(word|phrase)?\b|secret|token|api[ _-]?key|private[ _-]?key|credential|\blogin\b/i';

    /** @var list<string> */
    private array $secrets = [];

    /** Set when a line introduced a credential on the next line ("use the password directly:"). */
    private bool $maskNext = false;

    public function __construct(private readonly OutputInterface $log)
    {
        parent::__construct($log->getVerbosity(), false);
    }

    /** Register a known runtime secret so every occurrence is scrubbed before reaching logs. */
    public function redact(?string $secret): void
    {
        if (! is_string($secret) || strlen($secret) < 4) {
            return;
        }

        // A sub-command's line() runs through the console formatter, which turns `\<` and `\>`
        // into `<` and `>`, so a generated password can reach the log in that form too.
        foreach (array_unique([$secret, str_replace(['\\<', '\\>'], ['<', '>'], $secret)]) as $form) {
            if (! in_array($form, $this->secrets, true)) {
                $this->secrets[] = $form;
            }
        }
    }

    public function mask(string $message): string
    {
        if ($this->secrets !== []) {
            $message = str_replace($this->secrets, '••••••', $message);
        }

        $parts = preg_split('/(\R)/u', $message, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$message];

        foreach ($parts as $i => $line) {
            if (preg_match('/^\R$/u', $line) === 1) {
                continue;
            }

            $plain = trim((string) preg_replace('/\e\[[0-9;]*m|<\/?[a-z][a-z=;,\- ]*>/i', '', $line));
            if ($plain === '') {
                continue;
            }

            if ($this->maskNext) {
                $this->maskNext = false;
                $parts[$i] = '  ••••••';

                continue;
            }

            // "admin / <password>" or "user@example.com / <password>": hide what follows the slash.
            if (preg_match('/^(.*\S\s+\/)\s+\S+$/u', $plain, $pair) === 1 && preg_match('/admin|login|@/i', $pair[1]) === 1) {
                $parts[$i] = '  '.$pair[1].' ••••••';

                continue;
            }

            $colon = self::credentialColon($plain);
            if ($colon === false) {
                continue;
            }

            if ($colon === strlen($plain) - 1) {
                $this->maskNext = true;

                continue;
            }

            $parts[$i] = '  '.substr($plain, 0, $colon + 1).' ••••••';
        }

        return implode('', $parts);
    }

    protected function doWrite(string $message, bool $newline): void
    {
        $masked = $this->mask($message);
        parent::doWrite($masked, $newline);
        $this->log->write($masked, $newline, OutputInterface::OUTPUT_RAW);
    }

    /**
     * Where the value of the first credential label on the line starts, or false when there is
     * none. The value starts at the first colon after a credential word. When the text in between
     * is a sentence or a command (prose mentioning Secrets, then `tool:resume`), or names
     * something in quotes ("The Redis login for 'shop' isn't working (owner): …"), that colon
     * isn't a label's: an error says why it failed after it, so the search goes on past it.
     */
    private static function credentialColon(string $plain): int|false
    {
        $offset = 0;

        while (preg_match(self::CREDENTIAL, $plain, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $colon = self::labelColon($plain, $match[0][1]);
            if ($colon === false) {
                // "Admin: password Pw-1": the credential follows a label instead of naming one.
                return $offset === 0 ? self::labelColon($plain, 0) : false;
            }

            $between = substr($plain, $match[0][1], $colon - $match[0][1]);
            if (! str_contains($between, '`') && ! str_contains($between, "'") && preg_match('/[.!?]\s/', $between) !== 1) {
                return $colon;
            }

            $offset = $colon + 1;
        }

        return false;
    }

    /** The first colon from $offset that ends a label: a URL's `https:` isn't one. */
    private static function labelColon(string $line, int $offset): int|false
    {
        while (($colon = strpos($line, ':', $offset)) !== false) {
            if (substr($line, $colon + 1, 2) !== '//') {
                return $colon;
            }
            $offset = $colon + 1;
        }

        return false;
    }
}
