<?php

use App\Data\CloudData;
use App\Data\ConfigData;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;

/**
 * The Laravel scheduler is a CronJob, which has no replica count, so `stop`
 * used to scale every Deployment to zero and leave the scheduler creating a
 * Job every minute. Stop now suspends the namespace's CronJobs (marking the
 * ones it suspended) and Start resumes only those.
 */
function inStopSchedulerProject(callable $run): void
{
    $directory = TemporaryDirectory::make()->deleteWhenDestroyed();
    $config = new ConfigData(name: 'shop');
    $config->setEnvironments(['local', 'production']);
    $config->setCloud('production', new CloudData(ip: '203.0.113.10', user: 'deploy'));
    $config->saveToFile($directory->path());

    $original = getcwd();
    chdir($directory->path());

    try {
        $run();
    } finally {
        chdir($original);
        $directory->delete();
    }
}

/**
 * @param  list<array<string, mixed>>  $cronJobs
 * @param  list<array<string, mixed>>  $jobs
 */
function stopSchedulerFakes(int $deploymentReplicas, array $cronJobs, array $jobs = [], bool $deletesJobs = true): void
{
    Process::fake(function (PendingProcess $process) use ($deploymentReplicas, $cronJobs, $jobs, $deletesJobs) {
        $cmd = $process->command;

        if (str_contains($cmd, 'get deployments') && str_contains($cmd, '-o json')) {
            return Process::result(output: json_encode(['items' => [
                ['metadata' => ['name' => 'web'], 'spec' => ['replicas' => $deploymentReplicas]],
            ]]));
        }

        if (str_contains($cmd, 'get cronjobs') && str_contains($cmd, '-o json')) {
            return Process::result(output: json_encode(['items' => $cronJobs]));
        }

        if (str_contains($cmd, 'get jobs') && str_contains($cmd, '-o json')) {
            return Process::result(output: json_encode(['items' => $jobs]));
        }

        if (str_contains($cmd, 'delete job') && ! $deletesJobs) {
            return Process::result(errorOutput: 'TLS handshake timeout', exitCode: 1);
        }

        if (str_contains($cmd, 'annotations.larakube\.app/paused-replicas')) {
            return Process::result(output: '1');
        }

        return Process::result(output: '');
    });
}

function stopSchedulerPatched(string $cronJob, bool $suspend): Closure
{
    return fn (PendingProcess $p): bool => str_contains($p->command, "patch cronjob {$cronJob} -n")
        && str_contains($p->command, '--type=merge')
        && $p->input === json_encode(['spec' => ['suspend' => $suspend]])
        && str_contains($p->command, "--context 'larakube-203.0.113.10'");
}

test('stop suspends the scheduler CronJob, marks it, and removes its running Job', function (): void {
    stopSchedulerFakes(1, [[
        'metadata' => ['name' => 'scheduler'],
        'spec' => ['suspend' => false],
        'status' => ['active' => [['kind' => 'Job', 'name' => 'scheduler-29012345']]],
    ]]);

    inStopSchedulerProject(fn () => $this->artisan('stop production')->assertExitCode(0));

    Process::assertRan(fn (PendingProcess $p) => str_contains($p->command, 'scale deployment/web -n')
        && str_contains($p->command, '--replicas=0'));
    Process::assertRan(fn (PendingProcess $p) => str_contains($p->command, 'annotate cronjob scheduler -n')
        && str_contains($p->command, 'larakube.app/paused-cronjob=true'));
    Process::assertRan(stopSchedulerPatched('scheduler', true));
    Process::assertRan(fn (PendingProcess $p) => str_contains($p->command, 'delete job scheduler-29012345 -n')
        && str_contains($p->command, '--ignore-not-found'));
});

/** @return array<string, mixed> */
function schedulerJob(string $name, string $owner = 'scheduler', ?string $finished = null): array
{
    return [
        'metadata' => ['name' => $name, 'ownerReferences' => [['kind' => 'CronJob', 'name' => $owner]]],
        'status' => $finished === null ? ['active' => 1] : ['conditions' => [['type' => $finished, 'status' => 'True']]],
    ];
}

test('stop removes a running Job the CronJob lost track of, also when run again', function (array $cronJob): void {
    stopSchedulerFakes(0, [$cronJob], [
        schedulerJob('scheduler-1', finished: 'Complete'),
        schedulerJob('scheduler-2', finished: 'Failed'),
        schedulerJob('scheduler-3'),
        schedulerJob('report-1', owner: 'nightly-report'),
    ]);

    inStopSchedulerProject(fn () => $this->artisan('stop production')->assertExitCode(0));

    Process::assertRan(fn (PendingProcess $p) => str_contains($p->command, 'delete job scheduler-3 -n'));
    Process::assertNotRan(fn (PendingProcess $p) => str_contains($p->command, 'delete job scheduler-1')
        || str_contains($p->command, 'delete job scheduler-2')
        || str_contains($p->command, 'delete job report-1'));
})->with([
    'first stop' => [['metadata' => ['name' => 'scheduler'], 'spec' => ['suspend' => false]]],
    'stopped before' => [['metadata' => ['name' => 'scheduler', 'annotations' => ['larakube.app/paused-cronjob' => 'true']], 'spec' => ['suspend' => true]]],
]);

test('stop says so when a running Job could not be removed', function (): void {
    stopSchedulerFakes(0, [['metadata' => ['name' => 'scheduler'], 'spec' => ['suspend' => false]]], [schedulerJob('scheduler-3')], deletesJobs: false);

    inStopSchedulerProject(fn () => $this->artisan('stop production')
        ->expectsOutputToContain('Could not fully stop these scheduled jobs: scheduler')
        ->assertExitCode(1));
});

test('stop leaves a CronJob that is already suspended alone', function (): void {
    stopSchedulerFakes(1, [[
        'metadata' => ['name' => 'nightly-report'],
        'spec' => ['suspend' => true],
    ]]);

    inStopSchedulerProject(fn () => $this->artisan('stop production')->assertExitCode(0));

    Process::assertNotRan(fn (PendingProcess $p) => str_contains($p->command, 'patch cronjob'));
    Process::assertNotRan(fn (PendingProcess $p) => str_contains($p->command, 'annotate cronjob'));
});

test('start resumes only the CronJobs stop suspended and clears the marker', function (): void {
    stopSchedulerFakes(0, [
        [
            'metadata' => ['name' => 'scheduler', 'annotations' => ['larakube.app/paused-cronjob' => 'true']],
            'spec' => ['suspend' => true],
        ],
        [
            'metadata' => ['name' => 'nightly-report'],
            'spec' => ['suspend' => true],
        ],
    ]);

    inStopSchedulerProject(fn () => $this->artisan('start production')->assertExitCode(0));

    Process::assertRan(stopSchedulerPatched('scheduler', false));
    Process::assertRan(fn (PendingProcess $p) => str_contains($p->command, 'annotate cronjob scheduler -n')
        && str_contains($p->command, 'larakube.app/paused-cronjob-'));
    Process::assertNotRan(fn (PendingProcess $p) => str_contains($p->command, 'nightly-report'));
});

test('start only clears the marker when a deploy already resumed the scheduler', function (): void {
    stopSchedulerFakes(0, [[
        'metadata' => ['name' => 'scheduler', 'annotations' => ['larakube.app/paused-cronjob' => 'true']],
        'spec' => ['suspend' => false],
    ]]);

    inStopSchedulerProject(fn () => $this->artisan('start production')->assertExitCode(0));

    Process::assertNotRan(fn (PendingProcess $p) => str_contains($p->command, 'patch cronjob'));
    Process::assertRan(fn (PendingProcess $p) => str_contains($p->command, 'annotate cronjob scheduler -n')
        && str_contains($p->command, 'larakube.app/paused-cronjob-'));
});
