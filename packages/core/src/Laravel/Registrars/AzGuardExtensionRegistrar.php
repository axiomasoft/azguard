<?php

declare(strict_types=1);

namespace AzGuard\Laravel\Registrars;

use AzGuard\Contracts\Authorization\AfterHook;
use AzGuard\Contracts\Authorization\BeforeHook;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Extensions\AzGuardCorePlugin;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Panels\Contracts\Registry\PanelRegistry as PackmanPanelRegistry;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;

#[Internal('Packman extension, schema, diagnostics, and panel facets registrar.')]
final class AzGuardExtensionRegistrar implements PackageRegistrar
{
    public function register(Application $app): void
    {
        $app->register(PluginsServiceProvider::class);
        $app->register(SchemaServiceProvider::class);

        if (! $app->bound(PackmanPanelRegistry::class)) {
            $app->register(PanelsServiceProvider::class);
        }

        if (! $app->resolved(PluginInspector::class)) {
            ExtensionRegistrar::builtInFor($app, AzGuardCorePlugin::class);
        }
    }

    public function boot(Application $app): void
    {
        $this->registerTaggedPanelExtensions($app);

        $app->booted(static function () use ($app): void {
            $app->make(PanelRegistry::class)->freeze();
        });
    }

    private function registerTaggedPanelExtensions(Application $app): void
    {
        $app->make(PanelRegistry::class)->configureAll(static function (PanelBuilder $builder) use ($app): void {
            $sources = [];

            foreach ([ProvidesPermissions::class, DynamicRoleSource::class] as $sourceTag) {
                foreach ($app->tagged($sourceTag) as $source) {
                    if ($source instanceof Source) {
                        $sources[$source->id()] = $source;
                    }
                }
            }

            if ($sources !== []) {
                $builder->permissions(array_values($sources));
            }

            $beforeHooks = [];

            foreach ($app->tagged(BeforeHook::class) as $hook) {
                if ($hook instanceof BeforeHook) {
                    $beforeHooks[] = $hook;
                }
            }

            if ($beforeHooks !== []) {
                $builder->before($beforeHooks);
            }

            $afterHooks = [];

            foreach ($app->tagged(AfterHook::class) as $hook) {
                if ($hook instanceof AfterHook) {
                    $afterHooks[] = $hook;
                }
            }

            if ($afterHooks !== []) {
                $builder->after($afterHooks);
            }

            $restrictions = [];

            foreach ([Restriction::class, FiltersAccessQueries::class] as $tag) {
                foreach ($app->tagged($tag) as $item) {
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
                foreach ($app->tagged($tag) as $item) {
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
}
