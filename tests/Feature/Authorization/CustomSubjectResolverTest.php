<?php

declare(strict_types=1);

use AzGuard\Authorization\Visibility;
use AzGuard\Contracts\Authorization\BeforeHook;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\SubjectNotAcceptedException;
use AzGuard\Exceptions\Plugins\PluginConflictException;
use AzGuard\Facades\AzGuard;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\BeforeResult;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Laravel\Gate\GateBridge;
use AzGuard\Panels\Internal\PanelFingerprint;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Plugins\PluginContext;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Schema\StorageSchema;
use AzGuard\Tests\Fixtures\Authorization\AuthorizationWorld;
use AzGuard\Tests\Fixtures\Authorization\GeneratedSource;
use AzGuard\Tests\Fixtures\Authorization\RuntimePolicy;
use AzGuard\Tests\Fixtures\Crm\CrmWorld;
use AzGuard\Tests\Fixtures\Panels\OrderPermission;
use AzGuard\Tests\Fixtures\Panels\User;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    RuntimePolicy::$callback = null;
    CrmWorld::resetRuntime();
    Relation::morphMap([], false);
});

it('validates PanelBuilder::subjectResolver(), enforces provider > plugins > configure precedence, and updates fingerprint only when set', function (): void {
    $resolverA = new class implements SubjectResolver
    {
        public function resolve(mixed $value): SubjectRef
        {
            return SubjectRef::of('user', 1);
        }

        public function model(SubjectRef $reference): ?Model
        {
            return User::query()->find($reference->id());
        }
    };

    $resolverB = new class implements SubjectResolver
    {
        public function resolve(mixed $value): SubjectRef
        {
            return SubjectRef::of('user', 2);
        }

        public function model(SubjectRef $reference): ?Model
        {
            return User::query()->find($reference->id());
        }
    };

    expect(static function (): void {
        AuthorizationWorld::compile(new GeneratedSource, static function (PanelBuilder $panel): void {
            /** @phpstan-ignore-next-line */
            $panel->subjectResolver(stdClass::class);
        });
    })->toThrow(DefinitionException::class, SubjectResolver::class);

    [, $defaultPanel] = AuthorizationWorld::compile(new GeneratedSource);
    $registry = app(PanelRegistry::class);
    $defaultMeta = PanelFingerprint::metadata($defaultPanel, $registry->recipe('admin'));
    $defaultFp = $registry->fingerprint('admin');

    expect($defaultPanel->subjectResolver())->toBeNull()
        ->and($defaultMeta)->not->toHaveKey('subject_resolver');

    // Plugin vs configure precedence: plugin wins over configureAll.
    $pluginA = new class($resolverA) implements Plugin
    {
        public function __construct(private SubjectResolver $resolver) {}

        public function id(): string
        {
            return 'acme/subject-a';
        }

        public function register(PanelBuilder $panel, PluginContext $context): void
        {
            $panel->subjectResolver($this->resolver);
        }
    };

    $pluginB = new class($resolverB) implements Plugin
    {
        public function __construct(private SubjectResolver $resolver) {}

        public function id(): string
        {
            return 'acme/subject-b';
        }

        public function register(PanelBuilder $panel, PluginContext $context): void
        {
            $panel->subjectResolver($this->resolver);
        }
    };

    [, $fromPlugin] = AuthorizationWorld::compile(new GeneratedSource, static function (PanelBuilder $panel) use ($pluginA): void {
        $panel->plugins([$pluginA]);
    });
    $registry = app(PanelRegistry::class);
    $customMeta = PanelFingerprint::metadata($fromPlugin, $registry->recipe('admin'));

    expect($fromPlugin->subjectResolver())->toBe($resolverA)
        ->and($customMeta)->toHaveKey('subject_resolver', $resolverA::class)
        ->and($registry->fingerprint('admin'))->not->toBe($defaultFp);

    // Two plugins disagreeing throw PluginConflictException unless provider overrides.
    expect(static function () use ($pluginA, $pluginB): void {
        AuthorizationWorld::compile(new GeneratedSource, static function (PanelBuilder $panel) use ($pluginA, $pluginB): void {
            $panel->plugins([$pluginA, $pluginB]);
        });
    })->toThrow(PluginConflictException::class);

    // Provider overrides conflicting plugins.
    [, $fromProvider] = AuthorizationWorld::compile(new GeneratedSource, static function (PanelBuilder $panel) use ($pluginA, $pluginB, $resolverB): void {
        $panel->plugins([$pluginA, $pluginB])->subjectResolver($resolverB);
    });
    expect($fromProvider->subjectResolver())->toBe($resolverB);
});

it('resolves custom Authenticatable DTOs and hydrates custom models in check(), ScopedPanelAccess::for(), and decideMany()', function (): void {
    User::query()->insert(['id' => 2, 'department' => 'engineering']);

    $hydratedIds = [];
    $resolver = new class($hydratedIds) implements SubjectResolver
    {
        /** @param list<string> $hydratedIds */
        public function __construct(private array &$hydratedIds) {}

        public function resolve(mixed $principal): SubjectRef
        {
            if ($principal instanceof GenericUser) {
                return SubjectRef::of((new User)->getMorphClass(), (string) $principal->getAuthIdentifier());
            }

            if ($principal instanceof User) {
                return SubjectRef::of($principal->getMorphClass(), (string) $principal->getKey());
            }

            throw new InvalidArgumentException('Unsupported principal');
        }

        public function model(SubjectRef $reference): ?Model
        {
            $this->hydratedIds[] = $reference->id();

            if ($reference->id() === '999') {
                throw new RuntimeException('Hydration failure for 999');
            }

            // Hydrate a custom in-memory/archived user even when not matching standard active query
            $user = User::query()->find($reference->id()) ?? (new User)->forceFill(['id' => (int) $reference->id(), 'department' => 'archived']);
            $user->setAttribute('hydrated_by_custom', true);

            return $user;
        }
    };

    $seen = [];
    RuntimePolicy::$callback = static function (?Model $user) use (&$seen): bool {
        $seen[] = [
            'id' => $user?->getKey(),
            'custom' => $user?->getAttribute('hydrated_by_custom'),
            'department' => $user?->getAttribute('department'),
        ];

        return $user?->getAttribute('hydrated_by_custom') === true;
    };

    [$engine, $panel] = AuthorizationWorld::compile(new GeneratedSource, static function (PanelBuilder $builder) use ($resolver): void {
        $builder->default()->subjectResolver($resolver);
    });

    $dto = new GenericUser(['id' => 2]);
    $archivedDto = new GenericUser(['id' => 42]);

    // AzGuard::check() with custom Authenticatable DTO (both explicit panel and implicit default panel)
    expect(AzGuard::check($dto, 'admin:orders.policy'))->toBeTrue()
        ->and(AzGuard::check($archivedDto, 'orders.policy'))->toBeTrue()
        // ScopedPanelAccess::for() with custom Authenticatable DTO
        ->and(AzGuard::panel('admin')->for($dto)->hasPermission('orders.policy'))->toBeTrue();

    // decideMany() uses custom SubjectResolver::model() positionally and isolates per-ref errors
    $policyKey = PermissionKey::of('admin', 'orders.policy');
    $set = $engine->decideMany([
        AccessRequest::for(SubjectRef::of((new User)->getMorphClass(), 2), $policyKey),
        AccessRequest::for(SubjectRef::of((new User)->getMorphClass(), 999), $policyKey),
        AccessRequest::for(SubjectRef::of((new User)->getMorphClass(), 42), $policyKey),
    ]);

    expect($set->get(0)->allowed())->toBeTrue()
        ->and($set->get(1)->allowed())->toBeFalse()
        ->and($set->get(1)->reason)->toBe(DecisionReason::SourceError)
        ->and($set->get(2)->allowed())->toBeTrue()
        ->and($hydratedIds)->toContain('2', '42', '999')
        ->and($seen)->toContain(['id' => 42, 'custom' => true, 'department' => 'archived']);
});

it('consults custom SubjectResolver in GateBridge for both plain DTO objects and Authenticatable DTOs', function (): void {
    User::query()->insert(['id' => 7, 'department' => 'ops']);

    $plainDto = new readonly class(7)
    {
        public function __construct(public int $userId) {}
    };

    $resolver = new class implements SubjectResolver
    {
        public function resolve(mixed $principal): SubjectRef
        {
            if (is_object($principal) && property_exists($principal, 'userId')) {
                return SubjectRef::of((new User)->getMorphClass(), (string) $principal->userId);
            }

            if ($principal instanceof GenericUser) {
                return SubjectRef::of((new User)->getMorphClass(), (string) $principal->getAuthIdentifier());
            }

            throw new InvalidArgumentException('Unsupported principal');
        }

        public function model(SubjectRef $reference): ?Model
        {
            $user = User::query()->find($reference->id());
            $user?->setAttribute('from_gate_resolver', true);

            return $user;
        }
    };

    RuntimePolicy::$callback = static fn (?Model $user): bool => $user?->getKey() === 7 && $user->getAttribute('from_gate_resolver') === true;

    AuthorizationWorld::compile(new GeneratedSource, static function (PanelBuilder $builder) use ($resolver): void {
        $builder->default()->subjectResolver($resolver);
    });

    $bridge = app(GateBridge::class);

    // Qualified panel ability with plain non-Authenticatable DTO
    expect($bridge($plainDto, 'admin:orders.policy')?->allowed())->toBeTrue()
        // Unqualified ability on default panel with plain non-Authenticatable DTO
        ->and($bridge($plainDto, 'orders.policy')?->allowed())->toBeTrue()
        // Authenticatable DTO
        ->and($bridge(new GenericUser(['id' => 7]), 'orders.policy')?->allowed())->toBeTrue()
        // Unowned ability still defers to Laravel Gate (returns null)
        ->and($bridge($plainDto, 'foreign-ability'))->toBeNull();
});

it('consults custom SubjectResolver in Visibility and ChangePipeline', function (): void {
    Schema::dropIfExists('custom_items');
    Schema::create('custom_items', static function ($table): void {
        $table->id();
        $table->string('department');
    });

    $itemModel = new class extends Model
    {
        protected $table = 'custom_items';

        public $timestamps = false;

        protected $guarded = [];
    };
    $itemModel::query()->insert([
        ['id' => 1, 'department' => 'archived-dept'],
        ['id' => 2, 'department' => 'other-dept'],
    ]);

    $modelCalls = [];
    $resolver = new class($modelCalls) implements SubjectResolver
    {
        /** @param list<string> $modelCalls */
        public function __construct(private array &$modelCalls) {}

        public function resolve(mixed $principal): SubjectRef
        {
            if ($principal instanceof SubjectRef) {
                return $principal;
            }

            if ($principal instanceof User) {
                return SubjectRef::of($principal->getMorphClass(), (string) $principal->getKey());
            }

            throw new InvalidArgumentException('Unsupported');
        }

        public function model(SubjectRef $reference): ?Model
        {
            $this->modelCalls[] = $reference->id();

            if ($reference->id() !== '55') {
                return null;
            }

            // Simulate hydrating a soft-deleted / external user model for ref id 55
            return (new User)->forceFill(['id' => 55, 'department' => 'archived-dept']);
        }
    };

    $filterHook = new class implements BeforeHook, FiltersAccessQueries
    {
        public function before(AccessRequest $request, EvaluationContext $context): BeforeResult
        {
            return BeforeResult::pass();
        }

        public function predicate(
            AccessRequest $request,
            string $resourceType,
            EvaluationContext $context,
            Grant|RoleContribution|null $contribution = null,
        ): AccessPredicate {
            $dept = $context->subjectModel()?->getAttribute('department');

            if ($dept === null) {
                return AccessPredicate::beforePartition(AccessPredicate::pass(), AccessPredicate::deny());
            }

            $match = AccessPredicate::eq('department', (string) $dept);

            return AccessPredicate::beforePartition(AccessPredicate::not($match), $match);
        }
    };

    app(StorageSchema::class)->create('default');
    $registry = new PanelRegistry(app());
    app()->instance(PanelRegistry::class, $registry);
    app()->instance(SubjectResolver::class, $resolver);

    $provider = new class(app()) extends PanelProvider
    {
        public static ?Closure $configure = null;

        public static function getId(): string
        {
            return 'custom-sr';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            $panel->for(User::class, guard: 'web')
                ->permissions([DatabaseSource::make()])
                ->subjectResolver(SubjectResolver::class);

            if (self::$configure !== null) {
                (self::$configure)($panel);
            }

            return $panel;
        }
    };

    $provider::$configure = static function (PanelBuilder $builder) use ($filterHook): void {
        $builder->permissions([
            OrderPermission::class,
        ])->before([$filterHook]);
    };

    $registry->register($provider::class);
    $registry->freeze();
    $customPanel = $registry->get('custom-sr');

    $ref55 = SubjectRef::of((new User)->getMorphClass(), 55);
    $ref56 = SubjectRef::of((new User)->getMorphClass(), 56);

    // ChangePipeline resolves ModelSubjectResolver from container -> invokes custom SubjectResolver::model()
    AzGuard::panel('custom-sr')->for($ref55)->grantPermission('orders.view');
    expect($modelCalls)->toContain('55');

    expect(static fn () => AzGuard::panel('custom-sr')->for($ref56)->grantPermission('orders.view'))
        ->toThrow(SubjectNotAcceptedException::class);

    // Visibility hydrates subject ref 55 via custom SubjectResolver and filters items by its department
    $visibleIds = app(Visibility::class)
        ->visibleTo($customPanel, $itemModel::query(), $ref55, 'orders.view')
        ->pluck('id')
        ->all();

    expect($visibleIds)->toBe([1]);

    Schema::dropIfExists('custom_items');
});
