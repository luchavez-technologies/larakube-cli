<?php

namespace App\Exceptions;

use RuntimeException;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleExceptionInterface;
use Symfony\Component\Console\Output\OutputInterface;

/* See AmbiguousEnvironmentException for why the Symfony console marker matters. */
class ReservedEnvironmentException extends RuntimeException implements ConsoleExceptionInterface
{
    public function renderForConsole(OutputInterface $output): void
    {
        $output->writeln('');
        $output->writeln("  <fg=red;options=bold>{$this->getMessage()}</>");
        $output->writeln('  Pick another environment. To change the published version, use <fg=yellow>larakube resources publish</> or <fg=yellow>larakube replicas publish</>.');
        $output->writeln('');
    }
}
