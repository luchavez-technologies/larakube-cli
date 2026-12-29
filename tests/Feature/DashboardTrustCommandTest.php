<?php

use App\Commands\Dashboard\DashboardTrustCommand;
use App\Data\CloudData;
use App\Data\ConfigData;
use Illuminate\Console\OutputStyle;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

// Zitadel is an installed sign-on app: its spec ConfigMap answers before any other fake.
beforeEach(function (): void {
    fakeSsoSpec();
});

function dashboardTrustProjectDir(array $cloud, string $env = 'production'): TemporaryDirectory
{
    $temporaryDirectory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $dir = $temporaryDirectory->path();

    // file_exists($keyPath) is a real check in the command — give SSH-path
    // tests a real (if fake-content) key file to point at instead of a
    // string that would fail before SSH is ever attempted.
    if (isset($cloud['ip']) && ! isset($cloud['key'])) {
        $cloud['key'] = $dir.'/dummy_key';
    }
    if (isset($cloud['key'])) {
        file_put_contents($cloud['key'], "dummy\n");
    }

    $config = ConfigData::from([
        'name' => 'dashtrust-test',
        'database' => 'sqlite',
        'environments' => [
            'local' => [],
            $env => ['hosts' => ['sso' => 'sso.luchtech.dev']],
        ],
    ]);
    if ($cloud !== []) {
        $config->setCloud($env, new CloudData(...$cloud));
    }
    $config->saveToFile($dir);

    return $temporaryDirectory;
}

function withDashboardTrustProject(array $cloud, callable $fn, string $env = 'production'): void
{
    $temporaryDirectory = dashboardTrustProjectDir($cloud, $env);
    $original = getcwd();
    chdir($temporaryDirectory->path());

    try {
        $fn();
    } finally {
        chdir($original);
        $temporaryDirectory->delete();
    }
}

/** dashboard:trust finds the installed app that provides kubernetes_login, then its SSO Secret. */
function dashboardTrustRegistryJson(): string
{
    return (string) json_encode([
        [...ssoRegistryRow(), 'host' => 'sso.luchtech.dev'],
        ['tool' => 'dash', 'instance' => 'dashboard-luchtech-dev', 'host' => 'dashboard.luchtech.dev', 'namespace' => 'larakube-shared', 'spec_configmap' => 'dash-app-spec-dashboard-luchtech-dev'],
    ]);
}

/** The stand-in dashboard app's stored spec: it signs people in to Kubernetes. */
function dashboardTrustSpecConfigMap(): string
{
    $spec = str_replace(['Forge', 'forge'], ['Dash', 'dash'], providesSpecYaml("provides:\n  kubernetes_login: {}"));

    return (string) json_encode(['data' => ['spec.yaml' => $spec]]);
}

test('dashboard:trust rejects local', function (): void {
    $this->artisan('dashboard:trust', ['environment' => 'local'])
        ->assertExitCode(1)
        ->expectsOutputToContain('OrbStack, not k3s');
});

test('dashboard:trust errors when no server is recorded for the environment', function (): void {
    withDashboardTrustProject([], function (): void {
        $this->artisan('dashboard:trust', ['environment' => 'production'])
            ->assertExitCode(1)
            ->expectsOutputToContain('No server is recorded');
    });
});

test('dashboard:trust refuses a managed cluster — there is no node to SSH into', function (): void {
    withDashboardTrustProject(['context' => 'do-nyc1-app', 'provider' => 'doks'], function (): void {
        $this->artisan('dashboard:trust', ['environment' => 'production'])
            ->assertExitCode(1)
            ->expectsOutputToContain('managed Kubernetes cluster');
    });
});

test('dashboard:trust errors when Zitadel is not installed', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: ''),
    ]);

    withDashboardTrustProject(['ip' => '1.2.3.4', 'user' => 'larakube', 'port' => 22], function (): void {
        $this->artisan('dashboard:trust', ['environment' => 'production'])
            ->assertExitCode(1)
            ->expectsOutputToContain('Zitadel is not installed');
    });
});

test('dashboard:trust errors when the dashboard has not been wired to Zitadel yet', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(dashboardTrustRegistryJson())),
        '*get configmap/dash-app-spec-dashboard-luchtech-dev*' => Process::result(output: dashboardTrustSpecConfigMap()),
        '*get secret dash-sso-dashboard-luchtech-dev*' => Process::result(output: '', exitCode: 1),
    ]);

    withDashboardTrustProject(['ip' => '1.2.3.4', 'user' => 'larakube', 'port' => 22], function (): void {
        $this->artisan('dashboard:trust', ['environment' => 'production'])
            ->assertExitCode(1)
            ->expectsOutputToContain('sso:wire production --tool=dash');
    });
});

test('dashboard:trust is a no-op when the API server already trusts Zitadel', function (): void {
    $desired = <<<'YAML'
    kube-apiserver-arg:
      - "oidc-issuer-url=https://sso.luchtech.dev"
      - "oidc-client-id=cid-1"
      - "oidc-username-claim=email"
      - "oidc-groups-claim=groups"
      - "oidc-username-prefix=-"
      - "oidc-groups-prefix=-"
    YAML;

    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(dashboardTrustRegistryJson())),
        '*get configmap/dash-app-spec-dashboard-luchtech-dev*' => Process::result(output: dashboardTrustSpecConfigMap()),
        '*get secret dash-sso-dashboard-luchtech-dev*' => Process::result(output: base64_encode('cid-1')),
        "*'echo success'" => Process::result(output: "success\n"),
        '*larakube@1.2.3.4*cat /etc/rancher/k3s/config.yaml*' => Process::result(output: $desired),
    ]);

    withDashboardTrustProject(['ip' => '1.2.3.4', 'user' => 'larakube', 'port' => 22], function (): void {
        $this->artisan('dashboard:trust', ['environment' => 'production'])
            ->assertExitCode(0)
            ->expectsOutputToContain('already trusts Zitadel');
    });

    Process::assertNotRan(fn ($process) => str_contains($process->command, 'systemctl restart k3s'));
});

test('dashboard:trust writes the config and restarts k3s when the OIDC trust is missing', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(dashboardTrustRegistryJson())),
        '*get configmap/dash-app-spec-dashboard-luchtech-dev*' => Process::result(output: dashboardTrustSpecConfigMap()),
        '*get secret dash-sso-dashboard-luchtech-dev*' => Process::result(output: base64_encode('cid-1')),
        '*get ingress -n*' => Process::result(output: ''),
        "*'echo success'" => Process::result(output: "success\n"),
        '*cat /etc/rancher/k3s/config.yaml*' => Process::result(output: ''),
        '*get --raw=/livez*' => Process::result(output: 'ok', exitCode: 0),
        fn (PendingProcess $process) => str_contains($process->command, 'systemctl restart k3s')
            ? Process::result(output: "ok\n", exitCode: 0)
            : null,
    ]);

    withDashboardTrustProject(['ip' => '1.2.3.4', 'user' => 'larakube', 'port' => 22], function (): void {
        $this->artisan('dashboard:trust', ['environment' => 'production'])
            ->expectsConfirmation('Proceed?', 'yes')
            ->assertExitCode(0)
            ->expectsOutputToContain('now trusts Zitadel');
    });

    // The desired config is base64-encoded before it's embedded in the
    // remote script (safe transport over SSH), so the literal "oidc-*" text
    // never appears in the outer command — assert against the encoded form.
    $expectedConfig = <<<'YAML'
    kube-apiserver-arg:
      - "oidc-issuer-url=https://sso.luchtech.dev"
      - "oidc-client-id=cid-1"
      - "oidc-username-claim=email"
      - "oidc-groups-claim=groups"
      - "oidc-username-prefix=-"
      - "oidc-groups-prefix=-"
    YAML;

    Process::assertRan(fn ($process) => str_contains($process->command, 'larakube@1.2.3.4')
        && str_contains($process->command, 'systemctl restart k3s')
        && str_contains($process->command, base64_encode($expectedConfig)));
});

test('dashboard:trust cancels cleanly when the operator declines the restart', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode(dashboardTrustRegistryJson())),
        '*get configmap/dash-app-spec-dashboard-luchtech-dev*' => Process::result(output: dashboardTrustSpecConfigMap()),
        '*get secret dash-sso-dashboard-luchtech-dev*' => Process::result(output: base64_encode('cid-1')),
        "*'echo success'" => Process::result(output: "success\n"),
        '*cat /etc/rancher/k3s/config.yaml*' => Process::result(output: ''),
    ]);

    $temporaryDirectory = dashboardTrustProjectDir(['ip' => '1.2.3.4', 'user' => 'larakube', 'port' => 22]);
    $original = getcwd();
    chdir($temporaryDirectory->path());

    try {
        // confirm()'s non-interactive default is true — actually exercising
        // "declined" needs a real scripted 'n' keypress, which (per
        // SsoRevokeCommandTest) only works running the command directly,
        // not through artisan()'s Kernel::configurePrompts() fallbacks.
        Prompt::fake(['n', Key::ENTER]);

        $command = app(DashboardTrustCommand::class);
        $input = new ArrayInput(['environment' => 'production']);
        $input->bind($command->getDefinition());
        $input->setInteractive(true);
        $output = new BufferedOutput;
        $command->setInput($input);
        $command->setOutput(new OutputStyle($input, $output));
        \Termwind\renderUsing($output);

        $exitCode = $command->handle();

        expect($exitCode)->toBe(0)
            ->and($output->fetch())->toContain('Cancelled');
    } finally {
        chdir($original);
        $temporaryDirectory->delete();
    }

    Process::assertNotRan(fn ($process) => str_contains($process->command, 'systemctl restart k3s'));
});

test('dashboard:trust says to install a dashboard when no installed app signs people in to Kubernetes', function (): void {
    Process::fake([
        '*get deployment zitadel-sso-example-com*' => Process::result(output: 'zitadel-sso-example-com   1/1   1   1   10d'),
        '*get secret larakube-tools-registry*' => Process::result(output: base64_encode((string) json_encode([[...ssoRegistryRow(), 'host' => 'sso.luchtech.dev']]))),
    ]);

    withDashboardTrustProject(['ip' => '1.2.3.4', 'user' => 'larakube'], function (): void {
        $this->artisan('dashboard:trust', ['environment' => 'production'])
            ->assertExitCode(1)
            ->expectsOutputToContain('No cluster dashboard is installed');
    });
});
