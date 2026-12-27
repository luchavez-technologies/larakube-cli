<?php

use App\Services\Onboarding\PhpConstraint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

/**
 * @param  array<string, mixed>  $files
 * @param  array<string, mixed>|null  $answers  runs cloud:repo:files when given, else cloud:repo:questions
 * @return array<string, mixed>
 */
function runRepoCommand(array $files, ?array $answers = null, string $framework = 'laravel', string $name = 'Acme/Guest-Book', array $paths = ['package-lock.json'], ?array $publish = null): array
{
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    $files = array_map(fn (mixed $contents): string => is_string($contents) ? $contents : json_encode($contents, JSON_THROW_ON_ERROR), $files);
    file_put_contents($folder->path('repo.json'), json_encode(['name' => $name, 'framework' => $framework, 'files' => $files, 'paths' => $paths, ...($publish === null ? [] : ['publish' => $publish])], JSON_THROW_ON_ERROR));
    $options = ['--repo-file' => $folder->path('repo.json'), '--json' => true];

    if ($answers !== null) {
        file_put_contents($folder->path('answers.json'), json_encode((object) $answers, JSON_THROW_ON_ERROR));
        $options['--answers-file'] = $folder->path('answers.json');
    }

    $exit = Artisan::call($answers === null ? 'cloud:repo:questions' : 'cloud:repo:files', $options);
    $lines = array_filter(explode("\n", trim(Artisan::output())));
    $result = json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    expect($exit)->toBe($result['success'] ? 0 : 1);

    return $result;
}

/** @return array<string, mixed> */
function laravelRepo(array $require = [], string $env = "DB_CONNECTION=sqlite\nSESSION_DRIVER=database\nQUEUE_CONNECTION=database\nCACHE_STORE=database\n", array $scripts = ['build' => 'vite build']): array
{
    return [
        'composer.json' => ['require' => ['php' => '^8.3', 'laravel/framework' => '^13.0', ...$require]],
        'package.json' => ['scripts' => $scripts, 'dependencies' => ['@inertiajs/react' => '^3.0']],
        '.env.example' => $env,
    ];
}

/** @return array<string, array<string, mixed>> */
function questionsByKey(array $result): array
{
    return array_column($result['questions'], null, 'key');
}

/** @return array<string, string> */
function generatedFiles(array $result): array
{
    expect($result['error'])->toBeNull();

    return array_column($result['files'], 'contents', 'path');
}

test('a stock Laravel app has its answers filled in from its files', function (): void {
    $result = runRepoCommand(laravelRepo());
    $questions = questionsByKey($result);

    expect($result['problems'])->toBeEmpty()
        ->and($questions['php']['value'])->toBe('8.5')
        ->and($questions['server']['value'])->toBe('fpm-nginx')
        ->and($questions['frontend']['value'])->toBe('react')
        ->and($questions['database']['value'])->toBe('sqlite')
        ->and($questions['database']['reason'])->toContain('DB_CONNECTION=sqlite')
        ->and($questions['features']['value'])->toBe(['queues'])
        ->and($questions['storage']['value'])->toBeNull();
});

test('packages in composer.json turn their features on, and a missing one says what to add', function (): void {
    $questions = questionsByKey(runRepoCommand([
        ...laravelRepo(['laravel/horizon' => '^6.0', 'laravel/octane' => '^3.0'], "DB_CONNECTION=sqlite\nQUEUE_CONNECTION=redis\n"),
        'routes/console.php' => "<?php\nSchedule::command('digest:send')->daily();\n",
    ]));
    $features = array_column($questions['features']['options'], null, 'value');

    expect($questions['features']['value'])->toEqualCanonicalizing(['scheduler', 'horizon'])
        ->and($questions['server']['value'])->toBe('frankenphp')
        // FrankenPHP rules SQLite out, so it can't be the filled-in answer.
        ->and($questions['database']['value'])->toBe('mysql')
        ->and($features['reverb']['unavailable'])->toContain('laravel/reverb')
        ->and($features)->not->toHaveKeys(['octane', 'boost', 'mcp', 'ai', 'meet']);
});

test('a commented-out schedule is not a schedule', function (): void {
    $questions = questionsByKey(runRepoCommand([
        ...laravelRepo(),
        'app/Console/Kernel.php' => "<?php\n        // \$schedule->command('inspire')->hourly();\n",
    ]));

    expect($questions['features']['value'])->toBe(['queues']);
});

test('what would break the image build is reported, and stops the files', function (): void {
    $repo = laravelRepo(scripts: []);
    $result = runRepoCommand($repo, paths: ['pnpm-lock.yaml']);

    expect($result['problems'])->toHaveCount(2)
        ->and(implode(' ', $result['problems']))->toContain('package-lock.json')->toContain('build script')
        ->and(runRepoCommand($repo, [], paths: ['pnpm-lock.yaml'])['success'])->toBeFalse();
});

test('a new Laravel app with no lock file yet is set up, and its image installs without one', function (): void {
    $result = runRepoCommand(laravelRepo(), [], paths: []);

    expect($result['success'])->toBeTrue()
        ->and(runRepoCommand(laravelRepo(), paths: [])['problems'])->toBe([])
        ->and(generatedFiles($result)['Dockerfile.php'])->toContain('if [ -f package-lock.json ]; then npm ci; else npm install; fi');
});

test('a Laravel Go app still needs its lock file', function (): void {
    $result = runRepoCommand(['go.mod' => "module app\n\nrequire github.com/laravel/go v0.1.0\n", 'package.json' => ['scripts' => ['build' => 'vite build']]], framework: 'laravel-go', paths: ['go.sum']);

    expect(implode(' ', $result['problems']))->toContain('package-lock.json');
});

test('a Laravel repo gets its blueprint, image and publish workflow', function (): void {
    $files = generatedFiles(runRepoCommand([
        ...laravelRepo(['ext-intl' => '*', 'ext-json' => '*', 'laravel/horizon' => '^6.0']),
        '.gitignore' => "/vendor\n",
        'bootstrap/app.php' => "<?php\n    ->withMiddleware(function (Middleware \$middleware): void {\n    })\n",
    ], ['database' => 'postgres', 'features' => ['horizon', 'scheduler'], 'php' => '8.4']));
    $blueprint = json_decode($files['.larakube.json'], true);
    $workflow = Yaml::parse($files['.github/workflows/larakube-publish.yml']);
    $steps = $workflow['jobs']['publish']['steps'];

    expect(array_keys($files))->toEqualCanonicalizing(['.larakube.json', 'Dockerfile.php', '.dockerignore', '.gitignore', 'bootstrap/app.php', '.github/workflows/larakube-publish.yml'])
        ->and($blueprint)->toMatchArray(['name' => 'guest-book', 'framework' => 'laravel', 'database' => 'postgres', 'phpVersion' => '8.4', 'cacheDriver' => 'redis', 'additionalExtensions' => ['intl']])
        ->and($blueprint['features'])->toEqualCanonicalizing(['horizon', 'scheduler'])
        ->and($blueprint)->not->toHaveKey('path')
        ->and($files['Dockerfile.php'])->toContain('php:8.4-fpm-nginx-alpine')
        ->and($files['bootstrap/app.php'])->toContain('trustProxies')
        ->and($workflow['on']['push']['tags'])->toBe(['v*', '[0-9]*'])
        ->and(array_column($steps, 'run')[0])->toContain('composer install --no-dev')
        ->and(array_column(array_column($steps, 'with'), 'secret-files'))->toBe(['dotenv=./.env'])
        ->and($workflow['jobs']['publish']['needs'])->toBe('version')
        ->and(array_column(array_column($steps, 'with'), 'images'))->toBe(['ghcr.io/acme/guest-book'])
        ->and($files['.github/workflows/larakube-publish.yml'])->not->toContain('KUBECONFIG')->not->toContain('workflow_dispatch');
});

test('versions can come from every push to a branch, into an image named by the publisher', function (): void {
    $files = generatedFiles(runRepoCommand(laravelRepo(), [], publish: ['image' => 'acme/guest-book-app', 'branch' => 'release']));
    $workflow = Yaml::parse($files['.github/workflows/larakube-publish.yml']);
    $with = array_column($workflow['jobs']['publish']['steps'], 'with');

    expect(json_decode($files['.larakube.json'], true)['environments']['publish'])
        ->toMatchArray(['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book-app', 'host' => null], 'release' => ['branch' => 'release']])
        ->and($workflow['on']['push'])->toBe(['branches' => ['release']])
        ->and($workflow['on'])->toHaveKeys(['workflow_dispatch', 'repository_dispatch'])
        ->and($workflow['env'])->toBe(['BRANCH' => 'release'])
        ->and($workflow['concurrency']['group'])->toBe('publish-image')
        ->and($workflow['jobs']['version']['steps'][0]['run'])->toContain('https://ghcr.io/v2/acme/guest-book-app/tags/list')
        ->and($with[0]['ref'])->toContain('env.BRANCH')
        ->and(array_column($with, 'images'))->toBe(['ghcr.io/acme/guest-book-app'])
        ->and(array_column($with, 'subject-name'))->toBe(['ghcr.io/acme/guest-book-app'])
        ->and(collect(runRepoCommand(laravelRepo(), [], publish: ['image' => 'acme/guest-book-app', 'branch' => 'release'])['files'])->firstWhere('path', '.github/workflows/larakube-publish.yml')['about'])->toContain('every push to release');
});

test('picked settings change a repo that is set up already', function (): void {
    $first = generatedFiles(runRepoCommand(laravelRepo(), []));
    $repo = [...laravelRepo(), ...$first];
    $changed = generatedFiles(runRepoCommand($repo, [], publish: ['image' => 'acme/guest-book-app', 'branch' => 'main']));
    $back = generatedFiles(runRepoCommand([...$repo, ...$changed], [], publish: ['image' => 'acme/guest-book', 'branch' => null]));

    expect(array_keys($changed))->toEqualCanonicalizing(['.larakube.json', '.github/workflows/larakube-publish.yml'])
        ->and(json_decode($changed['.larakube.json'], true)['environments']['publish']['release'])->toBe(['branch' => 'main'])
        ->and(json_decode($back['.larakube.json'], true)['environments']['publish'])->not->toHaveKey('release')
        ->and(Yaml::parse($back['.github/workflows/larakube-publish.yml'])['on']['push'])->toBe(['tags' => ['v*', '[0-9]*']])
        ->and(generatedFiles(runRepoCommand([...$repo, ...$changed, ...$back], [], publish: ['image' => 'acme/guest-book', 'branch' => null])))->toBeEmpty();
});

test('a private repo builds without the provenance record GitHub refuses it', function (): void {
    $workflow = Yaml::parse(generatedFiles(runRepoCommand(laravelRepo(), []))['.github/workflows/larakube-publish.yml']);
    $attest = collect($workflow['jobs']['publish']['steps'])->first(fn (array $step): bool => str_starts_with((string) ($step['uses'] ?? ''), 'actions/attest-build-provenance@'));

    expect($attest['if'])->toBe('${{ !github.event.repository.private }}');
});

/** @return array{slug: string, host: string, secret: string, cliVersion: string, cliSha256: string} */
function repoDeploy(array $overrides = []): array
{
    return ['slug' => 'acme-guest-book', 'host' => 'guests.example.com', 'secret' => 'PRODUCTION_KUBECONFIG', 'cliVersion' => 'v0.55.0', 'cliSha256' => str_repeat('ab', 32), ...$overrides];
}

test('a repo that deploys itself gets a deploy workflow of its own, and its publish workflow is left as it is', function (): void {
    $plain = generatedFiles(runRepoCommand(laravelRepo(), [], publish: ['image' => 'acme/guest-book', 'branch' => 'main']));
    $files = generatedFiles(runRepoCommand(laravelRepo(), [], publish: ['image' => 'acme/guest-book', 'branch' => 'main', 'deploy' => repoDeploy()]));
    $workflow = Yaml::parse($files['.github/workflows/larakube-deploy.yml']);
    $deploy = $workflow['jobs']['deploy'];
    $steps = implode("\n", array_map(fn (array $step): string => (string) ($step['run'] ?? ''), $deploy['steps']));

    expect(json_decode($files['.larakube.json'], true)['environments']['publish']['release'])->toBe(['branch' => 'main', 'deploy' => repoDeploy()])
        ->and($files['.github/workflows/larakube-publish.yml'])->toBe($plain['.github/workflows/larakube-publish.yml'])
        ->and(Yaml::parse($files['.github/workflows/larakube-publish.yml'])['jobs'])->not->toHaveKey('deploy')
        ->and($workflow['on'])->toBe(['workflow_run' => ['workflows' => ['Publish image'], 'types' => ['completed']]])
        ->and($workflow['permissions'])->toBe(['contents' => 'read', 'actions' => 'read', 'packages' => 'read'])
        ->and($deploy['if'])->toBe("\${{ github.event.workflow_run.conclusion == 'success' && github.event.workflow_run.head_branch == 'main' }}")
        ->and($steps)->toContain('actions/runs/$RUN_ID/jobs')
        ->and($steps)->toContain('https://ghcr.io/v2/acme/guest-book/manifests/$tag')
        ->and($steps)->toContain('releases/download/v0.55.0/larakube-linux-x64')
        ->and($steps)->toContain(str_repeat('ab', 32).'  $RUNNER_TEMP/larakube')
        ->and($steps)->toContain('sha256sum --check --strict')
        ->and($steps)->toContain('--repository="ghcr.io/acme/guest-book"')
        ->and($steps)->toContain('--digest="${{ steps.version.outputs.digest }}"')
        ->and($steps)->toContain('larakube app:update production')
        ->and($steps)->toContain('--domain="$APP_HOST"')
        ->and($steps)->toContain('luchtech.dev/tool=acme-guest-book,luchtech.dev/instance=guests-example-com')
        ->and($steps)->toContain('https://$APP_HOST/up')
        ->and($deploy['env'])->toBe(['APP_HOST' => 'guests.example.com']);

    $key = collect($deploy['steps'])->firstWhere('name', 'Use the deploy key');
    expect($key['env'])->toBe(['DEPLOY_KUBECONFIG' => '${{ secrets.PRODUCTION_KUBECONFIG }}'])
        ->and($key['run'])->not->toContain('echo "$DEPLOY_KUBECONFIG"')
        ->and($key['run'])->toContain('umask 077');

    // Every action the deploy workflow runs is named by its commit.
    foreach ($deploy['steps'] as $step) {
        if (isset($step['uses'])) {
            expect($step['uses'])->toMatch('/^[\w.-]+\/[\w.-]+@[0-9a-f]{40}$/');
        }
    }
});

test('the deploy workflow waits for the publish workflow by the name the repo gave it', function (): void {
    $publish = ['image' => 'acme/guest-book', 'branch' => 'main'];
    $first = generatedFiles(runRepoCommand(laravelRepo(), [], publish: $publish));
    $theirs = str_replace('name: Publish image', 'name: "image"', $first['.github/workflows/larakube-publish.yml'])."# changed by the team\n";
    $repo = [...laravelRepo(), ...$first, '.github/workflows/larakube-publish.yml' => $theirs];
    $files = generatedFiles(runRepoCommand($repo, [], publish: [...$publish, 'deploy' => repoDeploy(), 'keep_workflow' => true]));

    expect(Yaml::parse($files['.github/workflows/larakube-deploy.yml'])['on']['workflow_run']['workflows'])->toBe(['image'])
        ->and($files)->not->toHaveKey('.github/workflows/larakube-publish.yml');

    // Without that, picked settings write the publish workflow again, as before.
    $rewritten = generatedFiles(runRepoCommand($repo, [], publish: [...$publish, 'deploy' => repoDeploy()]));
    expect($rewritten)->toHaveKey('.github/workflows/larakube-publish.yml')
        ->and(Yaml::parse($rewritten['.github/workflows/larakube-deploy.yml'])['on']['workflow_run']['workflows'])->toBe(['Publish image']);

    $nameless = runRepoCommand([...$repo, '.github/workflows/larakube-publish.yml' => "on: push\njobs: {}\n"], [], publish: [...$publish, 'deploy' => repoDeploy(), 'keep_workflow' => true]);
    expect($nameless['success'])->toBeFalse()
        ->and($nameless['error'])->toContain('has no name the deploy workflow can wait for');
});

test('the next version stops the build when the list of versions cannot be read', function (array $pages, string $wanted, int $exit, string $expected): void {
    $workflow = Yaml::parse(generatedFiles(runRepoCommand(laravelRepo(), [], publish: ['image' => 'acme/guest-book', 'branch' => 'main']))['.github/workflows/larakube-publish.yml']);
    $script = collect($workflow['jobs']['version']['steps'])->firstWhere('id', 'pick')['run'];

    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    $root = $folder->path();
    mkdir("{$root}/bin");
    foreach ($pages as $number => $page) {
        file_put_contents("{$root}/page{$number}.code", (string) $page[0]);
        file_put_contents("{$root}/page{$number}.json", $page[1]);
        file_put_contents("{$root}/page{$number}.head", $page[2] ?? '');
    }
    // Stands in for curl: answers the pages in order, as the registry would.
    file_put_contents("{$root}/bin/curl", <<<'SH'
        #!/usr/bin/env bash
        dir="$(dirname "$0")/.."
        n=$(cat "$dir/count" 2>/dev/null || echo 0)
        echo $((n + 1)) > "$dir/count"
        [ -f "$dir/page$n.code" ] || exit 7
        out=''; head=''
        while [ $# -gt 0 ]; do case "$1" in -o) out="$2"; shift ;; -D) head="$2"; shift ;; esac; shift; done
        cp "$dir/page$n.json" "$out"; cp "$dir/page$n.head" "$head"
        printf '%s' "$(cat "$dir/page$n.code")"
        SH);
    chmod("{$root}/bin/curl", 0755);
    file_put_contents("{$root}/step.sh", $script);

    $process = Process::path($root)->env([
        'PATH' => "{$root}/bin:".getenv('PATH'), 'WANTED' => $wanted, 'TOKEN' => 'x', 'GITHUB_OUTPUT' => "{$root}/out",
    ])->run('bash -e step.sh');

    expect($process->exitCode())->toBe($exit)
        ->and($exit === 0 ? trim((string) file_get_contents("{$root}/out")) : $process->output())->toContain($expected);
})->with([
    'no package yet' => [[[404, '{"errors":[]}']], '', 0, 'tag=v0.0.1'],
    'the next one' => [[[200, '{"tags":["v0.0.9","v0.0.10","latest"]}']], '', 0, 'tag=v0.0.11'],
    'the newest is on the second page' => [[[200, '{"tags":["v0.0.1"]}', "link: </v2/acme/guest-book/tags/list?n=1000&last=v0.0.1>; rel=\"next\"\r\n"], [200, '{"tags":["v0.2.0"]}']], '', 0, 'tag=v0.2.1'],
    'typed by hand' => [[[200, '{"tags":["v0.0.1"]}']], '1.0.0', 0, 'tag=v1.0.0'],
    'made before' => [[[200, '{"tags":["v0.0.1"]}']], 'v0.0.1', 1, 'exists already'],
    'not a version' => [[[200, '{"tags":[]}']], 'next', 1, 'Use a version like'],
    'no answer' => [[], '', 1, 'does not answer'],
    'not allowed' => [[[403, '{}']], '', 1, 'answered 403'],
    'an answer that is not a list' => [[[200, '{"tags":"v0.0.1"}']], '', 1, 'cannot be read'],
    'a second page that fails' => [[[200, '{"tags":["v0.0.1"]}', "link: </v2/acme/guest-book/tags/list?last=v0.0.1>; rel=\"next\"\r\n"], [500, '{}']], '', 1, 'answered 500'],
    'a second page that is missing' => [[[200, '{"tags":["v0.0.1"]}', "link: </v2/acme/guest-book/tags/list?last=v0.0.1>; rel=\"next\"\r\n"], [404, '{}']], '', 1, 'answered 404'],
    'a next page of another package' => [[[200, '{"tags":["v0.0.1"]}', "link: </v2/other/app/tags/list>; rel=\"next\"\r\n"]], '', 1, 'not this package'],
]);

test('a repo that deploys itself gets the listing its deploy job packages the app with', function (): void {
    $listing = ['slug' => 'acme-guest-book', 'name' => 'Guest Book', 'description' => 'Signs guests in.', 'category' => 'tools', 'prefix' => 'guests', 'env' => []];
    $publish = ['image' => 'acme/guest-book', 'branch' => 'main', 'deploy' => repoDeploy(), 'listing' => $listing];
    $result = runRepoCommand(laravelRepo(), [], publish: $publish);
    $files = generatedFiles($result);
    $again = generatedFiles(runRepoCommand([...laravelRepo(), ...$files], [], publish: $publish));

    expect(json_decode($files['.larakube/release.json'], true))->toBe($listing)
        ->and($files['.larakube/release.json'])->toContain('"env": {}')
        ->and(collect($result['files'])->firstWhere('path', '.larakube/release.json')['about'])->toContain('deploy job')
        ->and($again)->toBeEmpty()
        ->and(generatedFiles(runRepoCommand(laravelRepo(), [], publish: ['image' => 'acme/guest-book', 'branch' => 'main', 'listing' => $listing])))->not->toHaveKey('.larakube/release.json');
});

test('the deploy workflow stays when the files are written again, and is removed when the repo stops deploying itself', function (): void {
    $repo = laravelRepo();
    $publish = ['image' => 'acme/guest-book', 'branch' => 'main'];
    $on = generatedFiles(runRepoCommand($repo, [], publish: [...$publish, 'deploy' => repoDeploy()]));
    $again = runRepoCommand([...$repo, ...$on], [], publish: [...$publish, 'deploy' => repoDeploy()]);
    $off = runRepoCommand([...$repo, ...$on], [], publish: $publish);

    expect(generatedFiles($again))->toBeEmpty()
        ->and($again['removed'])->toBe([])
        ->and(array_column($off['removed'], 'path'))->toBe(['.github/workflows/larakube-deploy.yml'])
        ->and(generatedFiles($off))->not->toHaveKey('.github/workflows/larakube-publish.yml')
        ->and(json_decode(generatedFiles($off)['.larakube.json'], true)['environments']['publish']['release'])->toBe(['branch' => 'main']);
});

test('the LaraKube folder a deploying repo gets never reaches the image', function (): void {
    $listing = ['slug' => 'acme-guest-book', 'name' => 'Guest Book', 'description' => 'Signs guests in.', 'category' => 'tools', 'prefix' => 'guests', 'env' => []];
    $publish = ['image' => 'acme/guest-book', 'branch' => 'main', 'deploy' => repoDeploy(), 'listing' => $listing];
    $new = generatedFiles(runRepoCommand(laravelRepo(), [], publish: $publish));

    $first = generatedFiles(runRepoCommand(laravelRepo(), [], publish: ['image' => 'acme/guest-book', 'branch' => 'main']));
    $theirs = "vendor\n.env\n";
    $existing = generatedFiles(runRepoCommand([...laravelRepo(), ...$first, '.dockerignore' => $theirs], [], publish: $publish));
    $already = generatedFiles(runRepoCommand([...laravelRepo(), ...$first, '.dockerignore' => "vendor\n.larakube\n"], [], publish: $publish));

    expect(explode("\n", $new['.dockerignore']))->toContain('.larakube/')
        ->and($existing['.dockerignore'])->toBe("vendor\n.env\n.larakube/\n")
        ->and($already)->not->toHaveKey('.dockerignore');
});

test('deploying from the repo is refused without a branch or with a setting that is off', function (array $publish, string $message): void {
    $result = runRepoCommand(laravelRepo(), [], publish: $publish);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain($message);
})->with([
    'no branch' => [['image' => 'acme/guest-book', 'branch' => null, 'deploy' => repoDeploy()], 'needs a branch'],
    'a secret name with a space' => [['image' => 'acme/guest-book', 'branch' => 'main', 'deploy' => repoDeploy(['secret' => 'my key'])], 'secret name'],
    'a checksum that is not sha256' => [['image' => 'acme/guest-book', 'branch' => 'main', 'deploy' => repoDeploy(['cliSha256' => 'abc'])], 'sha256'],
    'no version' => [['image' => 'acme/guest-book', 'branch' => 'main', 'deploy' => repoDeploy(['cliVersion' => 'latest'])], 'version'],
]);

test('an image outside the repo owner, or a branch git refuses, is refused', function (array $publish, string $message): void {
    $result = runRepoCommand(laravelRepo(), [], publish: $publish);

    expect($result['success'])->toBeFalse()->and($result['error'])->toContain($message);
})->with([
    'another owner' => [['image' => 'someone/app', 'branch' => null], 'under acme'],
    'uppercase' => [['image' => 'acme/App', 'branch' => null], 'lowercase'],
    'a bad branch' => [['image' => 'acme/app', 'branch' => '../main'], 'branch'],
]);

test('extensions come from composer.json and from packages known to need them', function (): void {
    $questions = questionsByKey(runRepoCommand(laravelRepo(['ext-json' => '*', 'ext-ldap' => '*', 'spatie/laravel-medialibrary' => '^11.0'])));

    expect($questions['extensions']['value'])->toEqualCanonicalizing(['ldap', 'gd', 'exif'])
        ->and($questions['extensions']['reason'])->toContain('spatie/laravel-medialibrary')
        ->and(generatedFiles(runRepoCommand(laravelRepo(), ['extensions' => ['gd']]))['Dockerfile.php'])->toContain('install-php-extensions gd');
});

test('a Debian app builds from the Debian image, SSR included', function (): void {
    $dockerfile = generatedFiles(runRepoCommand(laravelRepo(scripts: ['build' => 'vite build && vite build --ssr']), ['os' => 'debian', 'features' => ['ssr']]))['Dockerfile.php'];

    expect($dockerfile)->toContain('serversideup/php:8.5-fpm-nginx AS base')->toContain('apt-get install')->not->toContain('apk add');
});

test('the same answers always give the same files', function (): void {
    expect(runRepoCommand(laravelRepo(), []))->toBe(runRepoCommand(laravelRepo(), []));
});

test('answers the app cannot run are refused', function (array $answers, string $message): void {
    $result = runRepoCommand(laravelRepo(['laravel/octane' => '^3.0', 'laravel/horizon' => '^6.0']), $answers);

    expect($result['success'])->toBeFalse()->and($result['error'])->toContain($message);
})->with([
    'a value that is not a choice' => [['database' => 'oracle'], "isn't one of the choices"],
    'an unknown question' => [['shell' => 'x'], 'Unknown question'],
    'a missing package' => [['features' => ['reverb']], 'laravel/reverb'],
    'two queue runners' => [['features' => ['horizon', 'queues']], "can't be picked together"],
    'SQLite on FrankenPHP' => [['server' => 'frankenphp', 'database' => 'sqlite'], "doesn't work with"],
]);

test('Laravel Go and Rust repos get their own image, and Rust its crate features', function (string $framework, array $files, array $paths, string $dockerfile): void {
    $repo = [...$files, 'package.json' => ['scripts' => ['build' => 'vite build']], '.env.example' => "DB_CONNECTION=pgsql\nCACHE_STORE=redis\n"];
    $generated = generatedFiles(runRepoCommand($repo, [], $framework, paths: ['package-lock.json', ...$paths]));
    $workflow = $generated['.github/workflows/larakube-publish.yml'];

    expect($generated)->toHaveKeys([$dockerfile, '.larakube.json'])
        ->and(json_decode($generated['.larakube.json'], true))->toMatchArray(['framework' => $framework, 'database' => 'postgres', 'cacheDriver' => 'redis'])
        ->and($workflow)->toContain("file: {$dockerfile}")->not->toContain('composer')
        ->and(Yaml::parse($workflow))->toBeArray();

    if ($framework === 'laravel-rust') {
        expect($generated['Cargo.toml'])->toContain('"database-postgres", "redis"');
    }
})->with([
    'Go' => ['laravel-go', ['go.mod' => "module acme\n"], ['go.sum'], 'Dockerfile.laravel-go'],
    'Rust' => ['laravel-rust', ['Cargo.toml' => "[dependencies]\nlaravel-rust = \"0.3\"\n"], ['Cargo.lock', 'src/main.rs'], 'Dockerfile.laravel-rust'],
    // A Rust app made in LaraKube Cloud has no Cargo.lock until it is first built.
    'Rust without Cargo.lock' => ['laravel-rust', ['Cargo.toml' => "[dependencies]\nlaravel-rust = \"0.3\"\n"], ['src/main.rs'], 'Dockerfile.laravel-rust'],
]);

test('a new repo gets the publish environment, with nothing about a server in it', function (): void {
    $environments = json_decode(generatedFiles(runRepoCommand(laravelRepo(), []))['.larakube.json'], true)['environments'];

    expect(array_keys($environments))->toBe(['local', 'publish'])
        ->and($environments['publish'])->toBe(['excludeFeatures' => [], 'registry' => ['provider' => 'ghcr', 'image' => null, 'host' => null], 'resources' => [], 'replicas' => []]);
});

test('a repo with a blueprint gets only what publishing still needs', function (): void {
    $blueprint = json_encode(['name' => 'blog', 'framework' => 'laravel', 'database' => 'postgres', 'phpVersion' => '8.4', 'serverVariation' => 'fpm-nginx', 'fromTheFuture' => ['a' => 1.0], 'environments' => ['local' => ['plex' => ['postgres']], 'production' => ['hosts' => ['web' => 'blog.example.com']]]], JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION)."\n";
    $result = runRepoCommand([...laravelRepo(), '.larakube.json' => $blueprint, 'Dockerfile.php' => "FROM mine\n"], []);
    $files = generatedFiles($result);
    $after = json_decode($files['.larakube.json'], true);

    expect(array_keys($files))->toEqualCanonicalizing(['.larakube.json', '.dockerignore', '.github/workflows/larakube-publish.yml'])
        ->and(array_keys($after['environments']))->toBe(['local', 'production', 'publish'])
        ->and(json_decode($blueprint, true))->toBe([...$after, 'environments' => array_diff_key($after['environments'], ['publish' => 1])])
        ->and($files['.larakube.json'])->toEndWith("}\n")
        ->and($files['.github/workflows/larakube-publish.yml'])->toContain("php-version: '8.4'")
        ->and($result['files'][0]['about'])->toContain('publish');

    // Once merged, there is nothing left to add.
    expect(generatedFiles(runRepoCommand([...laravelRepo(), ...$files, 'Dockerfile.php' => "FROM mine\n"], [])))->toBeEmpty();
});

test('a blueprint that names no environment keeps its default ones', function (): void {
    $after = json_decode(generatedFiles(runRepoCommand([...laravelRepo(), '.larakube.json' => '{"name":"blog","phpVersion":"8.4"}', 'Dockerfile.php' => 'FROM mine'], []))['.larakube.json'], true);

    expect(array_keys($after['environments']))->toBe(['local', 'production', 'publish']);
});

test('a formatter in the repo is told to skip the generated files', function (array $files, array $paths, ?string $expected): void {
    $generated = generatedFiles(runRepoCommand([...laravelRepo(), ...$files], [], paths: ['package-lock.json', ...$paths]));

    expect($generated['.prettierignore'] ?? null)->toBe($expected);
})->with(fn (): array => [
    'no formatter' => [[], [], null],
    'Vite+' => [['package.json' => ['scripts' => ['build' => 'vp build'], 'devDependencies' => ['vite-plus' => '1.8.0']]], [], ".larakube.json\n.github/workflows/larakube-*.yml\n"],
    'an ignore file' => [['.prettierignore' => "dist\n.larakube.json"], [], "dist\n.larakube.json\n.github/workflows/larakube-*.yml\n"],
    'an ignore file Cloud did not read' => [[], ['.prettierignore'], null],
]);

test('a repo file cannot reach outside its folder, and a broken blueprint is refused', function (): void {
    expect(runRepoCommand([...laravelRepo(), '../evil.php' => 'x'])['error'])->toContain('not a path inside a repo')
        ->and(runRepoCommand([...laravelRepo(), '.larakube.json' => '{oops'], [])['error'])->toContain('not valid JSON')
        ->and(runRepoCommand(laravelRepo(), [], paths: ['package-lock.json', '.larakube.json'])['error'])->toContain('contents')
        ->and(runRepoCommand(laravelRepo(), framework: 'django')['success'])->toBeFalse();
});

test('composer PHP constraints', function (string $constraint, array $allowed): void {
    $versions = ['8.2', '8.3', '8.4', '8.5', '8.6'];

    expect(array_values(array_filter($versions, fn (string $version): bool => PhpConstraint::allows($constraint, $version))))->toBe($allowed);
})->with([
    ['^8.3', ['8.3', '8.4', '8.5', '8.6']],
    ['~8.4.0', ['8.4']],
    ['~8.4', ['8.4', '8.5', '8.6']],
    ['8.3.*', ['8.3']],
    ['8.*', ['8.2', '8.3', '8.4', '8.5', '8.6']],
    ['>=8.2 <8.5', ['8.2', '8.3', '8.4']],
    ['>= 8.4', ['8.4', '8.5', '8.6']],
    ['^7.4 || ^8.5', ['8.5', '8.6']],
    ['8.2 - 8.3', ['8.2', '8.3']],
    ['^7.4|~8.3.0', ['8.3']],
    ['*', ['8.2', '8.3', '8.4', '8.5', '8.6']],
]);

test('a NestJS repo is asked only for what a Node server can use, answered from its files', function (): void {
    $files = [
        'package.json' => ['scripts' => ['build' => 'nest build'], 'dependencies' => ['@nestjs/core' => '^12.0']],
        'prisma/schema.prisma' => "datasource db {\n  provider = \"postgresql\"\n  url      = env(\"DATABASE_URL\")\n}\n",
        '.env.example' => "DATABASE_URL=\nREDIS_URL=\n",
    ];
    $result = runRepoCommand($files, framework: 'nestjs');
    $questions = questionsByKey($result);

    expect($result['problems'])->toBeEmpty()
        ->and(array_keys($questions))->toBe(['database', 'cache', 'storage'])
        ->and($questions['database']['value'])->toBe('postgres')
        ->and($questions['database']['reason'])->toContain('prisma/schema.prisma')
        ->and($questions['cache']['value'])->toBe('redis')
        ->and($questions['storage']['value'])->toBeNull();

    $generated = generatedFiles(runRepoCommand($files, [], 'nestjs'));
    $blueprint = json_decode($generated['.larakube.json'], true);

    expect($blueprint['framework'])->toBe('nestjs')
        ->and($blueprint['database'] ?? ($blueprint['databases'][0] ?? null))->toBe('postgres')
        ->and($generated['Dockerfile.nestjs'])->toContain('prisma')->toContain('dist/src/main.js')
        ->and($generated['.github/workflows/larakube-publish.yml'])->toContain('file: Dockerfile.nestjs')->toContain('target: deploy');
});

test('a Docusaurus repo is asked nothing and gets a static image, its web server file and a workflow with no stage', function (): void {
    $files = ['package.json' => ['scripts' => ['build' => 'docusaurus build'], 'dependencies' => ['@docusaurus/core' => '^3.10']]];
    $result = runRepoCommand($files, framework: 'docusaurus');

    expect($result['problems'])->toBeEmpty()->and($result['questions'])->toBe([]);

    $generated = generatedFiles(runRepoCommand($files, [], 'docusaurus'));

    expect($generated)->toHaveKeys(['.larakube.json', 'Dockerfile.static', 'Caddyfile', '.dockerignore', '.github/workflows/larakube-publish.yml'])
        ->and($generated['Caddyfile'])->toContain(':8080')
        ->and($generated['.github/workflows/larakube-publish.yml'])->toContain('file: Dockerfile.static')->not->toContain('target:')->not->toContain('secret-files');
});

test('an Astro or Vite repo is asked nothing, and its public values reach the build from the repo and its GitHub variables', function (string $framework, array $packages, string $prefix): void {
    $files = ['package.json' => ['scripts' => ['build' => 'build'], 'dependencies' => $packages]];

    expect(runRepoCommand($files, framework: $framework))->problems->toBeEmpty()->questions->toBeEmpty();

    $generated = generatedFiles(runRepoCommand($files, [], $framework));
    $workflow = $generated['.github/workflows/larakube-publish.yml'];

    expect($generated)->toHaveKeys(['.larakube.json', 'Dockerfile.static', 'Caddyfile', '.dockerignore'])
        ->and($generated['Dockerfile.static'])->toContain('target=/app/.env.production')
        ->and($workflow)->toContain('file: Dockerfile.static')->not->toContain('target:')
        ->toContain('cp .env.production .env.build')
        ->toContain('test("^('.$prefix.')")')
        ->toContain('"\\(.key)=\\(.value | @json)"')
        ->toContain("BUILD_ENV_HASH=\${{ hashFiles('.env.build') }}")
        ->toContain('secret-files: dotenv=./.env.build');
})->with([
    'Astro' => ['astro', ['astro' => '^6.0'], 'PUBLIC_'],
    'Vite' => ['vite', ['vite' => '^8.0'], 'VITE_'],
]);
