<?php

/**
 * Unit coverage for resolveInstanceForTool()'s tri-state contract, exercised
 * indirectly via SsoGrantCommandTest/SsoRevokeCommandTest/SsoOrgGrantCommandTest
 * but worth pinning down directly once here since all three commands share it.
 */

use App\Enums\ClusterTool;
use App\Traits\InteractsWithSsoGrants;
use App\Traits\LaraKubeOutput;
use Illuminate\Support\Facades\Process;

function ssoGrantsInstanceResolver(): object
{
    return new class
    {
        use InteractsWithSsoGrants, LaraKubeOutput;

        public function resolve(ClusterTool $tool, string $kubectl, string $domainOption): string|false|null
        {
            return $this->resolveInstanceForTool($tool, $kubectl, $domainOption);
        }
    };
}

function ssoGrantsRegistryFake(array $entries): void
{
    Process::fake([
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode($entries))),
    ]);
}

test('resolveInstanceForTool returns null for a single-instance tool with no --domain=', function (): void {
    expect(ssoGrantsInstanceResolver()->resolve(ClusterTool::OPENBAO, 'kubectl', ''))->toBeNull();
});

test('resolveInstanceForTool honours --domain= outright, even for a single-instance tool', function (): void {
    ssoGrantsRegistryFake([
        ['tool' => 'openbao', 'instance' => 'main', 'installedAt' => '2026-08-01T00:00:00+00:00', 'host' => 'secrets.luchtech.dev'],
    ]);

    expect(ssoGrantsInstanceResolver()->resolve(ClusterTool::OPENBAO, 'kubectl', 'secrets.luchtech.dev'))->toBe('main');
});

test('resolveInstanceForTool returns null for a single-instance tool with no registered instances yet', function (): void {
    ssoGrantsRegistryFake([]);

    expect(ssoGrantsInstanceResolver()->resolve(ClusterTool::ZITADEL, 'kubectl', ''))->toBeNull();
});
