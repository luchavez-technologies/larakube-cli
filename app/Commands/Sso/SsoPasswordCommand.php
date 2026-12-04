<?php

namespace App\Commands\Sso;

use App\Traits\InteractsWithSsoGrants;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Str;

use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

class SsoPasswordCommand extends Command
{
    use InteractsWithSsoGrants, LaraKubeOutput;

    protected $signature = 'sso:password
        {environment=local : Environment whose Zitadel to target}
        {--email=    : Email address of the existing Zitadel user}
        {--password= : The new password (generated if omitted)}
        {--context=  : Target a specific kube-context}';

    protected $description = 'Set a new password for an existing Zitadel SSO user';

    public function handle(): int
    {
        $this->renderHeader();

        $connection = $this->resolveSsoGrantConnection((string) $this->argument('environment'), $this->option('context'));
        if ($connection === null) {
            return 1;
        }
        [$ssoHost, $pat] = $connection;

        $email = trim((string) ($this->option('email') ?: text(
            label: 'Email address of the user',
            placeholder: 'user@example.com',
            required: true,
        )));

        $userId = $email === '' ? null : $this->zitadelFindUserByEmail($ssoHost, $pat, $email);
        if ($userId === null) {
            $this->laraKubeError("No Zitadel SSO user has the email '{$email}'.");

            return 1;
        }

        $password = (string) ($this->option('password') ?: Str::password(24));

        if (! $this->zitadelSetPassword($ssoHost, $pat, $userId, $password)) {
            $this->laraKubeError("Zitadel did not accept the new password for '{$email}'. It may not meet the password rules.");

            return 1;
        }

        $this->laraKubeNewLine();
        $this->laraKubeInfo('✅ SSO password changed.');
        $this->newLine();
        $this->line("  <fg=gray>Email:</>       <fg=blue>{$email}</>");
        $this->line("  <fg=gray>Password:</>    <fg=yellow>{$password}</>");
        $this->line("  <fg=gray>Zitadel URL:</> <fg=blue>https://{$ssoHost}</>");
        $this->newLine();

        return 0;
    }
}
