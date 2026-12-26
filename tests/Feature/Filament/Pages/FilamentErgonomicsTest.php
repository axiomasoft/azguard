<?php

declare(strict_types=1);

use AzGuard\Exceptions\Identity\InvalidIdentityException;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\FilamentDefinitions;
use AzGuard\Filament\Pages\DoctorPage;
use AzGuard\Filament\Pages\PanelsPage;
use AzGuard\Filament\Resources\PermissionGrantResource;
use AzGuard\Filament\Resources\PermissionResource;
use AzGuard\Filament\Resources\RoleGrantResource;
use AzGuard\Filament\Resources\RoleResource;
use AzGuard\Filament\Sources\FilamentSource;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Tests\Fixtures\Filament\Pages\ReportsPage;
use AzGuard\Tests\Fixtures\Filament\Widgets\OrderCountWidget;
use AzGuard\Tests\Fixtures\Panels\User;
use Filament\Facades\Filament;
use Filament\Panel as FilamentPanel;
use Filament\PanelRegistry as FilamentPanelRegistry;

it('attaches multiple FilamentSource instances to one AzGuard panel via custom source ids while keeping default filament id', function (): void {
    expect(FilamentSource::make('alpha')->id())->toBe('filament')
        ->and(FilamentSource::make('beta', 'filament-beta')->id())->toBe('filament-beta')
        ->and(FilamentSource::make('gamma')->withId('filament-gamma')->id())->toBe('filament-gamma');

    expect(static fn () => FilamentSource::make('bad', 'INVALID ID'))->toThrow(InvalidIdentityException::class);

    $alpha = FilamentPanel::make()
        ->id('alpha')
        ->path('alpha')
        ->pages([ReportsPage::class])
        ->plugin(
            AzGuardPlugin::make()
                ->guardPanel('shared-guard')
                ->definitions(FilamentDefinitions::Resources)
                ->enforce(false)
                ->resources(roles: false, roleGrants: false, permissionGrants: false, permissions: false, panels: false, doctor: false),
        );

    $beta = FilamentPanel::make()
        ->id('beta')
        ->path('beta')
        ->widgets([OrderCountWidget::class])
        ->plugin(
            AzGuardPlugin::make()
                ->guardPanel('shared-guard')
                ->definitions(FilamentDefinitions::Resources)
                ->enforce(false)
                ->resources(roles: false, roleGrants: false, permissionGrants: false, permissions: false, panels: false, doctor: false),
        );

    $filamentRegistry = app(FilamentPanelRegistry::class);
    $filamentRegistry->register($alpha);
    $filamentRegistry->register($beta);

    $provider = new class(app()) extends PanelProvider
    {
        public static function getId(): string
        {
            return 'shared-guard';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel
                ->for(User::class)
                ->permissions([
                    FilamentSource::make('alpha'),
                    FilamentSource::make('beta')->withId('filament-beta'),
                ]);
        }
    };

    $registry = new PanelRegistry(app());
    $registry->register($provider::class);
    $registry->freeze();

    $compiled = $registry->get('shared-guard');
    $catalog = $registry->catalog('shared-guard');
    $sourceIds = array_map(static fn ($source): string => $source->id, $compiled->sources());

    expect($sourceIds)->toContain('filament', 'filament-beta')
        ->and($catalog->has('pages.reports'))->toBeTrue()
        ->and($catalog->has('widgets.order-count'))->toBeTrue();
});

it('customizes navigationGroup() and navigationSort() across all built-in Filament resources and pages with safe fallback', function (): void {
    // Fallback when no Filament panel with AzGuardPlugin is active
    expect(RoleResource::getNavigationGroup())->toBe('AzGuard')
        ->and(RoleResource::getNavigationSort())->toBeNull()
        ->and(PanelsPage::getNavigationGroup())->toBe('AzGuard')
        ->and(DoctorPage::getNavigationSort())->toBeNull();

    $plugin = AzGuardPlugin::make()
        ->guardPanel('admin')
        ->navigationGroup('Access Control')
        ->navigationSort(100);

    $filamentPanel = FilamentPanel::make()
        ->id('nav-custom')
        ->path('nav-custom')
        ->plugin($plugin);

    app(FilamentPanelRegistry::class)->register($filamentPanel);
    Filament::setCurrentPanel($filamentPanel);

    expect(RoleResource::getNavigationGroup())->toBe('Access Control')
        ->and(RoleGrantResource::getNavigationGroup())->toBe('Access Control')
        ->and(PermissionGrantResource::getNavigationGroup())->toBe('Access Control')
        ->and(PermissionResource::getNavigationGroup())->toBe('Access Control')
        ->and(PanelsPage::getNavigationGroup())->toBe('Access Control')
        ->and(DoctorPage::getNavigationGroup())->toBe('Access Control')
        ->and(RoleResource::getNavigationSort())->toBe(100)
        ->and(RoleGrantResource::getNavigationSort())->toBe(101)
        ->and(PermissionGrantResource::getNavigationSort())->toBe(102)
        ->and(PermissionResource::getNavigationSort())->toBe(103)
        ->and(PanelsPage::getNavigationSort())->toBe(104)
        ->and(DoctorPage::getNavigationSort())->toBe(105);

    // Null group renders ungrouped at top level
    $plugin->navigationGroup(null)->navigationSort(null);

    expect(RoleResource::getNavigationGroup())->toBeNull()
        ->and(DoctorPage::getNavigationGroup())->toBeNull()
        ->and(RoleResource::getNavigationSort())->toBeNull()
        ->and(DoctorPage::getNavigationSort())->toBeNull();
});
