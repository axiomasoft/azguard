<?php

declare(strict_types=1);

use AzGuard\AzGuard as AzGuardEntry;
use AzGuard\Exceptions\Definitions\RegistryFrozenException;
use AzGuard\Facades\AzGuard;
use AzGuard\Panels\Internal\CurrentPanel;
use AzGuard\Panels\Internal\PanelRecipe;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Tests\Fixtures\Modules\AdjustsPanels;
use AzGuard\Tests\Fixtures\Panels\AdminPanel;
use AzGuard\Tests\Fixtures\Panels\BootsPanels;
use AzGuard\Tests\Fixtures\Panels\CabinetPanel;
use AzGuard\Tests\Fixtures\Panels\FixturePanel;
use Illuminate\Contracts\Foundation\Application;

uses(BootsPanels::class);

beforeEach(function (): void {
    FixturePanel::reset();
});

it('binds one manager as azguard that keeps only the application container and resolves the facade to it', function (): void {
    $manager = app(AzGuardEntry::class);

    expect($manager)->toBe(app('azguard'))
        ->and(AzGuard::getFacadeRoot())->toBe($manager)
        ->and(array_map(
            static fn (ReflectionProperty $property): string => $property->getName(),
            (new ReflectionClass(AzGuardEntry::class))->getProperties(),
        ))->toBe(['app'])
        ->and((new ReflectionProperty(AzGuardEntry::class, 'app'))->getType()?->getName())->toBe(Application::class);
});

it('declares the panel, check, scope and actor methods and the source factory', function (): void {
    $doc = (new ReflectionClass(AzGuard::class))->getDocComment();

    expect($doc)->toBeString()
        ->and(preg_match_all('/@method static /', (string) $doc))->toBe(16)
        ->and($doc)->toContain('registerPanel(')
        ->and($doc)->toContain('replacePanel(')
        ->and($doc)->toContain('configurePanel(')
        ->and($doc)->toContain('configurePanels(')
        ->and($doc)->toContain('panels()')
        ->and($doc)->toContain('currentPanel()')
        ->and($doc)->toContain('sources()')
        ->and($doc)->toContain('panel(string $id)')
        ->and($doc)->toContain('check(')
        ->and($doc)->toContain('authorize(')
        ->and($doc)->toContain('withinScope(')
        ->and($doc)->toContain('currentScope()')
        ->and($doc)->toContain('actingAs(')
        ->and($doc)->toContain('fake()')
        ->and($doc)->toContain('storage(string $id = \'default\')')
        ->and($doc)->toContain('storages()');
});

it('reads the panels and the current panel without choosing one', function (): void {
    AdminPanel::describe(static fn (PanelBuilder $panel): PanelBuilder => $panel->label('Back office'));
    $this->bootPanels(['providers' => [AdminPanel::class]]);

    $registry = app(PanelRegistry::class);

    expect(AzGuard::panels())->toBe($registry->all())
        ->and(AzGuard::currentPanel())->toBeNull();

    app(CurrentPanel::class)->set($registry->get('admin'));

    expect(AzGuard::currentPanel())->toBe($registry->get('admin'))
        ->and(AzGuard::currentPanel()?->id())->toBe('admin');
});

it('records configurePanel as the provider and configurePanels as configure', function (): void {
    $this->bootPanels(['providers' => [AdminPanel::class]], [AdjustsPanels::class]);

    $recipe = app(PanelRegistry::class)->recipe('admin');

    expect($recipe->layered(PanelRecipe::LABEL)[0]['origin']['kind'])->toBe(PanelRecipe::PROVIDER)
        ->and($recipe->layered(PanelRecipe::LABEL)[0]['value'])->toBe('Module label')
        ->and($recipe->layered(PanelRecipe::DESCRIPTION)[0]['origin']['kind'])->toBe(PanelRecipe::CONFIGURE)
        ->and(app(PanelRegistry::class)->get('admin')->label())->toBe('Module label');
});

it('refuses facade calls once the registry is frozen', function (Closure $call): void {
    $this->bootPanels(['providers' => [AdminPanel::class]]);

    expect($call)->toThrow(RegistryFrozenException::class, 'frozen');
})->with([
    'registerPanel' => [fn () => AzGuard::registerPanel(CabinetPanel::class)],
    'replacePanel' => [fn () => AzGuard::replacePanel(CabinetPanel::class)],
    'configurePanel' => [fn () => AzGuard::configurePanel('admin', static fn () => null)],
    'configurePanels' => [fn () => AzGuard::configurePanels(static fn () => null)],
]);
