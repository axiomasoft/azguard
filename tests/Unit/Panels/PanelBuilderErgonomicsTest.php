<?php

declare(strict_types=1);

use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Facades\AzGuard;
use AzGuard\Panels\Internal\PanelCompiler;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Panels\PanelSettings;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use AzGuard\Plugins\PluginContext;
use AzGuard\Tests\Fixtures\Panels\User;

it('supports traceDecisions(), withoutCache(), requireRouteChecks(bool), and Panel description()/presentation()', function (): void {
    $registry = new PanelRegistry(
        app(),
        new PanelCompiler(static fn (): array => [
            PanelSettings::CACHE_STORE => 'redis',
            PanelSettings::CACHE_TTL => 120,
            PanelSettings::TRACE_DECISIONS => false,
        ]),
    );

    $strictPlugin = new class implements Plugin
    {
        public function id(): string
        {
            return 'acme/strict-routes';
        }

        public function register(PanelBuilder $panel, PluginContext $context): void
        {
            $panel->requireRouteChecks()
                ->presentation(['icon' => 'shield', 'group' => 'Security']);
        }
    };

    $provider = new class(app()) extends PanelProvider
    {
        public static ?Plugin $plugin = null;

        public static function getId(): string
        {
            return 'ergo';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel
                ->for(User::class)
                ->label('Ergonomics')
                ->description('Panel description text')
                ->presentation(['icon' => 'lock'])
                ->plugins(self::$plugin !== null ? [self::$plugin] : [])
                ->traceDecisions()
                ->withoutCache()
                ->requireRouteChecks(false);
        }
    };
    $provider::$plugin = $strictPlugin;

    $registry->register($provider::class);
    $registry->freeze();
    $panel = $registry->get('ergo');

    expect($panel->description())->toBe('Panel description text')
        ->and($panel->presentation())->toBe(['icon' => 'lock', 'group' => 'Security'])
        ->and($panel->settings()->traceDecisions())->toBeTrue()
        ->and($panel->settings()->origin(PanelSettings::TRACE_DECISIONS))->toBe('provider')
        ->and($panel->settings()->cacheStore())->toBeNull()
        ->and($panel->settings()->origin(PanelSettings::CACHE_STORE))->toBe('provider')
        ->and($panel->requiresRouteChecks())->toBeFalse();
});

it('allows two plugins to set reads() and stateRefresh() independently without PluginConflictException', function (): void {
    $readsPlugin = new class implements Plugin
    {
        public function id(): string
        {
            return 'acme/reads-only';
        }

        public function register(PanelBuilder $panel, PluginContext $context): void
        {
            $panel->reads(Reads::Default);
        }
    };

    $refreshPlugin = new class implements Plugin
    {
        public function id(): string
        {
            return 'acme/refresh-only';
        }

        public function register(PanelBuilder $panel, PluginContext $context): void
        {
            $panel->stateRefresh(StateRefresh::Check);
        }
    };

    $registry = new PanelRegistry(app());

    $provider = new class(app()) extends PanelProvider
    {
        /** @var list<Plugin> */
        public static array $plugins = [];

        public static function getId(): string
        {
            return 'split-consistency';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel->for(User::class)->plugins(self::$plugins);
        }
    };
    $provider::$plugins = [$readsPlugin, $refreshPlugin];

    $registry->register($provider::class);
    $registry->freeze();
    $panel = $registry->get('split-consistency');

    expect($panel->settings()->reads())->toBe(Reads::Default)
        ->and($panel->settings()->origin(PanelSettings::READS))->toBe('plugin:acme/reads-only')
        ->and($panel->settings()->stateRefresh())->toBe(StateRefresh::Check)
        ->and($panel->settings()->origin(PanelSettings::STATE_REFRESH))->toBe('plugin:acme/refresh-only');
});

it('replaces a registered panel via AzGuard::replacePanel() and AzGuardFake::replacePanel()', function (): void {
    $registry = new PanelRegistry(app());
    app()->instance(PanelRegistry::class, $registry);
    app()->alias(PanelRegistry::class, \AzGuard\Contracts\Panels\PanelRegistry::class);

    $original = new class(app()) extends PanelProvider
    {
        public static function getId(): string
        {
            return 'replaceable';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel->for(User::class)->label('Original');
        }
    };

    $replacement = new class(app()) extends PanelProvider
    {
        public static function getId(): string
        {
            return 'replaceable';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel->for(User::class)->label('Replaced')->description('Replaced description');
        }
    };

    $fake = AzGuard::fake();
    $fake->registerPanel($original::class);
    AzGuard::replacePanel($replacement::class);
    $registry->freeze();

    $panel = AzGuard::panel('replaceable')->definition();
    expect($panel->label())->toBe('Replaced')
        ->and($panel->description())->toBe('Replaced description');
    $fake->stop();
});
