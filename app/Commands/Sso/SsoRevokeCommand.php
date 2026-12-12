<?php

namespace App\Commands\Sso;

use App\Apps\InstalledApp;
use App\Data\ToolInstance;
use App\Enums\ClusterTool;
use App\Traits\InteractsWithSsoGrants;
use App\Traits\LaraKubeOutput;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\text;

use LaravelZero\Framework\Commands\Command;

class SsoRevokeCommand extends Command
{
    use InteractsWithSsoGrants, LaraKubeOutput;

    protected $signature = 'sso:revoke
        {environment=local : Environment whose Zitadel to target}
        {--email= : Email of the Zitadel user to revoke access from}
        {--role= : Revoke exactly this role key (skips the discovery picker) — its owning tool is derived from the key itself}
        {--domain= : The instance to target for a multi-instance tool, used with --role (e.g. --domain=blog.example.com) — required whenever that tool has no single unnamed instance, e.g. notes}
        {--context= : Target a specific kube-context}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Revoke a user\'s role-gated access — email-first: shows everything they currently hold so you can pick what to pull, all in one pass (built for the "this account is compromised" case)';

    public function handle(): int
    {
        $this->renderHeader();

        $connection = $this->resolveSsoGrantConnection((string) $this->argument('environment'), $this->option('context'));
        if ($connection === null) {
            return 1;
        }
        [$ssoHost, $pat, $kubectl] = $connection;

        $email = trim((string) ($this->option('email') ?: text('Email of the Zitadel user')));
        if ($email === '') {
            $this->laraKubeError('An email is required.');

            return 1;
        }

        $userId = $this->zitadelFindUserByEmail($ssoHost, $pat, $email);
        if ($userId === null) {
            $this->laraKubeError("No Zitadel user found for '{$email}'.");

            return 1;
        }

        // The fast/scripted path: --role names the exact role key, and the
        // owning tool resolves from the key itself — no --tool needed,
        // grantableRoles() keys are globally unique TODAY (no tool has 2+
        // live instances yet — see ClusterTool::forGrantableRoleKey()'s
        // docblock for the deliberate limitation this carries once one
        // does). The PROJECT that role lives under is no longer derivable
        // from the tool alone, though — rbacProjectName() is per (tool,
        // instance) now, so --domain= disambiguates which instance's
        // project to look on, same as sso:grant.
        $explicitRole = (string) ($this->option('role') ?: '');
        $toRevoke = null;

        $dataAppRole = $explicitRole !== '' && ClusterTool::forGrantableRoleKey($explicitRole) === null
            ? $this->dataAppHoldingRole($kubectl, $explicitRole)
            : null;

        if ($dataAppRole === false) {
            return 1;
        }

        if ($dataAppRole !== null) {
            $projectId = $this->dataAppProject($dataAppRole, $ssoHost, $pat);
            if ($projectId === null) {
                return 1;
            }
            $toRevoke = [['role' => $explicitRole, 'projectId' => $projectId, 'projectName' => (string) $dataAppRole->appSpec()?->rbacProjectName($dataAppRole->instance())]];
        } elseif ($explicitRole !== '') {
            $tool = ClusterTool::forGrantableRoleKey($explicitRole);
            if ($tool === null) {
                $this->laraKubeError("'{$explicitRole}' isn't a role any wired tool defines.");

                return 1;
            }

            $instance = $this->resolveInstanceForTool($tool, $kubectl, (string) ($this->option('domain') ?: ''));
            if ($instance === false) {
                return 1;
            }

            $projectId = $this->resolveSsoProject($tool, $ssoHost, $pat, $kubectl, $instance);
            if ($projectId === null) {
                return 1;
            }
            $projectName = $tool->requiresRbacGating() ? $tool->rbacProjectName($instance) : ClusterTool::ssoAdminProjectName();
            $toRevoke = [['role' => $explicitRole, 'projectId' => $projectId, 'projectName' => $projectName]];
        } else {
            $toRevoke = $this->resolveRolesFromCurrentAccess($ssoHost, $pat, $kubectl, $userId, $email);
            if ($toRevoke === null) {
                return 1;
            }
            if ($toRevoke === []) {
                return 0;
            }
        }

        $list = implode(', ', array_column($toRevoke, 'role'));
        if (! $this->option('force') && ! confirm("Revoke [{$list}] from {$email}?", false)) {
            $this->laraKubeInfo('Cancelled.');

            return 0;
        }

        $involvedProjects = [];
        foreach ($toRevoke as $item) {
            if (! $this->zitadelRevokeRole($ssoHost, $pat, $userId, $item['projectId'], $item['role'])) {
                $this->laraKubeError("Failed to revoke '{$item['role']}' from {$email}.");

                return 1;
            }
            $involvedProjects[$item['projectName']] = $item['projectId'];
        }

        $this->laraKubeInfo("✅ Revoked [{$list}] from {$email}.");
        $this->newLine();
        foreach ($involvedProjects as $name => $id) {
            $grant = $this->zitadelFindUserGrant($ssoHost, $pat, $userId, $id);
            $current = $grant['roleKeys'] ?? [];
            $this->line($current === []
                ? "  <fg=gray>{$email} now holds no roles on {$name}.</>"
                : "  <fg=gray>{$email}'s remaining roles on {$name}:</> <fg=blue>".implode(', ', $current).'</>');
        }
        $this->newLine();

        return 0;
    }

    /**
     * The discovery path: show every role-gated access this user currently
     * holds and let them multiselect which to pull. This is the point of the
     * command: for a compromised account, "type the email, see everything,
     * strip what you want" beats having to already know which tool+role to
     * name and running this once per role. default: [] under non-interactive/
     * test mode means nothing gets revoked without an explicit selection — no
     * accidental full wipe from an unattended run.
     *
     * Roles used to live on exactly TWO fixed projects, both hardcoded here.
     * Since rbacProjectName() went per (tool, instance) — see its docblock —
     * that's no longer true: every RBAC-gated tool has its OWN project, and a
     * multi-instance tool has one PER INSTANCE. Missing one here would mean
     * a compromised account's real access is silently under-reported, which
     * defeats the entire purpose of this command — so this walks every
     * RBAC-gated ClusterTool case, its null (unnamed) instance, AND every
     * instance the tool registry knows about for it, plus the one shared
     * open-to-org project. Checking a project that turns out to hold no
     * grant for this user is harmless (an empty result); skipping a real one
     * is not.
     *
     * @return list<array{role: string, projectId: string, projectName: string}>|null
     *                                                                                null only when NO project could be reached at all —
     *                                                                                a connectivity failure, not "nothing to revoke".
     */
    protected function resolveRolesFromCurrentAccess(string $ssoHost, string $pat, string $kubectl, string $userId, string $email): ?array
    {
        $projects = [];
        foreach (ClusterTool::cases() as $tool) {
            if (! $tool->requiresRbacGating()) {
                continue;
            }

            $instances = [null];
            if ($tool->supportsMultipleInstances()) {
                foreach ($this->getToolInstances($kubectl, $tool) as $i) {
                    if ($i !== null && $i !== '') {
                        $instances[] = $i;
                    }
                }
            }

            foreach (array_unique($instances, SORT_REGULAR) as $instance) {
                $projectName = $tool->rbacProjectName($instance);
                if (array_key_exists($projectName, $projects)) {
                    continue;
                }
                $id = $this->zitadelEnsureProject($ssoHost, $pat, $projectName);
                if ($id !== null) {
                    $projects[$projectName] = $id;
                }
            }
        }

        $dataAppRoles = []; // project name => role key => "App — role" label
        foreach ($this->gatedDataApps($kubectl) as $app) {
            $spec = $app->appSpec();
            if ($spec === null) {
                continue;
            }
            $projectName = $spec->rbacProjectName($app->instance());
            foreach ($spec->oidcRbacRoles() as $roleKey => $roleLabel) {
                $dataAppRoles[$projectName][$roleKey] = "{$app->label()} ({$app->host()}) — {$roleLabel}";
            }
            if (! array_key_exists($projectName, $projects)) {
                $id = $this->zitadelEnsureProject($ssoHost, $pat, $projectName);
                if ($id !== null) {
                    $projects[$projectName] = $id;
                }
            }
        }

        $sharedId = $this->zitadelEnsureProject($ssoHost, $pat, ClusterTool::ssoAdminProjectName());
        if ($sharedId !== null) {
            $projects[ClusterTool::ssoAdminProjectName()] = $sharedId;
        }

        if ($projects === []) {
            $this->laraKubeError('Could not reach any Zitadel project holding role-gated access.');

            return null;
        }

        // Keyed by role; a data app's role is keyed by project too once it repeats (two instances).
        $options = [];
        $found = []; // option key => ['role', 'projectName', 'projectId']
        foreach ($projects as $projectName => $projectId) {
            $grant = $this->zitadelFindUserGrant($ssoHost, $pat, $userId, $projectId);
            foreach ($grant['roleKeys'] ?? [] as $roleKey) {
                $key = isset($dataAppRoles[$projectName][$roleKey]) && array_key_exists($roleKey, $found) ? "{$projectName}:{$roleKey}" : $roleKey;
                $found[$key] = ['role' => $roleKey, 'projectName' => $projectName, 'projectId' => $projectId];
                if (isset($dataAppRoles[$projectName][$roleKey])) {
                    $options[$key] = $dataAppRoles[$projectName][$roleKey];

                    continue;
                }
                $tool = ClusterTool::forGrantableRoleKey($roleKey);
                $toolLabel = $tool?->getLabel() ?? 'Unknown tool';
                $roleLabel = $tool?->grantableRoles()[$roleKey] ?? $roleKey;
                $options[$key] = "{$toolLabel} — {$roleLabel}";
            }
        }

        if ($options === []) {
            $this->laraKubeInfo("{$email} holds no role-gated access — nothing to revoke.");

            return [];
        }

        $selected = multiselect(
            label: "{$email}'s current access — select what to revoke",
            options: $options,
            default: [],
        );

        return array_values(array_map(fn (string $key): array => $found[$key], $selected));
    }

    /**
     * The installed data app whose package defines $roleKey, narrowed by --domain when several
     * instances do. False (error printed) when it's ambiguous, null when no data app defines it.
     */
    private function dataAppHoldingRole(string $kubectl, string $roleKey): InstalledApp|false|null
    {
        $domain = ToolInstance::normalizeHost((string) ($this->option('domain') ?: ''));
        $matches = array_values(array_filter(
            $this->gatedDataApps($kubectl),
            static fn (InstalledApp $app): bool => array_key_exists($roleKey, $app->appSpec()?->oidcRbacRoles() ?? [])
                && ($domain === '' || $app->host() === $domain || $app->instance() === $domain),
        ));
        if (count($matches) > 1) {
            $this->laraKubeError("Several installed apps define '{$roleKey}'; pass --domain=<host> to pick one.");

            return false;
        }

        return $matches[0] ?? null;
    }
}
