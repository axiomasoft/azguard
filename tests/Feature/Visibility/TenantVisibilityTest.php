<?php

declare(strict_types=1);

use AzGuard\Authorization\Visibility;
use AzGuard\Context\AssignmentScopeDeclaration;
use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Contracts\Scopes\ResourceScopeResolver;
use AzGuard\Contracts\Tenancy\MapsTenant;
use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Facades\AzGuard;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tenancy\TenantPolicy;
use AzGuard\Tests\Fixtures\Crm\CrmWorld;
use AzGuard\Tests\Fixtures\Crm\Models\Organization;
use AzGuard\Tests\Fixtures\Crm\Models\User as CrmUser;
use AzGuard\Tests\Fixtures\Panels\OrderPermission;
use AzGuard\Tests\Fixtures\Panels\User;
use AzGuard\Tests\Fixtures\Visibility\VisibilityClient;
use AzGuard\Tests\Fixtures\Visibility\VisibilitySource;
use AzGuard\Tests\Fixtures\Visibility\VisibilityWorld;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

afterEach(function (): void {
    Schema::dropIfExists('tenant_mapped_invoices');
    CrmWorld::resetRuntime();
    Carbon::setTestNow();
    Relation::morphMap([], false);
});

it('filters visibleTo() strictly to the active tenant on tenant-only panels for models implementing MapsTenant and refuses unmapped models', function (): void {
    CrmWorld::seed();
    Schema::dropIfExists('tenant_mapped_invoices');
    Schema::create('tenant_mapped_invoices', static function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('organization_id')->nullable();
        $table->string('title');
    });

    DB::table('tenant_mapped_invoices')->insert([
        ['id' => 1, 'organization_id' => 1, 'title' => 'Org 1 A'],
        ['id' => 2, 'organization_id' => 1, 'title' => 'Org 1 B'],
        ['id' => 3, 'organization_id' => 2, 'title' => 'Org 2 A'],
        ['id' => 4, 'organization_id' => null, 'title' => 'Orphan'],
    ]);

    $mappedModel = new class extends Model implements MapsTenant, ProvidesAccessScope
    {
        protected $table = 'tenant_mapped_invoices';

        public $timestamps = false;

        protected $guarded = [];

        public function azguardTenantColumn(): string
        {
            return 'organization_id';
        }

        public function azguardScope(): AccessScope
        {
            return AccessScope::in(TenantRef::of('crm.organization', (int) $this->getAttribute('organization_id')));
        }
    };

    $unmappedModel = new class extends Model
    {
        protected $table = 'tenant_mapped_invoices';

        public $timestamps = false;

        protected $guarded = [];
    };

    $membership = new class implements TenantMembership
    {
        public function isMember(SubjectRef $subject, TenantRef $tenant): bool
        {
            return $subject->id() === '1' && $tenant->id() === '1';
        }
    };

    $registry = new PanelRegistry(app());
    app()->instance(PanelRegistry::class, $registry);

    $provider = new class(app()) extends PanelProvider
    {
        public static ?TenantMembership $membership = null;

        public static function getId(): string
        {
            return 'tenant-only';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel
                ->for(CrmUser::class, guard: 'web')
                ->permissions([OrderPermission::class, DatabaseSource::make()])
                ->tenants(TenantPolicy::required(Organization::class)->requireMembership(self::$membership ?? TenantMembership::class))
                ->assignmentScopes(new AssignmentScopeDeclaration(AssignmentScopeMode::None, []));
        }
    };
    $provider::$membership = $membership;

    $registry->register($provider::class);
    $registry->freeze();
    $panel = $registry->get('tenant-only');

    $user = CrmUser::query()->findOrFail(1);
    $org1 = TenantRef::of('crm.organization', 1);
    $org2 = TenantRef::of('crm.organization', 2);

    AzGuard::panel('tenant-only')->inTenant($org1)->for($user)->grantPermission('orders.view');

    $visibility = app(Visibility::class);

    // Active tenant 1 sees only tenant 1 rows (excludes tenant 2 and NULL rows)
    $org1Ids = $visibility->visibleTo($panel, $mappedModel->newQuery(), $user, 'orders.view', AccessScope::in($org1))
        ->orderBy('id')
        ->pluck('id')
        ->all();
    expect($org1Ids)->toBe([1, 2]);

    // Active tenant 2 (not granted and not member) sees no rows
    $org2Ids = $visibility->visibleTo($panel, $mappedModel->newQuery(), $user, 'orders.view', AccessScope::in($org2))
        ->orderBy('id')
        ->pluck('id')
        ->all();
    expect($org2Ids)->toBe([]);

    // Unmapped model without MapsTenant still throws resource_owner_adapter
    expect(static fn () => $visibility->visibleTo($panel, $unmappedModel->newQuery(), $user, 'orders.view', AccessScope::in($org1)))
        ->toThrow(VisibilityNotSupportedException::class, 'resource_owner_adapter');
});

it('scopes resourceScopes() rejection per model so unrelated MapsAssignmentScope models remain queryable', function (): void {
    VisibilityWorld::seed();
    Schema::dropIfExists('tenant_mapped_invoices');
    Schema::create('tenant_mapped_invoices', static function (Blueprint $table): void {
        $table->id();
        $table->string('org');
    });
    DB::table('tenant_mapped_invoices')->insert([
        ['id' => 1, 'org' => 'A'],
        ['id' => 2, 'org' => 'B'],
    ]);

    $foreignInvoice = new class extends Model
    {
        protected $table = 'tenant_mapped_invoices';

        public $timestamps = false;

        protected $guarded = [];
    };

    $foreignResolver = new class implements ResourceScopeResolver
    {
        public function resolve(object $resource, ?AccessScope $selected = null): AccessScope
        {
            return AccessScope::in(TenantRef::global());
        }
    };

    $source = new VisibilitySource(
        direct: [VisibilityWorld::grant(1), VisibilityWorld::grant(2)],
    );

    [$visibility, $panel] = VisibilityWorld::compile(
        $source,
        configure: static function (PanelBuilder $builder) use ($foreignInvoice, $foreignResolver): void {
            $builder->resourceScopes([$foreignInvoice::class => $foreignResolver]);
        },
    );

    $user = User::query()->findOrFail(1);

    // Unrelated MapsAssignmentScope model (VisibilityClient) is NOT blocked by $foreignInvoice's ResourceScopeResolver
    $clientIds = $visibility->visibleTo($panel, VisibilityClient::query(), $user, 'orders.view')
        ->orderBy('id')
        ->pluck('id')
        ->all();
    expect($clientIds)->toBe([101, 102]);

    // $foreignInvoice itself is still rejected because it has a ResourceScopeResolver
    expect(static fn () => $visibility->visibleTo($panel, $foreignInvoice->newQuery(), $user, 'orders.view'))
        ->toThrow(VisibilityNotSupportedException::class, 'resource_context_mapping');
});
