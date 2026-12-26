<?php

use Illuminate\Support\Facades\Artisan;
use LaraKube\AppSchema\AppSchema;
use LaraKube\AppSchema\AppSpec;
use Spatie\TemporaryDirectory\TemporaryDirectory;
use Symfony\Component\Yaml\Yaml;

/**
 * @param  array<string, mixed>  $blueprint
 * @param  array<string, mixed>  $listing
 * @return array<string, mixed>
 */
function runAppPackage(array $blueprint, array $listing = [], string $framework = 'laravel-rust', ?string $envExample = null): array
{
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($folder->path('repo.json'), json_encode([
        'name' => 'acme/guest-book',
        'framework' => $framework,
        'files' => ['.larakube.json' => json_encode($blueprint, JSON_THROW_ON_ERROR)] + ($envExample === null ? [] : ['.env.example' => $envExample]),
    ], JSON_THROW_ON_ERROR));
    file_put_contents($folder->path('release.json'), json_encode([
        'slug' => 'acme-guest-book',
        'name' => 'Guest Book',
        'description' => 'Visitors sign a guest book.',
        'category' => 'tools',
        'prefix' => 'guests',
        'repository' => 'ghcr.io/acme/guest-book',
        'tag' => 'v1.2.0',
        ...$listing,
    ], JSON_THROW_ON_ERROR));

    $exit = Artisan::call('cloud:app:package', ['--repo-file' => $folder->path('repo.json'), '--release-file' => $folder->path('release.json'), '--json' => true]);
    $lines = array_filter(explode("\n", trim(Artisan::output())));
    $result = json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    expect($exit)->toBe($result['success'] ? 0 : 1);

    return $result;
}

/** @return array<string, mixed> */
function appPackageBlueprint(array $overrides = []): array
{
    return [
        'name' => 'guest-book',
        'framework' => 'laravel-rust',
        'features' => ['queues', 'scheduler'],
        'database' => 'postgres',
        'cacheDriver' => 'redis',
        'queueDriver' => 'redis',
        'objectStorage' => 'seaweedfs',
        'environments' => [
            'local' => [],
            'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book'], 'resources' => ['web' => ['limits' => ['memory' => '768Mi']]]],
        ],
        ...$overrides,
    ];
}

it('packages a Laravel Rust app the community rules accept', function (): void {
    $result = runAppPackage(appPackageBlueprint());

    expect($result['success'])->toBeTrue()
        ->and(array_column($result['files'], 'path'))->toBe(['app.yaml', 'manifests/app.yaml']);

    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    foreach ($result['files'] as $file) {
        @mkdir(dirname($folder->path($file['path'])), recursive: true);
        file_put_contents($folder->path($file['path']), $file['contents']);
    }
    $app = Yaml::parseFile($folder->path('app.yaml'));
    $manifests = $result['files'][1]['contents'];

    expect($app['slug'])->toBe('acme-guest-book')
        ->and($app['version'])->toBe('1.2.0')
        ->and($app['images']['app'])->toBe(['repository' => 'ghcr.io/acme/guest-book', 'tag' => 'v1.2.0'])
        ->and($app['requires'])->toBe(['database' => ['engines' => ['postgres']], 'redis' => ['source' => 'commons'], 's3' => ['source' => 'commons']])
        ->and($app['secrets'])->toBe([['name' => 'app-key', 'kind' => 'random_string', 'length' => 32]])
        ->and(array_column($app['components'], 'name'))->toBe(['acme-guest-book', 'acme-guest-book-worker', 'acme-guest-book-scheduler'])
        ->and($app['components'][0]['resources']['limits']['memory'])->toBe('768Mi')
        ->and($app['hosts'][0]['prefix'])->toBe('guests')
        ->and($manifests)->toContain('./app migrate --force')
        ->and($manifests)->toContain('exec ./app queue:work')
        ->and($manifests)->toContain('exec ./app schedule:work')
        ->and($manifests)->toContain('${requires.database.credentials_secret}');

    $byPart = [];
    foreach (explode("\n---\n", $manifests) as $document) {
        $doc = Yaml::parse(str_replace('${labels_yaml}', '', $document));
        if (is_array($doc) && ($doc['kind'] ?? null) === 'Deployment') {
            $byPart[$doc['spec']['template']['spec']['containers'][0]['name']] = $doc;
        }
    }
    $scheduler = $byPart['scheduler'];
    $worker = $byPart['worker'];

    expect($scheduler['spec']['strategy'] ?? null)->toBe(['type' => 'Recreate'])
        ->and($scheduler['spec']['template']['spec']['terminationGracePeriodSeconds'] ?? null)->toBe(120)
        ->and($worker['spec']['strategy'] ?? null)->toBe(['type' => 'Recreate'])
        ->and($byPart['web']['spec']['strategy'] ?? null)->toBeNull()
        ->and($worker['spec']['template']['spec']['terminationGracePeriodSeconds'] ?? null)->toBeNull();

    $app['images']['app']['digest'] = 'sha256:'.str_repeat('a', 64);
    file_put_contents($folder->path('app.yaml'), Yaml::dump($app, 6, 2));
    expect(app(AppSchema::class)->validate(AppSpec::fromDirectory($folder->path()), community: true)->errors)->toBeEmpty();
});

it('packages a Laravel PHP app', function (): void {
    $result = runAppPackage(appPackageBlueprint([
        'framework' => 'laravel',
        'serverVariation' => 'fpm-nginx',
        'cacheDriver' => 'database',
        'queueDriver' => 'database',
        'objectStorage' => null,
        'environments' => [
            'local' => [],
            'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book'], 'resources' => ['default' => ['limits' => ['memory' => '352Mi']], 'queues' => ['limits' => ['memory' => '160Mi']]]],
        ],
    ]), framework: 'laravel');

    expect($result['success'])->toBeTrue();

    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    foreach ($result['files'] as $file) {
        @mkdir(dirname($folder->path($file['path'])), recursive: true);
        file_put_contents($folder->path($file['path']), $file['contents']);
    }
    $app = Yaml::parseFile($folder->path('app.yaml'));
    $manifests = $result['files'][1]['contents'];

    $byPart = [];
    $kinds = [];
    foreach (explode("\n---\n", $manifests) as $document) {
        $doc = Yaml::parse(str_replace('${labels_yaml}', '', $document));
        $kinds[] = $doc['kind'];
        if ($doc['kind'] === 'Deployment') {
            $byPart[$doc['spec']['template']['spec']['containers'][0]['name']] = $doc['spec']['template']['spec'];
        }
        if ($doc['kind'] === 'Service') {
            $service = $doc;
        }
    }
    $web = $byPart['web']['containers'][0];
    $env = collect($web['env'])->keyBy('name');

    expect($kinds)->toBe(['PersistentVolumeClaim', 'Deployment', 'Deployment', 'Deployment', 'Service'])
        ->and($app['requires'])->toBe(['database' => ['engines' => ['postgres']]])
        ->and($app['backup']['volumes'][0])->toBe(['component' => 'acme-guest-book', 'claim' => 'storage', 'size' => '2Gi', 'paths' => ['/var/www/html/storage/app']])
        ->and($app['components'][0]['resources']['limits']['memory'])->toBe('352Mi')
        ->and($app['components'][1]['resources']['limits']['memory'])->toBe('160Mi')
        ->and($web['ports'][0]['containerPort'])->toBe(8080)
        ->and($web['startupProbe']['httpGet'])->toBe(['path' => '/up', 'port' => 8080])
        ->and($service['spec']['ports'][0]['targetPort'])->toBe(8080)
        ->and($env['DB_CONNECTION']['value'])->toBe('pgsql')
        ->and($env['DB_URL']['valueFrom']['secretKeyRef'])->toBe(['name' => '${requires.database.credentials_secret}', 'key' => 'DATABASE_URL'])
        ->and($web['volumeMounts'])->toBe([['name' => 'storage', 'mountPath' => '/var/www/html/storage/app']])
        ->and($byPart['web']['securityContext'])->toBe(['fsGroup' => 33])
        ->and($byPart['web']['volumes'][0]['persistentVolumeClaim']['claimName'])->toBe('${volume:storage.name}')
        ->and($byPart['web']['initContainers'][0]['args'])->toBe(['sh', '-c', 'php artisan migrate --force'])
        ->and($byPart['worker']['containers'][0]['args'])->toBe(['sh', '-c', 'exec php artisan queue:work'])
        ->and($byPart['worker']['containers'][0])->not->toHaveKey('command')
        ->and($byPart['scheduler']['containers'][0]['args'])->toBe(['sh', '-c', 'exec php artisan schedule:work'])
        ->and($byPart['scheduler']['volumes'][0]['name'])->toBe('storage');

    $app['images']['app']['digest'] = 'sha256:'.str_repeat('a', 64);
    file_put_contents($folder->path('app.yaml'), Yaml::dump($app, 6, 2));
    expect(app(AppSchema::class)->validate(AppSpec::fromDirectory($folder->path()), community: true)->errors)->toBeEmpty();
});

it('runs Horizon as a Laravel PHP app\'s worker', function (): void {
    $result = runAppPackage(appPackageBlueprint(['framework' => 'laravel', 'features' => ['horizon'], 'objectStorage' => null]), framework: 'laravel');

    expect($result['success'])->toBeTrue()
        ->and($result['files'][1]['contents'])->toContain('exec php artisan horizon')
        ->and($result['files'][1]['contents'])->not->toContain('queue:work');
});

it('leaves out what the app does not use', function (): void {
    $result = runAppPackage(appPackageBlueprint(['features' => [], 'cacheDriver' => null, 'queueDriver' => null, 'objectStorage' => null]));
    $app = Yaml::parse($result['files'][0]['contents']);

    expect($app['requires'])->toBe(['database' => ['engines' => ['postgres']]])
        ->and(array_column($app['components'], 'name'))->toBe(['acme-guest-book'])
        ->and($result['files'][1]['contents'])->not->toContain('queue:work');
});

it('refuses what store apps cannot run yet', function (array $blueprint, string $framework, string $says): void {
    $result = runAppPackage($blueprint, framework: $framework);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain($says);
})->with([
    'Statamic' => [appPackageBlueprint(['framework' => 'statamic']), 'statamic', "can't be added to the store yet"],
    'Laravel PHP on SQLite' => [appPackageBlueprint(['framework' => 'laravel', 'database' => 'sqlite']), 'laravel', 'SQLite can\'t be used by Laravel store apps yet'],
    'NestJS on SQLite' => [appPackageBlueprint(['framework' => 'nestjs', 'database' => 'sqlite']), 'nestjs', 'SQLite can\'t be used by NestJS store apps yet'],
    'search' => [appPackageBlueprint(['scoutDriver' => 'meilisearch']), 'laravel-rust', 'Search engines'],
    'MongoDB' => [appPackageBlueprint(['database' => 'mongodb']), 'laravel-rust', 'MongoDB'],
]);

it('refuses a listing it cannot use', function (): void {
    $result = runAppPackage(appPackageBlueprint(), ['slug' => 'Acme/Guest Book']);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('"slug"');
});

it('places each .env.example key where the publisher chose, and keeps what LaraKube Cloud sets', function (): void {
    $example = implode("\n", [
        'APP_NAME=Laravel',
        'APP_KEY=',
        'DATABASE_URL=postgres://root:secret@127.0.0.1/blog',
        'REDIS_URL=redis://127.0.0.1:6379',
        'MAIL_HOST=mailpit',
        'BLOG_TITLE="My blog"',
        'POSTS_PER_PAGE=10',
        'SHOW_DRAFTS=false',
        'SENTRY_DSN=',
        'WEBHOOK_SIGNING_KEY=change-me',
        'STRIPE_SECRET=sk_test_placeholder',
        'ANALYTICS_TOKEN=placeholder',
    ]);
    $result = runAppPackage(appPackageBlueprint(), ['env' => [
        'BLOG_TITLE' => ['as' => 'setting', 'label' => 'Blog title', 'help' => 'Shown in the header.'],
        'SHOW_DRAFTS' => ['as' => 'setting'],
        'WEBHOOK_SIGNING_KEY' => ['as' => 'generate', 'length' => 48],
        'STRIPE_SECRET' => ['as' => 'ask', 'label' => 'Stripe secret key', 'required' => true],
        'POSTS_PER_PAGE' => ['as' => 'fixed', 'required' => true],
    ]], envExample: $example);

    expect($result['success'])->toBeTrue();
    $app = Yaml::parse($result['files'][0]['contents']);
    $manifests = $result['files'][1]['contents'];
    $wentTo = array_column($result['env_report'], 'went_to', 'key');

    expect($wentTo)->toMatchArray([
        'APP_NAME' => 'managed', 'APP_KEY' => 'managed', 'DATABASE_URL' => 'managed', 'REDIS_URL' => 'managed', 'MAIL_HOST' => 'managed',
        'BLOG_TITLE' => 'setting', 'SHOW_DRAFTS' => 'setting', 'POSTS_PER_PAGE' => 'fixed', 'SENTRY_DSN' => 'skip',
        'WEBHOOK_SIGNING_KEY' => 'generate', 'STRIPE_SECRET' => 'ask', 'ANALYTICS_TOKEN' => 'skip',
    ])
        ->and($app['settings'])->toBe([
            ['key' => 'BLOG_TITLE', 'label' => 'Blog title', 'help' => 'Shown in the header.', 'type' => 'string', 'default' => 'My blog'],
            ['key' => 'SHOW_DRAFTS', 'label' => 'Show Drafts', 'type' => 'boolean', 'default' => 'false'],
        ])
        ->and($app['env']['POSTS_PER_PAGE'])->toBe('10')
        ->and($app['env']['APP_NAME'])->toBe('Guest Book')
        ->and($app['env'])->not->toHaveKey('DATABASE_URL')
        ->and($app['secrets'][1])->toBe(['name' => 'webhook-signing-key', 'kind' => 'random_string', 'length' => 48])
        ->and($manifests)->toContain('name: WEBHOOK_SIGNING_KEY')
        ->and($app['inputs'])->toBe([['key' => 'stripe_secret', 'label' => 'Stripe secret key', 'type' => 'secret', 'required' => true, 'env' => 'STRIPE_SECRET']])
        ->and($result['files'][0]['contents'].$manifests)->not->toContain('sk_test_placeholder')->not->toContain('change-me')->not->toContain('root:secret');

    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    foreach ($result['files'] as $file) {
        @mkdir(dirname($folder->path($file['path'])), recursive: true);
        file_put_contents($folder->path($file['path']), $file['contents']);
    }
    $app['images']['app']['digest'] = 'sha256:'.str_repeat('a', 64);
    file_put_contents($folder->path('app.yaml'), Yaml::dump($app, 6, 2));
    expect(app(AppSchema::class)->validate(AppSpec::fromDirectory($folder->path()), community: true)->errors)->toBeEmpty();
});

it('gives log keys the framework\'s suggestion unless the publisher chooses', function (): void {
    $untouched = runAppPackage(appPackageBlueprint(), envExample: "LOG_CHANNEL=stack\nLOG_LEVEL=debug\n");
    $app = Yaml::parse($untouched['files'][0]['contents']);
    expect($app['env'])->toMatchArray(['LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'info', 'APP_ENV' => 'production', 'APP_DEBUG' => 'false'])
        ->and(collect($untouched['env_report'])->firstWhere('key', 'LOG_CHANNEL'))->toBe(['key' => 'LOG_CHANNEL', 'went_to' => 'fixed', 'reason' => 'framework-suggestion', 'value' => 'stderr']);

    $chosen = runAppPackage(appPackageBlueprint(), ['env' => ['LOG_CHANNEL' => ['as' => 'setting', 'label' => 'Log channel'], 'LOG_LEVEL' => ['as' => 'fixed']]], envExample: "LOG_CHANNEL=stack\nLOG_LEVEL=debug\n");
    $app = Yaml::parse($chosen['files'][0]['contents']);
    expect($app['settings'])->toBe([['key' => 'LOG_CHANNEL', 'label' => 'Log channel', 'type' => 'string', 'default' => 'stack']])
        ->and($app['env'])->not->toHaveKey('LOG_CHANNEL')
        ->and($app['env']['LOG_LEVEL'])->toBe('debug');

    $absent = runAppPackage(appPackageBlueprint(), envExample: "BLOG_TITLE=x\n");
    expect(Yaml::parse($absent['files'][0]['contents'])['env'])->toMatchArray(['LOG_CHANNEL' => 'stderr', 'LOG_LEVEL' => 'info']);
});

it('keeps an app\'s Redis address when Redis only runs its queue', function (): void {
    $result = runAppPackage(appPackageBlueprint(['cacheDriver' => 'database', 'queueDriver' => 'redis']), envExample: "REDIS_URL=redis://127.0.0.1:6379\nREDIS_DB=0\n");
    $app = Yaml::parse($result['files'][0]['contents']);

    expect(array_column($result['env_report'], 'went_to', 'key'))->toBe(['REDIS_URL' => 'managed', 'REDIS_DB' => 'managed'])
        ->and($app['env'])->not->toHaveKey('REDIS_URL')
        ->and($app['requires']['redis'])->toBe(['source' => 'commons']);
});

it('keeps production values the publisher can\'t change', function (): void {
    $result = runAppPackage(appPackageBlueprint(), ['env' => ['APP_DEBUG' => ['as' => 'setting'], 'APP_ENV' => ['as' => 'fixed']]], envExample: "APP_ENV=local\nAPP_DEBUG=true\n");
    $app = Yaml::parse($result['files'][0]['contents']);

    expect(array_column($result['env_report'], 'went_to', 'key'))->toBe(['APP_ENV' => 'managed', 'APP_DEBUG' => 'managed'])
        ->and($app['env'])->toMatchArray(['APP_ENV' => 'production', 'APP_DEBUG' => 'false'])
        ->and($app)->not->toHaveKey('settings');
});

it('refuses a choice it does not know', function (): void {
    $result = runAppPackage(appPackageBlueprint(), ['env' => ['BLOG_TITLE' => ['as' => 'publish']]], envExample: 'BLOG_TITLE=x');

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('"as" set to one of');
});

it('refuses a required key that installs would not get a value for', function (array $choice, string $says): void {
    $result = runAppPackage(appPackageBlueprint(), ['env' => ['SENTRY_DSN' => [...$choice, 'required' => true]]], envExample: "SENTRY_DSN=\n");

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain($says);
})->with([
    'left out' => [['as' => 'skip'], 'SENTRY_DSN is required, so choose'],
    'fixed with no value' => [['as' => 'fixed'], 'SENTRY_DSN is required, but .env.example gives it no value'],
    'setting with no value' => [['as' => 'setting'], 'gives it no value'],
]);

it('asks at install without requiring an answer unless the publisher said so', function (): void {
    $result = runAppPackage(appPackageBlueprint(), ['env' => ['SUPPORT_EMAIL' => ['as' => 'ask']]], envExample: "SUPPORT_EMAIL=\n");
    $app = Yaml::parse($result['files'][0]['contents']);

    expect($app['inputs'][0])->toMatchArray(['key' => 'support_email', 'type' => 'text', 'required' => false, 'env' => 'SUPPORT_EMAIL']);
});

it('sizes a part by what its kind of app needs when the project chose nothing', function (string $framework, array $extra, array $reserved, array $most): void {
    $result = runAppPackage(appPackageBlueprint([
        'framework' => $framework,
        'environments' => ['local' => [], 'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book'], 'resources' => ['queues' => ['limits' => ['memory' => '96Mi']]]]],
        ...$extra,
    ]), framework: $framework);

    expect($result['success'])->toBeTrue();
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($folder->path('app.yaml'), $result['files'][0]['contents']);
    $parts = Yaml::parseFile($folder->path('app.yaml'))['components'];

    // The web part takes the kind's own sizes; the queue worker keeps the project's one choice on top of them.
    expect($parts[0]['resources'])->toBe(['requests' => $reserved, 'limits' => $most])
        ->and($parts[1]['resources'])->toBe(['requests' => $reserved, 'limits' => ['cpu' => $most['cpu'], 'memory' => '96Mi']]);
})->with([
    'Go' => ['laravel-go', [], ['cpu' => '25m', 'memory' => '32Mi'], ['cpu' => '500m', 'memory' => '256Mi']],
    'Rust' => ['laravel-rust', [], ['cpu' => '25m', 'memory' => '64Mi'], ['cpu' => '500m', 'memory' => '256Mi']],
    'Laravel PHP' => ['laravel', ['serverVariation' => 'fpm-nginx', 'cacheDriver' => 'database', 'queueDriver' => 'database', 'objectStorage' => null], ['cpu' => '50m', 'memory' => '128Mi'], ['cpu' => '1', 'memory' => '1Gi']],
]);

/** @return array{0: array<string, mixed>, 1: string, 2: list<array<string, mixed>>} the app, its manifests and the web container */
function packagedParts(array $result): array
{
    expect($result['error'])->toBeNull();
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    foreach ($result['files'] as $file) {
        @mkdir(dirname($folder->path($file['path'])), recursive: true);
        file_put_contents($folder->path($file['path']), $file['contents']);
    }
    $app = Yaml::parseFile($folder->path('app.yaml'));
    $manifests = $result['files'][1]['contents'];

    $checked = $app;
    $checked['images']['app']['digest'] = 'sha256:'.str_repeat('a', 64);
    file_put_contents($folder->path('app.yaml'), Yaml::dump($checked, 6, 2));
    expect(app(AppSchema::class)->validate(AppSpec::fromDirectory($folder->path()), community: true)->errors)->toBeEmpty();

    $containers = [];
    foreach (explode("\n---\n", $manifests) as $document) {
        $doc = Yaml::parse(str_replace('${labels_yaml}', '', $document));
        if (is_array($doc) && ($doc['kind'] ?? null) === 'Deployment') {
            $containers[] = $doc['spec']['template']['spec'];
        }
    }

    return [$app, $manifests, $containers];
}

it('packages a NestJS app as one Node server that reads HOST, PORT and its database address', function (): void {
    $result = runAppPackage(appPackageBlueprint(['framework' => 'nestjs', 'features' => ['queues', 'scheduler'], 'environments' => ['local' => [], 'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book']]]]), framework: 'nestjs');
    [$app, $manifests, $pods] = packagedParts($result);
    $web = $pods[0]['containers'][0];
    $env = array_column($web['env'], 'value', 'name');

    expect(array_column($app['components'], 'name'))->toBe(['acme-guest-book'])
        ->and($app['components'][0]['resources'])->toBe(['requests' => ['cpu' => '50m', 'memory' => '128Mi'], 'limits' => ['cpu' => '500m', 'memory' => '512Mi']])
        ->and($app['requires'])->toBe(['database' => ['engines' => ['postgres']], 'redis' => ['source' => 'commons'], 's3' => ['source' => 'commons']])
        ->and($app)->not->toHaveKey('secrets')
        ->and($app['env'])->toMatchArray(['NODE_ENV' => 'production'])
        ->and($app['env'])->not->toHaveKey('CACHE_STORE')
        ->and($env)->toMatchArray(['HOST' => '0.0.0.0', 'PORT' => '3000', 'APP_URL' => 'https://${host}'])
        ->and($env)->not->toHaveKeys(['APP_KEY', 'SERVER_PORT'])
        ->and($web['ports'][0]['containerPort'])->toBe(3000)
        ->and($web['readinessProbe']['httpGet'])->toBe(['path' => '/healthz', 'port' => 3000])
        ->and($pods)->toHaveCount(1)
        ->and($pods[0])->not->toHaveKey('initContainers')
        ->and($manifests)->toContain('${requires.database.credentials_secret}');
});

it('migrates a NestJS app with Prisma when the repo has a Prisma schema', function (): void {
    $folder = TemporaryDirectory::make()->deleteWhenDestroyed();
    file_put_contents($folder->path('repo.json'), json_encode([
        'name' => 'acme/guest-book',
        'framework' => 'nestjs',
        'files' => ['.larakube.json' => json_encode(appPackageBlueprint(['framework' => 'nestjs']), JSON_THROW_ON_ERROR)],
        'paths' => ['prisma/schema.prisma'],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($folder->path('release.json'), json_encode(['slug' => 'acme-guest-book', 'name' => 'Guest Book', 'description' => 'Visitors sign a guest book.', 'category' => 'tools', 'prefix' => 'guests', 'repository' => 'ghcr.io/acme/guest-book', 'tag' => 'v1.2.0'], JSON_THROW_ON_ERROR));

    Artisan::call('cloud:app:package', ['--repo-file' => $folder->path('repo.json'), '--release-file' => $folder->path('release.json'), '--json' => true]);
    $lines = array_filter(explode("\n", trim(Artisan::output())));
    [, , $pods] = packagedParts(json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR));

    expect($pods[0]['initContainers'][0]['command'][2])->toContain('prisma')->toContain('migrate deploy');
});

it('packages an Astro or Vite site as a web server that reads nothing when it runs', function (string $framework): void {
    $result = runAppPackage(appPackageBlueprint(['framework' => $framework, 'environments' => ['local' => [], 'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book']]]]), framework: $framework, envExample: "PUBLIC_API_URL=https://api.example.com\nVITE_API_URL=https://api.example.com\n");
    [$app, , $pods] = packagedParts($result);
    $web = $pods[0]['containers'][0];

    expect($app)->not->toHaveKeys(['requires', 'secrets', 'wiring', 'backup'])
        ->and($web['env'] ?? [])->toBe([])
        ->and($web['ports'][0]['containerPort'])->toBe(8080)
        ->and($pods)->toHaveCount(1);
})->with(['astro', 'vite']);

it('packages a Docusaurus site as a web server with no settings, database or secrets', function (): void {
    $result = runAppPackage(appPackageBlueprint(['framework' => 'docusaurus', 'environments' => ['local' => [], 'publish' => ['registry' => ['provider' => 'ghcr', 'image' => 'acme/guest-book']]]]), framework: 'docusaurus', envExample: "ALGOLIA_API_KEY=\nSITE_TITLE=Docs\n");
    [$app, , $pods] = packagedParts($result);
    $web = $pods[0]['containers'][0];

    expect($app)->not->toHaveKeys(['requires', 'secrets', 'wiring', 'backup'])
        ->and(array_column($app['components'], 'name'))->toBe(['acme-guest-book'])
        ->and($app['components'][0]['resources'])->toBe(['requests' => ['cpu' => '10m', 'memory' => '16Mi'], 'limits' => ['cpu' => '200m', 'memory' => '128Mi']])
        ->and($web['env'] ?? [])->toBe([])
        ->and($web['ports'][0]['containerPort'])->toBe(8080)
        ->and($web['readinessProbe']['httpGet'])->toBe(['path' => '/', 'port' => 8080])
        ->and($pods)->toHaveCount(1)
        ->and($pods[0])->not->toHaveKey('initContainers');
});
