<?php

declare(strict_types=1);

namespace Warrant;

use BadMethodCallException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Warrant\DSL\Imports\IImportMiddleware;
use Warrant\DSL\Imports\ImportResolver;
use Warrant\DSL\Imports\IndexFileImporter;
use Warrant\Gate\WarrantGateBridge;
use Warrant\Middleware\WarrantMiddleware;
use Warrant\Registry\SchemaRegistry;
use Warrant\Rules\IRuleProvider;

final class WarrantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/warrant.php', 'warrant');

        $this->app->singleton(WarrantManager::class, fn (Application $app): WarrantManager => new WarrantManager(
            new SchemaRegistry(
                (array) $app['config']->get('warrant.schemas', []),
                array_values((array) $app['config']->get('warrant.global', [])),
            ),
            $app->make(ImportResolver::class),
        ));

        $this->app->singleton(ImportResolver::class, fn (Application $app): ImportResolver => new ImportResolver(
            (string) $app['config']->get('warrant.imports.base_path', $app->basePath()),
            (array) $app['config']->get('warrant.imports.aliases', []),
            $app->make((string) $app['config']->get('warrant.imports.directory_importer', IndexFileImporter::class)),
            array_values(array_map(
                static fn (string $middleware): IImportMiddleware => $app->make($middleware),
                (array) $app['config']->get('warrant.imports.middleware', []),
            )),
        ));

        /* The global rule provider is optional: left unset, a guard's rules are
           its schema's own rules() alone. */
        $providerClass = $this->app['config']->get('warrant.rule_provider');

        if ($providerClass !== null) {
            $this->app->bind(IRuleProvider::class, $providerClass);
        }
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('warrant', WarrantMiddleware::class);

        /* Reachability guards. Mode and match mode live in the alias, so the
           route string after the colon is only the schema key and abilities —
           an ability may safely be named "any" or "all". */
        $router->aliasMiddleware('warrant.could-ever', Middleware\CouldEverMiddleware::class);
        $router->aliasMiddleware('warrant.could-ever.any', Middleware\CouldEverAnyMiddleware::class);
        $router->aliasMiddleware('warrant.always', Middleware\AlwaysMiddleware::class);
        $router->aliasMiddleware('warrant.always.any', Middleware\AlwaysAnyMiddleware::class);
        $router->aliasMiddleware('warrant.never', Middleware\NeverMiddleware::class);
        $router->aliasMiddleware('warrant.never.any', Middleware\NeverAnyMiddleware::class);

        /* Resolve Warrant abilities through Laravel's Gate. Registered lazily so
           the config toggle is read once the Gate (and container config) exist. */
        $this->callAfterResolving(Gate::class, function (Gate $gate) {
            if ((bool) $this->app['config']->get('warrant.register_gate', true)) {
                (new WarrantGateBridge($this->app->make(WarrantManager::class)))->register($gate);
            }
        });

        $this->flushGuardsBetweenRequests();
        $this->macroQualifyColumnOntoTheBuilder();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/warrant.php' => $this->app->configPath('warrant.php'),
            ], 'warrant-config');

            $this->commands([Console\FormatRuleTextCommand::class]);
        }
    }

    /**
     * Reach {@see HasWarrantSchema::warrantQualifyColumn()} from the builder as
     * well as the model, since a scope holds both and either spelling is a fair
     * guess:
     *
     *     $query->warrantQualifyColumn('id')   // === $this->warrantQualifyColumn('id')
     *
     * Laravel sets the precedent — `Builder::qualifyColumn()` is a proxy to the
     * model's — and without the pair, the builder spelling fails at run time with
     * nothing to suggest the one that works.
     *
     * The macro is global, so it answers for models that have no schema too. That
     * case is a mistake rather than a question, and says so.
     */
    private function macroQualifyColumnOntoTheBuilder(): void
    {
        EloquentBuilder::macro('warrantQualifyColumn', function (?string $column = null): string {
            /** @var EloquentBuilder $this */
            $model = $this->getModel();

            if (! method_exists($model, 'warrantQualifyColumn')) {
                throw new BadMethodCallException(sprintf(
                    'Model [%s] does not use [%s], so it has no row for Warrant to qualify [%s] with.',
                    $model::class,
                    HasWarrantSchema::class,
                    $column ?? $model->getKeyName(),
                ));
            }

            return $model->warrantQualifyColumn($column);
        });
    }

    /**
     * Drop Warrant's memoized rule sets at every long-lived-process boundary.
     *
     * The manager memoizes the rule set it resolved per (schema, user). Under
     * PHP-FPM that memo dies with the request; under Octane or
     * a queue worker the container is reused, so without this a worker would keep
     * answering from rules resolved for an earlier request — long after a role
     * change should have taken effect.
     *
     * The Octane events are named by class constant even though Warrant does not
     * depend on Octane: `::class` on a fully-qualified name is resolved at compile
     * time and never autoloads, so naming an absent class is safe — it yields the
     * string the dispatcher matches on, and no listener ever fires. The manager is
     * flushed only if something actually resolved it.
     */
    private function flushGuardsBetweenRequests(): void
    {
        $events = [
            \Laravel\Octane\Events\RequestTerminated::class,
            \Laravel\Octane\Events\TaskTerminated::class,
            \Illuminate\Queue\Events\JobProcessed::class,
            \Illuminate\Queue\Events\JobFailed::class,
        ];

        foreach ($events as $event) {
            $this->app['events']->listen($event, function (): void {
                if ($this->app->resolved(WarrantManager::class)) {
                    $this->app->make(WarrantManager::class)->flush();
                }
            });
        }
    }
}
