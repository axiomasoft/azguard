<?php

declare(strict_types=1);

use AzGuard\Filament\Authorization\AzGuardFilamentSurfaceGate;
use AzGuard\Filament\AzGuardFilamentServiceProvider;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Laravel\Registrars\AzGuardFilamentSecurityRegistrar;
use AzGuard\Tests\Fixtures\Filament\RelationManagers\ManagedProductsRelationManager;
use AzGuard\Tests\TestCase;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Packman\Filament\Contracts\FilamentSurfaceGate;
use Packman\Filament\PackmanFilamentServiceProvider;
use Packman\Filament\Security\Authorization\FilamentGate as PackmanFilamentGate;
use Packman\Plugins\Contracts\Contributions\Capabilities;
use Packman\Plugins\Contracts\Registry\PluginInspector;

function azGuardFilamentBeforeCount(Gate $gate): int
{
    $callbacks = (new ReflectionProperty($gate, 'beforeCallbacks'))->getValue($gate);

    return count(array_filter($callbacks, static function (mixed $callback): bool {
        if (! $callback instanceof Closure) {
            return false;
        }
        $method = new ReflectionFunction($callback);

        return $method->getClosureScopeClass()?->getName() === PackmanFilamentGate::class
            && $method->getName() === 'before';
    }));
}

it('keeps a single shared before callback when AzGuard boots without the Packman Filament provider', function (): void {
    $app = Mockery::mock(Application::class);
    $gate = new Illuminate\Auth\Access\Gate(app(), static fn () => null);
    $app->shouldReceive('getProviders')->with(PackmanFilamentServiceProvider::class)->andReturn([]);
    $app->shouldReceive('make')->with(Dispatcher::class)->andReturn(new Illuminate\Events\Dispatcher(app()));
    $app->shouldReceive('make')->with(Gate::class)->andReturn($gate);
    $app->shouldReceive('bound')->with('livewire')->andReturn(false);
    $app->shouldReceive('afterResolving')->with('livewire', Mockery::type(Closure::class));
    $app->shouldReceive('booted')->andReturnUsing(static fn (Closure $callback) => $callback());

    $registrar = new AzGuardFilamentSecurityRegistrar;
    $registrar->boot($app);
    $registrar->boot($app);

    expect(azGuardFilamentBeforeCount($gate))->toBe(1);
});

it('keeps the AzGuard surface gate in both discovery orders after compiling all five plugins', function (bool $packmanFirst): void {
    $original = app();
    $case = new class('filament-provider-order') extends TestCase
    {
        public bool $packmanFirst;

        protected function getPackageProviders($app): array
        {
            $providers = parent::getPackageProviders($app);

            return $this->packmanFirst
                ? [PackmanFilamentServiceProvider::class, ...$providers]
                : [...$providers, PackmanFilamentServiceProvider::class];
        }
    };
    $case->packmanFirst = $packmanFirst;

    try {
        $app = $case->createApplication();
        $plugins = array_column($app->make(PluginInspector::class)->describe(), 'id');

        expect(azGuardFilamentBeforeCount($app->make(Gate::class)))->toBe(1);
        expect($plugins)->toHaveCount(5)->toContain(
            'axiomasoft.azguard', 'axiomasoft.azguard-scopes', 'axiomasoft.azguard-audit',
            'axiomasoft.azguard-filament', 'axiomasoft.azguard-devtools',
        )->and($app->getProvider(AzGuardFilamentServiceProvider::class))->not->toBeNull()
            ->and($app->getProvider(PackmanFilamentServiceProvider::class))->not->toBeNull()
            ->and($app->make(FilamentSurfaceGate::class))->toBeInstanceOf(AzGuardFilamentSurfaceGate::class)
            ->and($app->make(Capabilities::class)->require(FilamentSurfaceGate::class))->toBeInstanceOf(AzGuardFilamentSurfaceGate::class);

        // Also cover a late registration after the singleton and plugin graph have already resolved.
        $gate = $app->make(FilamentSurfaceGate::class);
        $app->register(PackmanFilamentServiceProvider::class, force: true);
        $plugin = $app->make(AzGuardPlugin::class);
        $unenforced = $app->make(AzGuardPlugin::class)->enforce(false);
        expect($app->make(FilamentSurfaceGate::class))->toBe($gate)
            ->and($gate->resolveRelationAbility(ManagedProductsRelationManager::class, $plugin))->toBe('manage_products')
            ->and($gate->canExport($plugin))->toBeFalse()
            ->and($gate->canExport($unenforced))->toBeTrue();
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($original);
        Container::setInstance($original);
    }
})->with(['Packman first' => true, 'Packman last' => false]);
