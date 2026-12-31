<?php

declare(strict_types=1);

use AnourValar\EloquentSerialize\Facades\EloquentSerializeFacade;
use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Contracts\Tenancy\TenantDirectory;
use AzGuard\Directories\LookupContext;
use AzGuard\Directories\TenantOption;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\Exports\AuthorizedExportCsv;
use AzGuard\Filament\Internal\Authorization\FilamentContext;
use AzGuard\Filament\Internal\Editors\GrantEditor;
use AzGuard\Filament\Internal\Editors\TargetSelector;
use AzGuard\Filament\Internal\Exports\ChecksPrepareCsvExport;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\CurrentPanel;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Plugins\PluginContext;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tenancy\TenantPolicy;
use AzGuard\Tests\Fixtures\Filament\Exports\OrderExporter;
use AzGuard\Tests\Fixtures\Filament\FilamentFixture;
use AzGuard\Tests\Fixtures\Filament\GateWorld;
use AzGuard\Tests\Fixtures\Filament\Guards\AdminGuardPanel;
use AzGuard\Tests\Fixtures\Filament\Guards\TeamMembership;
use AzGuard\Tests\Fixtures\Filament\Models\Order;
use AzGuard\Tests\Fixtures\Filament\Models\Team;
use AzGuard\Tests\Fixtures\Filament\Models\User;
use AzGuard\Tests\Fixtures\Filament\Resources\OrderResource;
use Filament\Actions\Exports\Models\Export;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/*
 * A guard panel with its own subject resolver: the Filament package names the user as that panel does, never by the
 * morph alias and the key of the signed-in model.
 */

beforeEach(function (): void {
    GateWorld::prepare();
    FilamentFixture::$adminPlugins = [new class implements Plugin
    {
        public function id(): string
        {
            return 'test/second-user';
        }

        public function register(PanelBuilder $panel, PluginContext $context): void
        {
            $panel->subjectResolver(new class implements SubjectResolver
            {
                public function resolve(mixed $subject): SubjectRef
                {
                    return $subject instanceof SubjectRef ? $subject : SubjectRef::of('user', 2);
                }

                public function model(SubjectRef $ref): ?Model
                {
                    return User::query()->find($ref->id());
                }
            });
        }
    }];
    $this->bootFilament();
    GateWorld::seed();
    app()->bind(Authenticatable::class, User::class);
});

it('decides a resource for the subject the resolver names, not for the signed-in model', function (): void {
    $user = User::query()->findOrFail(1);
    GateWorld::serve($user);
    $panel = AzGuard::panel('admin');
    $panel->for(SubjectRef::of('user', 1))->grantPermission('orders.view_any');

    expect(OrderResource::canViewAny())->toBeFalse();

    $panel->for(SubjectRef::of('user', 2))->grantPermission('orders.view_any');

    expect(OrderResource::canViewAny())->toBeTrue()
        ->and(FilamentContext::actor($panel->definition(), $user)->id)->toBe('2');
});

function subjectResolverExport(User $user): Export
{
    Storage::fake('local');
    $export = new Export;
    $export->user()->associate($user);
    $export->exporter = OrderExporter::class;
    $export->total_rows = 1;
    $export->file_disk = 'local';
    $export->save();

    return $export;
}

function subjectResolverExportOptions(): array
{
    return [AuthorizedExportCsv::OPTION => [
        'panel' => 'admin',
        'permission' => 'orders.view',
        'tenant' => null,
        'model' => Order::class,
    ]];
}

it('prepares csv exports for the resolved subject, not the signed-in model', function (): void {
    $user = User::query()->findOrFail(1);
    $export = subjectResolverExport($user);
    $options = subjectResolverExportOptions();
    $query = EloquentSerializeFacade::serialize(Order::query());
    app(CurrentPanel::class)->set(app(PanelRegistry::class)->get('admin'));

    $panel = AzGuard::panel('admin');
    $panel->for(SubjectRef::of('user', 1))->grantPermission(['orders.view_any', 'orders.view']);

    $deniedJob = new ChecksPrepareCsvExport($export, $query, ['number' => 'Number'], $options, records: [1]);
    [, $deniedBatch] = $deniedJob->withFakeBatch();
    $deniedJob->handle();

    Storage::disk('local')->assertMissing($export->getFileDirectory().'/headers.csv');
    expect($deniedBatch->added)->toBe([]);

    $panel->for(SubjectRef::of('user', 2))->grantPermission(['orders.view_any', 'orders.view']);

    $allowedJob = new ChecksPrepareCsvExport($export, $query, ['number' => 'Number'], $options, records: [1]);
    [, $allowedBatch] = $allowedJob->withFakeBatch();
    $allowedJob->handle();

    Storage::disk('local')->assertExists($export->getFileDirectory().'/headers.csv');
    expect($allowedBatch->added)->toHaveCount(1)->and($allowedBatch->added[0])->toBeInstanceOf(AuthorizedExportCsv::class);
});

it('exports csv chunks for the resolved subject, not the signed-in model', function (): void {
    $user = User::query()->findOrFail(1);
    $export = subjectResolverExport($user);
    $options = subjectResolverExportOptions();
    $query = EloquentSerializeFacade::serialize(Order::query());
    app(CurrentPanel::class)->set(app(PanelRegistry::class)->get('admin'));

    $panel = AzGuard::panel('admin');
    $panel->for(SubjectRef::of('user', 1))->grantPermission(['orders.view_any', 'orders.view']);

    (new AuthorizedExportCsv($export, $query, [1], 1, ['number' => 'Number'], $options))->handle();
    Storage::disk('local')->assertMissing($export->getFileDirectory().'/0000000000000001.csv');

    $panel->for(SubjectRef::of('user', 2))->grantPermission(['orders.view_any', 'orders.view']);

    (new AuthorizedExportCsv($export, $query, [1], 1, ['number' => 'Number'], $options))->handle();
    Storage::disk('local')->assertExists($export->getFileDirectory().'/0000000000000001.csv');
});

it('fails closed in exports and subject lookup when the resolver throws', function (): void {
    $shouldThrow = false;
    GateWorld::prepare();
    FilamentFixture::$adminPlugins = [new class($shouldThrow) implements Plugin
    {
        public function __construct(private bool &$shouldThrow) {}

        public function id(): string
        {
            return 'test/throwing-resolver';
        }

        public function register(PanelBuilder $panel, PluginContext $context): void
        {
            $shouldThrow = &$this->shouldThrow;
            $panel->subjectResolver(new class($shouldThrow) implements SubjectResolver
            {
                public function __construct(private bool &$shouldThrow) {}

                public function resolve(mixed $subject): SubjectRef
                {
                    if ($subject instanceof SubjectRef) {
                        return $subject;
                    }

                    if ($this->shouldThrow) {
                        throw new RuntimeException('Cannot resolve subject.');
                    }

                    return SubjectRef::of('user', 2);
                }

                public function model(SubjectRef $ref): ?Model
                {
                    return User::query()->find($ref->id());
                }
            });
        }
    }];
    $this->bootFilament();
    GateWorld::seed();
    app()->bind(Authenticatable::class, User::class);

    $user = User::query()->findOrFail(1);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::auth()->setUser($user);
    $panel = AzGuard::panel('admin');
    $panel->for(SubjectRef::of('user', 1))->grantPermission(['orders.view_any', 'orders.view']);
    $export = subjectResolverExport($user);
    $options = subjectResolverExportOptions();
    $query = EloquentSerializeFacade::serialize(Order::query());
    app(CurrentPanel::class)->set(app(PanelRegistry::class)->get('admin'));
    $shouldThrow = true;

    (new ChecksPrepareCsvExport($export, $query, ['number' => 'Number'], $options, records: [1]))->handle();
    (new AuthorizedExportCsv($export, $query, [1], 1, ['number' => 'Number'], $options))->handle();

    expect(FilamentContext::current()?->subject($panel))->toBeNull();
    Storage::disk('local')->assertMissing($export->getFileDirectory().'/headers.csv');
    Storage::disk('local')->assertMissing($export->getFileDirectory().'/0000000000000001.csv');
});

it('uses the resolved subject as the actor in GrantEditor lookups', function (): void {
    $user = User::query()->findOrFail(1);
    GateWorld::serve($user);
    $panel = AzGuard::panel('admin');

    $lookup = GrantEditor::of($panel, 'role')->lookup();

    expect($lookup->actor)->toEqual(ActorRef::of('user', 2))
        ->and($lookup->actor?->id)->toBe('2');
});

it('uses the resolved subject as the actor in TargetSelector tenant directory lookups', function (): void {
    $resolver = new class implements SubjectResolver
    {
        public function resolve(mixed $subject): SubjectRef
        {
            return $subject instanceof SubjectRef ? $subject : SubjectRef::of('user', 2);
        }

        public function model(SubjectRef $ref): ?Model
        {
            return User::query()->find($ref->id());
        }
    };
    SubjectResolverTenantDirectory::$observed = [];

    GateWorld::prepare();
    FilamentFixture::$manages = ['admin', 'teams'];
    $this->bootFilament();
    GateWorld::seed();

    SubjectResolverTeamsPanel::$resolver = $resolver;
    $registry = new PanelRegistry(app());
    $registry->register(AdminGuardPanel::class);
    $registry->register(SubjectResolverTeamsPanel::class);
    $registry->freeze();
    app()->instance(PanelRegistry::class, $registry);
    app()->forgetScopedInstances();

    $user = User::query()->findOrFail(1);
    GateWorld::serve($user);
    $selector = TargetSelector::current();

    expect($selector->searchTenants('teams', ''))->toBe(['7' => 'Team Seven'])
        ->and($selector->tenantLabel('teams', '7'))->toBe('Team Seven')
        ->and(SubjectResolverTenantDirectory::$observed)->toHaveCount(2)
        ->and(SubjectResolverTenantDirectory::$observed[0])->toEqual(['method' => 'search', 'actor' => ActorRef::of('user', 2)])
        ->and(SubjectResolverTenantDirectory::$observed[1])->toEqual(['method' => 'describe', 'actor' => ActorRef::of('user', 2)]);
});

final class SubjectResolverTenantDirectory implements TenantDirectory
{
    /** @var list<array{method: string, actor: ?ActorRef}> */
    public static array $observed = [];

    public function search(string $term, LookupContext $lookup, int $limit): array
    {
        self::$observed[] = ['method' => 'search', 'actor' => $lookup->actor];

        return [new TenantOption(TenantRef::of('team', 7), 'Team Seven')];
    }

    public function describe(TenantRef $tenant, LookupContext $lookup): ?TenantOption
    {
        self::$observed[] = ['method' => 'describe', 'actor' => $lookup->actor];

        return new TenantOption($tenant, 'Team Seven');
    }
}

final class SubjectResolverTeamsPanel extends PanelProvider
{
    public static SubjectResolver $resolver;

    public static function getId(): string
    {
        return 'teams';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel->for(User::class, guard: 'web')
            ->subjectResolver(self::$resolver)
            ->permissions([DatabaseSource::make()])
            ->tenants(TenantPolicy::required(Team::class)->requireMembership(TeamMembership::class)->directory(SubjectResolverTenantDirectory::class));
    }
}
