<?php

declare(strict_types=1);

use AzGuard\Attributes\AsSource;
use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Catalog\PermissionCatalog;
use AzGuard\Contracts\Sources\BatchesGrants;
use AzGuard\Contracts\Sources\BatchesRoleGrants;
use AzGuard\Contracts\Sources\PanelAwareSource;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Contracts\Sources\ValidatesCatalog;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Sources\SourceManager;
use AzGuard\Tests\Fixtures\Authorization\AuthorizationWorld;
use AzGuard\Tests\Fixtures\Authorization\GeneratedSource;
use AzGuard\Tests\Fixtures\Panels\OrderPermission;
use AzGuard\Tests\Fixtures\Panels\User;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    Relation::morphMap([], false);
});

it('passes panel id to SourceManager::extend() closures, #[AsSource] classes, and invokes PanelAwareSource::bindPanel()', function (): void {
    config()->set('azguard.sources', ['custom-attr' => ['endpoint' => 'https://example.test']]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->singleton(AzGuardConfig::class, static fn (): AzGuardConfig => AzGuardConfig::fromRepository(app('config')));
    $seenExtendPanel = null;
    $boundPanel = null;

    $manager = app(SourceManager::class);
    $manager->extend('custom-ext', static function (Application $app, array $config, string $panel) use (&$seenExtendPanel, &$boundPanel): Source {
        $seenExtendPanel = $panel;

        return new class($boundPanel) implements PanelAwareSource
        {
            public function __construct(private ?string &$bound) {}

            public function id(): string
            {
                return 'custom-ext';
            }

            public function bindPanel(string $panelId): void
            {
                $this->bound = $panelId;
            }
        };
    });

    $created = $manager->make('custom-ext', 'billing');
    expect($created->id())->toBe('custom-ext')
        ->and($seenExtendPanel)->toBe('billing')
        ->and($boundPanel)->toBe('billing');

    // #[AsSource] receives both 'config' and 'panel' when resolved via SourceManager
    $attrSource = new #[AsSource('custom-attr')] class([], '') implements PanelAwareSource
    {
        public ?string $boundPanel = null;

        /** @param array<string, mixed> $config */
        public function __construct(public readonly array $config, public readonly string $panel) {}

        public function id(): string
        {
            return 'custom-attr';
        }

        public function bindPanel(string $panelId): void
        {
            $this->boundPanel = $panelId;
        }
    };
    $manager->register($attrSource::class);

    $resolved = $manager->make('custom-attr', 'support');
    expect($resolved)->toBeInstanceOf($attrSource::class)
        ->and($resolved->panel)->toBe('support')
        ->and($resolved->config)->toBe(['endpoint' => 'https://example.test'])
        ->and($resolved->boundPanel)->toBe('support');
});

it('binds object PanelAwareSource and runs ValidatesCatalog during PanelRegistry::freeze()', function (): void {
    $bound = null;
    $validatedPanel = null;
    $validatedHasView = false;

    $goodSource = new class($bound, $validatedPanel, $validatedHasView) implements PanelAwareSource, ValidatesCatalog
    {
        public function __construct(
            private ?string &$bound,
            private ?string &$validatedPanel,
            private bool &$validatedHasView,
        ) {}

        public function id(): string
        {
            return 'catalog-checker';
        }

        public function bindPanel(string $panelId): void
        {
            $this->bound = $panelId;
        }

        public function validateCatalog(Panel $compiledPanel, PermissionCatalog $compiledCatalog): void
        {
            $this->validatedPanel = $compiledPanel->id();
            $this->validatedHasView = $compiledCatalog->has('orders.view');
        }
    };

    $registry = new PanelRegistry(app());
    $provider = new class(app()) extends PanelProvider
    {
        public static ?Source $source = null;

        public static function getId(): string
        {
            return 'val-ok';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel->for(User::class)->permissions([OrderPermission::class, self::$source]);
        }
    };
    $provider::$source = $goodSource;
    $registry->register($provider::class);
    $registry->freeze();

    expect($bound)->toBe('val-ok')
        ->and($validatedPanel)->toBe('val-ok')
        ->and($validatedHasView)->toBeTrue();

    // Failing ValidatesCatalog source fails fast at compile time
    $failingSource = new class implements ValidatesCatalog
    {
        public function id(): string
        {
            return 'catalog-failer';
        }

        public function validateCatalog(Panel $compiledPanel, PermissionCatalog $compiledCatalog): void
        {
            if (! $compiledCatalog->has('orders.nonexistent')) {
                throw new DefinitionException('Missing required permission orders.nonexistent on panel '.$compiledPanel->id().'.');
            }
        }
    };

    $registry2 = new PanelRegistry(app());
    $provider::$source = $failingSource;
    $registry2->register($provider::class);

    expect(static fn () => $registry2->freeze())
        ->toThrow(DefinitionException::class, 'Missing required permission orders.nonexistent on panel val-ok.');
});

it('batches multi-subject and multi-scope reads via BatchesGrants and BatchesRoleGrants in decideMany()', function (): void {
    Relation::morphMap(['user' => User::class], false);
    Schema::dropIfExists('users');
    Schema::create('users', static function (Blueprint $table): void {
        $table->id();
        $table->string('department')->nullable();
    });
    User::query()->insert([
        ['id' => 1, 'department' => 'hq'],
        ['id' => 2, 'department' => 'sales'],
        ['id' => 3, 'department' => 'ops'],
    ]);
    $grantsSingleCalls = 0;
    $grantsBatchCalls = 0;
    $rolesSingleCalls = 0;
    $rolesBatchCalls = 0;
    $batchedSubjectsSeen = [];

    $source = new class($grantsSingleCalls, $grantsBatchCalls, $rolesSingleCalls, $rolesBatchCalls, $batchedSubjectsSeen) implements BatchesGrants, BatchesRoleGrants
    {
        /** @param list<list<string>> $batchedSubjectsSeen */
        public function __construct(
            private int &$grantsSingleCalls,
            private int &$grantsBatchCalls,
            private int &$rolesSingleCalls,
            private int &$rolesBatchCalls,
            private array &$batchedSubjectsSeen,
        ) {}

        public function id(): string
        {
            return 'external-batch';
        }

        public function volatility(): Volatility
        {
            return Volatility::Request;
        }

        public function grants(SubjectRef $sub, array $scopeList, EvaluationContext $ctx): iterable
        {
            $this->grantsSingleCalls++;

            if ($sub->id() === '1' || $sub->id() === '4') {
                return [Grant::of(PermissionPattern::of('admin', 'orders.view'), $this->id(), AccessScope::in(TenantRef::global()))];
            }

            return [];
        }

        public function grantsMany(array $subs, array $scopeList, EvaluationContext $ctx): array
        {
            $this->grantsBatchCalls++;
            $this->batchedSubjectsSeen[] = array_map(static fn (SubjectRef $s): string => $s->key(), $subs);

            $result = [];
            foreach ($subs as $sub) {
                if ($sub->id() === '1') {
                    $result[$sub->key()] = [Grant::of(PermissionPattern::of('admin', 'orders.view'), $this->id(), AccessScope::in(TenantRef::global()))];
                }
            }

            return $result;
        }

        public function roleGrants(SubjectRef $sub, array $scopeList, EvaluationContext $ctx): iterable
        {
            $this->rolesSingleCalls++;

            if ($sub->id() === '2') {
                return [RoleContribution::of(RoleKey::of('admin', 'root'), AccessScope::in(TenantRef::global()), $this->id())];
            }

            return [];
        }

        public function roleGrantsMany(array $subs, array $scopeList, EvaluationContext $ctx): array
        {
            $this->rolesBatchCalls++;

            $result = [];
            foreach ($subs as $sub) {
                if ($sub->id() === '2') {
                    $result[$sub->key()] = [RoleContribution::of(RoleKey::of('admin', 'root'), AccessScope::in(TenantRef::global()), $this->id())];
                }
            }

            return $result;
        }
    };

    [$engine, $panel] = AuthorizationWorld::compile(new GeneratedSource, static function (PanelBuilder $builder) use ($source): void {
        $builder->permissions([$source]);
    });

    $morph = (new User)->getMorphClass();
    $view = PermissionKey::of('admin', 'orders.view');
    $export = PermissionKey::of('admin', 'orders.edit');

    // decideMany across 3 distinct subjects executes grantsMany() ONCE and roleGrantsMany() ONCE (zero single calls!)
    $set = $engine->decideMany([
        AccessRequest::for(SubjectRef::of($morph, 1), $view),
        AccessRequest::for(SubjectRef::of($morph, 1), $export),
        AccessRequest::for(SubjectRef::of($morph, 2), $export),
        AccessRequest::for(SubjectRef::of($morph, 3), $view),
    ]);

    expect($set->get(0)->allowed())->toBeTrue()
        ->and($set->get(1)->allowed())->toBeFalse()
        ->and($set->get(2)->allowed())->toBeTrue()
        ->and($set->get(3)->allowed())->toBeFalse()
        ->and($grantsBatchCalls)->toBe(1)
        ->and($rolesBatchCalls)->toBe(1)
        ->and($grantsSingleCalls)->toBe(0)
        ->and($rolesSingleCalls)->toBe(0)
        ->and($batchedSubjectsSeen)->toBe([[$morph.':1', $morph.':2', $morph.':3']]);

    // Single decide() for subject 1 reuses the request-scoped cache published by decideMany()
    expect($engine->decide($panel, AccessRequest::for(SubjectRef::of($morph, 1), $view))->allowed())->toBeTrue()
        ->and($grantsSingleCalls)->toBe(0)
        ->and($rolesSingleCalls)->toBe(0);

    // Single decide() for an uncached subject uses grants() / roleGrants() directly
    User::query()->insert(['id' => 4, 'department' => 'finance']);
    expect($engine->decide($panel, AccessRequest::for(SubjectRef::of($morph, 4), $view))->allowed())->toBeTrue()
        ->and($grantsSingleCalls)->toBe(1)
        ->and($rolesSingleCalls)->toBe(1);
});
