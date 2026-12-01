<?php

declare(strict_types=1);

namespace AzGuard;

use AzGuard\Contracts\Authorization\AfterHook;
use AzGuard\Contracts\Authorization\BeforeHook;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Contracts\CacheKeySaltProvider;
use AzGuard\Contracts\Catalog\PermissionCatalog;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Contracts\Storage\TransactionContextInitializer;
use AzGuard\Exceptions\Definitions\PanelNotResolvedException;
use AzGuard\Laravel\Internal\Console\Commands\CatalogCacheCommand;
use AzGuard\Laravel\Internal\Console\Commands\CatalogClearCommand;
use AzGuard\Laravel\Internal\Console\Commands\CatalogListCommand;
use AzGuard\Laravel\Internal\Console\Commands\DoctorCommand;
use AzGuard\Laravel\Internal\Console\Commands\ExplainCommand;
use AzGuard\Laravel\Internal\Console\Commands\GrantsListCommand;
use AzGuard\Laravel\Internal\Console\Commands\GrantsPruneCommand;
use AzGuard\Laravel\Internal\Console\Commands\PanelsListCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsCreateCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsDeleteCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsGrantCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsRevokeCommand;
use AzGuard\Laravel\Internal\Console\Commands\PermissionsShowCommand;
use AzGuard\Laravel\Internal\Console\Commands\RolesGrantCommand;
use AzGuard\Laravel\Internal\Console\Commands\RolesListCommand;
use AzGuard\Laravel\Internal\Console\Commands\RolesRenameKeyCommand;
use AzGuard\Laravel\Internal\Console\Commands\RolesRevokeCommand;
use AzGuard\Laravel\Internal\Console\Commands\SourcesListCommand;
use AzGuard\Laravel\Internal\Console\Commands\StateResetCommand;
use AzGuard\Laravel\Internal\Console\Commands\StorageMigrationCommand;
use AzGuard\Laravel\Registrars\AzGuardConfigurationRegistrar;
use AzGuard\Laravel\Registrars\AzGuardExtensionRegistrar;
use AzGuard\Laravel\Registrars\AzGuardLaravelRegistrar;
use AzGuard\Laravel\Registrars\AzGuardRuntimeRegistrar;
use AzGuard\Panels\Internal\CurrentPanel;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Schema\AzGuardSchemaSets;
use AzGuard\Storage\NullTransactionContextInitializer;
use Closure;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Api;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Schema\Enums\SchemaScope;

#[Api(since: '1.0')]
final class AzGuardServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        AzGuardConfigurationRegistrar::class,
        AzGuardRuntimeRegistrar::class,
        AzGuardStorageRegistrar::class,
        AzGuardExtensionRegistrar::class,
        AzGuardLaravelRegistrar::class,
    ];

    public function register(): void
    {
        $preboundSalt = $this->captureSingleHostBinding(CacheKeySaltProvider::class);

        $this->registerPackageRegistrars();

        $this->restoreSingleHostBinding(CacheKeySaltProvider::class, $preboundSalt);

        $this->app->singletonIf(TransactionContextInitializer::class, NullTransactionContextInitializer::class);

        $this->app->bindIf(PermissionCatalog::class, static function (Application $app): PermissionCatalog {
            $registry = $app->make(PanelRegistry::class);
            $current = $app->make(CurrentPanel::class)->get();

            if ($current !== null) {
                return $registry->catalog($current->id());
            }

            $panels = $registry->all();

            foreach ($panels as $panel) {
                if ($panel->isDefault()) {
                    return $registry->catalog($panel->id());
                }
            }

            if (count($panels) === 1) {
                $only = reset($panels);

                return $registry->catalog($only->id());
            }

            throw new PanelNotResolvedException('No current panel and no default panel: nothing tells which permission catalog to resolve.');
        });
    }

    public function boot(): void
    {
        if ($this->app->make(PluginInspector::class)->facetsOf('axiomasoft.azguard') === null) {
            $this->app->make(PanelRegistry::class)->freeze(enabled: false);

            return;
        }

        $this->registerTaggedPanelExtensions();
        $this->bootPackageRegistrars();

        // S21: Never auto-load vendor migrations by default in host applications.
        if (config('packman.schema.auto_load_migrations', false) === true) {
            foreach ($this->app->make(AzGuardSchemaSets::class)->sets() as $set) {
                if ($set->scope === SchemaScope::Central) {
                    $this->loadMigrationsFrom($set->path);
                }
            }
        }
        $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'azguard-migrations');
        $this->publishes([__DIR__.'/../config/azguard.php' => config_path('azguard.php')], 'azguard-config');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'azguard');
        $this->optimizes(optimize: 'azguard:catalog:cache', clear: 'azguard:catalog:clear', key: 'azguard');

        if ($this->app->runningInConsole()) {
            $this->app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
                $event->artisan->resolveCommands([
                    CatalogCacheCommand::class, CatalogClearCommand::class, StorageMigrationCommand::class, ExplainCommand::class,
                    DoctorCommand::class, PanelsListCommand::class, SourcesListCommand::class, CatalogListCommand::class,
                    RolesListCommand::class, GrantsListCommand::class, PermissionsShowCommand::class, RolesGrantCommand::class,
                    RolesRevokeCommand::class, PermissionsGrantCommand::class, PermissionsRevokeCommand::class,
                    PermissionsCreateCommand::class, PermissionsDeleteCommand::class, RolesRenameKeyCommand::class,
                    GrantsPruneCommand::class, StateResetCommand::class,
                ]);
            });
        }
    }

    private function registerTaggedPanelExtensions(): void
    {
        $this->app->make(PanelRegistry::class)->configureAll(function (PanelBuilder $builder): void {
            $sources = [];

            foreach ([ProvidesPermissions::class, DynamicRoleSource::class] as $sourceTag) {
                foreach ($this->app->tagged($sourceTag) as $source) {
                    if ($source instanceof Source) {
                        $sources[$source->id()] = $source;
                    }
                }
            }

            if ($sources !== []) {
                $builder->permissions(array_values($sources));
            }

            $beforeHooks = [];

            foreach ($this->app->tagged(BeforeHook::class) as $hook) {
                if ($hook instanceof BeforeHook) {
                    $beforeHooks[] = $hook;
                }
            }

            if ($beforeHooks !== []) {
                $builder->before($beforeHooks);
            }

            $afterHooks = [];

            foreach ($this->app->tagged(AfterHook::class) as $hook) {
                if ($hook instanceof AfterHook) {
                    $afterHooks[] = $hook;
                }
            }

            if ($afterHooks !== []) {
                $builder->after($afterHooks);
            }

            $restrictions = [];

            foreach ([Restriction::class, FiltersAccessQueries::class] as $tag) {
                foreach ($this->app->tagged($tag) as $item) {
                    if ($item instanceof Restriction) {
                        $restrictions[$item->key()] = $item;
                    }
                }
            }

            if ($restrictions !== []) {
                $builder->restrictions(array_values($restrictions));
            }

            $conditions = [];

            foreach ([GrantCondition::class, FiltersAccessQueries::class] as $tag) {
                foreach ($this->app->tagged($tag) as $item) {
                    if ($item instanceof GrantCondition && ! in_array($item, $conditions, true)) {
                        $conditions[] = $item;
                    }
                }
            }

            if ($conditions !== []) {
                $builder->grantConditions($conditions);
            }
        });
    }

    /**
     * @param  class-string  $contract
     * @return array<string, mixed>|null
     */
    private function captureSingleHostBinding(string $contract): ?array
    {
        $bindings = $this->app->getBindings();
        $hasInstance = Closure::bind(
            fn (string $abstract): bool => array_key_exists($abstract, $this->instances),
            $this->app,
            LaravelContainer::class,
        );
        $readInstance = Closure::bind(
            fn (string $abstract): mixed => $this->instances[$abstract] ?? null,
            $this->app,
            LaravelContainer::class,
        );
        $isScoped = Closure::bind(
            fn (string $abstract): bool => ($this->bindings[$abstract]['shared'] ?? false) === true
                && in_array($abstract, $this->scopedInstances, true),
            $this->app,
            LaravelContainer::class,
        );

        if ($this->app->isAlias($contract)) {
            return [
                'kind' => 'alias',
                'aliasTarget' => $this->app->getAlias($contract),
            ];
        }

        if (isset($bindings[$contract])) {
            $cached = $hasInstance($contract);

            return [
                'kind' => 'binding',
                'concrete' => $bindings[$contract]['concrete'],
                'shared' => $bindings[$contract]['shared'],
                'scoped' => $isScoped($contract),
                'hasCachedInstance' => $cached,
                'cachedInstance' => $cached ? $readInstance($contract) : null,
            ];
        }

        if ($hasInstance($contract)) {
            return [
                'kind' => 'instance',
                'instance' => $readInstance($contract),
            ];
        }

        return null;
    }

    /**
     * @param  class-string  $contract
     * @param  array<string, mixed>|null  $entry
     */
    private function restoreSingleHostBinding(string $contract, ?array $entry): void
    {
        if ($entry === null) {
            return;
        }

        $removeFromScopedInstances = Closure::bind(
            function (string $abstract): void {
                $this->scopedInstances = array_values(array_filter(
                    $this->scopedInstances,
                    static fn (mixed $item): bool => $item !== $abstract,
                ));
            },
            $this->app,
            LaravelContainer::class,
        );
        $clearVendorBindingState = Closure::bind(
            function (string $abstract): void {
                unset($this->bindings[$abstract], $this->instances[$abstract]);
                $this->scopedInstances = array_values(array_filter(
                    $this->scopedInstances,
                    static fn (mixed $item): bool => $item !== $abstract,
                ));
            },
            $this->app,
            LaravelContainer::class,
        );

        $kind = $entry['kind'] ?? null;

        if ($kind === 'binding' && ($entry['concrete'] ?? null) instanceof Closure) {
            if (($entry['scoped'] ?? false) === true) {
                $this->app->scoped($contract, $entry['concrete']);
            } else {
                $this->app->bind($contract, $entry['concrete'], ($entry['shared'] ?? false) === true);
                $removeFromScopedInstances($contract);
            }

            if (($entry['hasCachedInstance'] ?? false) === true) {
                Closure::bind(
                    function (string $abstract, mixed $value): void {
                        $this->instances[$abstract] = $value;
                    },
                    $this->app,
                    LaravelContainer::class,
                )($contract, $entry['cachedInstance'] ?? null);
            }
        } elseif ($kind === 'instance') {
            $clearVendorBindingState($contract);
            $this->app->instance($contract, $entry['instance'] ?? null);
        } elseif ($kind === 'alias' && is_string($entry['aliasTarget'] ?? null)) {
            $clearVendorBindingState($contract);
            $this->app->alias($entry['aliasTarget'], $contract);
        }
    }
}
