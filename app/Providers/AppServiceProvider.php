<?php

namespace App\Providers;

use App\Listeners\RefusePublishEnvironment;
use App\Services\CliTools\ToolPaths;
use App\Services\TemplateStore;
use App\Support\Templates\TemplateViewFinder;
use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Phar;
use Spatie\LaravelData\LaravelDataServiceProvider;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Note: the dev TLD is deliberately NOT View::share()'d. A CLI is a
        // long-lived process and `config:tld` mutates the global TLD then chains
        // `larakube up` in the SAME process, so a boot-time snapshot would render
        // stale (the old TLD) during that reapply. Templates that need the TLD are
        // passed it explicitly, resolved fresh from GlobalConfigData::load() at the
        // point of use (see ManagesCompanions::deployCompanion(), the
        // SharedClusterService reconcile, etc.).

        // Every k8s template may call $volumeSize('claim', '5Gi', $growth) to size
        // a PVC. A command that resolves it against the live cluster passes its
        // own resolver (InteractsWithVolumeSizing); this default stands in for
        // every other render — tests, a tool whose :init has not been wired yet —
        // and simply returns the template's own default. Without it a template
        // and its command would have to change in lockstep or the render fatals.
        View::composer('k8s.*', function ($view): void {
            if (! array_key_exists('volumeSize', $view->getData())) {
                $view->with('volumeSize', fn (string $claim, string $default, bool $growth = false): string => $default);
            }
        });

        Event::listen(CommandStarting::class, RefusePublishEnvironment::class);

        try {
            $this->app->make(TemplateStore::class)->activate();
        } catch (Throwable) {
            // A broken lock must never break unrelated commands.
        }

        // Ensure view cache directory exists
        $viewCachePath = config('view.compiled');
        if ($viewCachePath && ! is_dir($viewCachePath)) {
            @mkdir($viewCachePath, 0755, true);
        }

        // The PHAR compiled-view dir is namespaced per build (see config/view.php).
        // Sweep stale sibling caches from previous builds so /tmp doesn't grow.
        if (Phar::running() !== '' && is_string($viewCachePath) && str_contains($viewCachePath, 'larakube-views-')) {
            foreach (glob(dirname($viewCachePath).'/larakube-views-*') ?: [] as $stale) {
                if ($stale !== $viewCachePath && is_dir($stale)) {
                    array_map('unlink', glob("$stale/*") ?: []);
                    @rmdir($stale);
                }
            }
        }

        // Record this CLI's own location and version in ~/.larakube/tools.json
        // (a stat and a no-op write when unchanged), so LaraKube Desktop can
        // show it without starting `larakube --version`. Only a built binary:
        // the dev `./larakube` script is not what Desktop runs.
        $self = Phar::running(false);
        if ($self !== '' && is_file($self)) {
            rescue(fn () => $this->app->make(ToolPaths::class)->remember('larakube', $self, trim(config('app.name').' '.config('app.version'))), report: false);
        }

        // Hide/Remove commands from binary for clean DX
        if (Phar::running() !== '') {
            Artisan::starting(function ($artisan): void {
                $toHide = [
                    // AI Boilerplate
                    'make:agent',
                    'make:agent-middleware',
                    'make:tool',

                    // Laravel Generators
                    'make:command',
                    'make:factory',
                    'make:model',
                    'make:test',

                    // Spatie Data
                    'make:data',
                    'data:cache-structures',
                ];

                foreach ($toHide as $name) {
                    $artisan->add(new class($name) extends SymfonyCommand
                    {
                        public function __construct(string $name)
                        {
                            parent::__construct($name);
                            $this->setHidden(true);
                        }

                        protected function execute(InputInterface $input, OutputInterface $output): int
                        {
                            $output->writeln('This command is disabled in the binary.');

                            return 0;
                        }
                    });
                }
            });
        }
    }

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->register(LaravelDataServiceProvider::class);
        $this->app->singleton(\App\Services\RuntimeContext::class);
        $this->app->singleton(ToolPaths::class);
        $this->app->singleton(TemplateStore::class);
        $this->app->extend('view.finder', fn ($finder, $app) => new TemplateViewFinder($app['files'], $finder->getPaths(), $finder->getExtensions()));

        // Bound (not hardcoded `new LoopbackHttpServer`) specifically so OAuth
        // connect-flow commands/tests can swap in FakeLoopbackHttpServer — a
        // real bound socket + browser redirect isn't something Process::fake()/
        // Http::fake() can stand in for. See cli/plans/active/oauth-provider-connect.md.
        $this->app->bind(\App\Services\Cloud\LoopbackHttpServerInterface::class, \App\Services\Cloud\LoopbackHttpServer::class);
    }
}
