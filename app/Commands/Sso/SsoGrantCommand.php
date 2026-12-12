<?php

namespace App\Commands\Sso;

use App\Enums\ClusterTool;
use App\Traits\InteractsWithSsoGrants;
use App\Traits\LaraKubeOutput;

use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

class SsoGrantCommand extends Command
{
    use InteractsWithSsoGrants, LaraKubeOutput;

    protected $signature = 'sso:grant
        {environment=local : Environment whose Zitadel to target}
        {--email= : Email of the Zitadel user to grant a role to}
        {--tool= : The grantable tool or installed app (secrets, monitor, drive, outline...)}
        {--domain= : The instance to target for a multi-instance tool (e.g. --domain=blog.example.com) — required whenever that tool has no single unnamed instance, e.g. notes}
        {--role= : The role key to grant}
        {--context= : Target a specific kube-context}';

    protected $description = 'Grant a tool\'s Zitadel role to a user — role-gated tools (secrets, monitor) or open-to-org admin roles (drive\'s ocisAdmin) — see sso:revoke to take one away';

    public function handle(): int
    {
        $this->renderHeader();

        $connection = $this->resolveSsoGrantConnection((string) $this->argument('environment'), $this->option('context'));
        if ($connection === null) {
            return 1;
        }
        [$ssoHost, $pat, $kubectl] = $connection;

        $this->pickGrantToolWhenMissing($kubectl);
        $dataApp = $this->resolveGatedDataApp($kubectl);
        if ($dataApp === false) {
            return 1;
        }
        if ($dataApp !== null) {
            $projectId = $this->dataAppProject($dataApp, $ssoHost, $pat);
            $roleKey = $projectId === null ? null : $this->pickRole((array) $dataApp->appSpec()?->oidcRbacRoles(), $dataApp->label());
            if ($projectId === null || $roleKey === null) {
                return 1;
            }

            return $this->grant($ssoHost, $pat, $projectId, $roleKey, (string) $dataApp->appSpec()?->rbacProjectName($dataApp->instance()));
        }

        $tool = $this->resolveGatedTool($ssoHost, $pat, $kubectl);
        if ($tool === null) {
            return 1;
        }

        // rbacProjectName() is per (tool, instance) now — omitting --domain=
        // for a tool with no single unnamed instance (e.g. notes, whose only
        // real instance is already named) would silently target a DIFFERENT,
        // empty project instead of erroring, so auto-resolve the one
        // unambiguous case and refuse the ambiguous one rather than guess.
        $instance = $this->resolveInstanceForTool($tool, $kubectl, (string) ($this->option('domain') ?: ''));
        if ($instance === false) {
            return 1;
        }

        $projectId = $this->resolveSsoProject($tool, $ssoHost, $pat, $kubectl, $instance);
        if ($projectId === null) {
            return 1;
        }

        $roleKey = $this->resolveRole($tool);
        if ($roleKey === null) {
            return 1;
        }

        return $this->grant($ssoHost, $pat, $projectId, $roleKey, $tool->requiresRbacGating() ? $tool->rbacProjectName($instance) : ClusterTool::ssoAdminProjectName());
    }

    private function grant(string $ssoHost, string $pat, string $projectId, string $roleKey, string $projectName): int
    {
        $email = trim((string) ($this->option('email') ?: text('Email of the Zitadel user')));
        if ($email === '') {
            $this->laraKubeError('An email is required.');

            return 1;
        }

        $userId = $this->ensureZitadelUserExists($ssoHost, $pat, $email);
        if ($userId === null) {
            $this->laraKubeError("Failed to resolve or create Zitadel user for '{$email}'.");

            return 1;
        }

        if (! $this->zitadelGrantRole($ssoHost, $pat, $userId, $projectId, $roleKey)) {
            $this->laraKubeError("Failed to grant '{$roleKey}' for {$email}.");

            return 1;
        }

        $grant = $this->zitadelFindUserGrant($ssoHost, $pat, $userId, $projectId);
        $current = $grant['roleKeys'] ?? [];

        $this->laraKubeInfo("✅ Granted '{$roleKey}' to {$email}.");
        $this->newLine();
        $this->line("  <fg=gray>{$email}'s roles on {$projectName}:</> <fg=blue>".implode(', ', $current).'</>');
        $this->newLine();

        return 0;
    }
}
