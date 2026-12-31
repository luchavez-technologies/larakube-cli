<?php

use App\Support\Os;
use App\Traits\PortForwardsToCluster;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;

function tunnelOpener(): object
{
    return new class
    {
        use PortForwardsToCluster;

        public function open(string $kubectl): InvokedProcess
        {
            return $this->openPortForward($kubectl, 'larakube-shared', 'stalwart', 30123, 8080);
        }

        public function close(InvokedProcess $tunnel): void
        {
            $this->closePortForward($tunnel);
        }
    };
}

afterEach(fn () => Os::setForcedFamily(null));

it('leaves nothing running once a tunnel is closed', function (): void {
    $folder = sys_get_temp_dir().'/larakube-tunnel-'.bin2hex(random_bytes(6));
    mkdir($folder);
    // Stands in for kubectl: says which process it is, then stays open.
    file_put_contents("{$folder}/kubectl", "#!/bin/sh\necho \"\$\$ \$KUBECONFIG \$*\" > {$folder}/seen.tmp && mv {$folder}/seen.tmp {$folder}/seen\nexec sleep 60\n");
    chmod("{$folder}/kubectl", 0755);

    $opener = tunnelOpener();
    $tunnel = $opener->open("KUBECONFIG=/some/config {$folder}/kubectl --context example");
    for ($i = 0; $i < 100 && ! file_exists("{$folder}/seen"); $i++) {
        usleep(50_000);
    }
    [$pid, $seen] = explode(' ', trim((string) file_get_contents("{$folder}/seen")), 2);
    $opener->close($tunnel);

    expect($seen)->toBe('/some/config --context example port-forward -n larakube-shared svc/stalwart 30123:8080')
        ->and((int) $pid)->toBe($tunnel->id() ?? (int) $pid)
        ->and(posix_kill((int) $pid, 0))->toBeFalse();
});

it('lets kubectl take the place of the shell, except on Windows', function (): void {
    Process::fake();
    tunnelOpener()->open('kubectl --context example');
    Process::assertRan(fn ($process): bool => $process->command === 'exec env kubectl --context example port-forward -n larakube-shared svc/stalwart 30123:8080');

    Os::setForcedFamily('Windows');
    tunnelOpener()->open('kubectl --context example');
    Process::assertRan(fn ($process): bool => $process->command === 'kubectl --context example port-forward -n larakube-shared svc/stalwart 30123:8080');
});
