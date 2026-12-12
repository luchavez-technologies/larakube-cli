<?php

use App\Traits\InteractsWithStalwartApi;

/**
 * Browser mail apps call Stalwart's JMAP API from another host, so
 * stalwart:init turns on permissive CORS. Stalwart reads it only at boot,
 * so init restarts mail when the setting changes: it must report a change
 * only when it really wrote one, or every re-run would restart mail.
 */
function stalwartCorsProbe(?array $current, bool $writeSucceeds = true): object
{
    return new class($current, $writeSucceeds)
    {
        use InteractsWithStalwartApi;

        /** @var list<string> */
        public array $calls = [];

        public function __construct(private ?array $current, private bool $writeSucceeds) {}

        public function ensure(): ?bool
        {
            return $this->stalwartEnsurePermissiveCors('kubectl', 'larakube-shared');
        }

        protected function stalwartJmap(string $kubectl, string $ns, array $methodCalls, array $using = []): ?array
        {
            $method = $methodCalls[0][0];
            $this->calls[] = $method;

            if ($method === 'x:Http/get') {
                return $this->current === null ? null : [['x:Http/get', ['list' => [$this->current]], 'c1']];
            }

            return [['x:Http/set', ['updated' => $this->writeSucceeds ? ['singleton' => null] : []], 'c1']];
        }
    };
}

test('CORS already on is left alone, so re-running init never restarts mail for it', function (): void {
    $probe = stalwartCorsProbe(['usePermissiveCors' => true]);

    expect($probe->ensure())->toBeFalse()
        ->and($probe->calls)->toBe(['x:Http/get']);
});

test('CORS that is off is turned on and reported as a change', function (): void {
    $probe = stalwartCorsProbe(['usePermissiveCors' => false]);

    expect($probe->ensure())->toBeTrue()
        ->and($probe->calls)->toBe(['x:Http/get', 'x:Http/set']);
});

test('an unreachable Stalwart or a refused write is reported as unknown, never as a change', function (): void {
    expect(stalwartCorsProbe(null)->ensure())->toBeNull()
        ->and(stalwartCorsProbe(['usePermissiveCors' => false], writeSucceeds: false)->ensure())->toBeNull();
});
