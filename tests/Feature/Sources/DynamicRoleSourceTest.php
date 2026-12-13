<?php

declare(strict_types=1);

use AzGuard\Authorization\Visibility;
use AzGuard\AzGuard;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Diagnostics\DoctorContext;
use AzGuard\Diagnostics\Internal\Checks\PanelsSources;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Tests\Fixtures\Panels\FixturePanel;
use AzGuard\Tests\Fixtures\Visibility\VisibilityClient;
use AzGuard\Tests\Fixtures\Visibility\VisibilitySource;
use AzGuard\Tests\Fixtures\Visibility\VisibilityWorld as W;

final class TestDynamicRoleSource implements DynamicRoleSource
{
    public int|string $revision = 'rev-1';

    public bool $mutateRevisionMidRead = false;

    public int $grantReads = 0;

    public int $queryReads = 0;

    public int $revisionCalls = 0;

    public ?int $bumpAfterRevisionCalls = null;

    /** @var array<string, int> */
    public array $projectRevisions = [];

    /** @var list<int> */
    public array $allowedProjects = [1];

    public function __construct(private readonly string $id = 'dynamic_roles') {}

    public function id(): string
    {
        return $this->id;
    }

    public function isDynamic(): bool
    {
        return false;
    }

    public function volatility(): Volatility
    {
        return Volatility::Stable;
    }

    public function catalogRevision(EvaluationContext $context): int|string
    {
        $this->revisionCalls++;

        if ($this->bumpAfterRevisionCalls !== null && $this->revisionCalls >= $this->bumpAfterRevisionCalls && $this->revision === 'rev-1') {
            $this->revision = 'rev-2';
            $this->allowedProjects = [];
        }

        return $this->projectRevisions[$context->scope()->context->id() ?? ''] ?? $this->revision;
    }

    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $this->grantReads++;

        if ($this->mutateRevisionMidRead) {
            $this->revision = is_int($this->revision) ? $this->revision + 1 : $this->revision.'-changed';
        }

        foreach ($this->allowedProjects as $projectId) {
            $projectScope = W::scope($projectId);
            foreach ($scopes as $scope) {
                if ($scope->equals($projectScope)) {
                    yield W::grant($projectId, source: $this->id);
                }
            }
        }
    }

    public function contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): ?AssignmentScopeSelection
    {
        $this->queryReads++;

        if ($this->mutateRevisionMidRead) {
            $this->revision = is_int($this->revision) ? $this->revision + 1 : $this->revision.'-changed';
        }

        $items = [];
        $refs = [];

        foreach ($this->allowedProjects as $projectId) {
            $ref = AssignmentScopeRef::of('project', (string) $projectId);
            $refs[] = $ref;
            $items[] = W::grant($projectId, source: $this->id);
        }

        return AssignmentScopeSelection::in($refs, $items);
    }
}

function compileDynamicRolePanel(TestDynamicRoleSource $source): Panel
{
    [, $panel] = W::compile(
        source: new VisibilitySource(direct: []),
        configure: static fn (PanelBuilder $builder): PanelBuilder => $builder->cache('array'),
        extra: [$source],
    );

    return $panel;
}

beforeEach(function (): void {
    W::seed();
    FixturePanel::reset();
    config([
        'azguard.cache.namespace' => 'dynamic-role-source-test',
        'azguard.cache.signing_key' => str_repeat('d', 32),
    ]);
});

afterEach(function (): void {
    W::reset();
    FixturePanel::reset();
});

it('evaluates DynamicRoleSource across scalar check, Visibility::visibleTo, and SourceDescription matrix without cache warnings', function (): void {
    $source = new TestDynamicRoleSource;
    $source->allowedProjects = [1, 2];
    $panel = compileDynamicRolePanel($source);

    $descriptions = $panel->sources();
    $dynamicDesc = array_values(array_filter($descriptions, static fn ($d): bool => $d->id === 'dynamic_roles'))[0] ?? null;

    expect($dynamicDesc)->not->toBeNull()
        ->and($dynamicDesc->matrix['exact_visibility']['status'])->toBe('conditional')
        ->and($dynamicDesc->matrix['stable_cache']['status'])->toBe('conditional')
        ->and($dynamicDesc->matrix['stable_cache']['reason'])->toContain('FencesReads', 'DynamicRoleSource');

    // Doctor check PanelsSources emits zero warnings about Stable without FencesReads for DynamicRoleSource.
    $findings = iterator_to_array((new PanelsSources(app(PanelRegistry::class)))->run(new DoctorContext([$panel], [], false)), false);
    $cacheWarnings = array_filter($findings, static fn ($f): bool => $f->check === 'panels.sources.cache');
    expect($cacheWarnings)->toBe([]);

    $azguard = app(AzGuard::class);
    $user = W::subject();
    $allowedClient = VisibilityClient::query()->findOrFail(101);
    $deniedClient = VisibilityClient::query()->findOrFail(103);

    expect($azguard->panel('admin')->for($user)->hasPermission('orders.view', $allowedClient))->toBeTrue()
        ->and($azguard->panel('admin')->for($user)->hasPermission('orders.view', $deniedClient))->toBeFalse();

    $visibleIds = app(Visibility::class)
        ->visibleTo($panel, VisibilityClient::query(), $user, 'orders.view')
        ->orderBy('id')
        ->pluck('id')
        ->all();
    expect($visibleIds)->toBe([101, 102]);
});

it('provides O(1) cache invalidation via catalogRevision and throws ConsistencyException if revision changes during all read attempts', function (): void {
    $source = new TestDynamicRoleSource;
    $source->allowedProjects = [1];
    $panel = compileDynamicRolePanel($source);

    $azguard = app(AzGuard::class);
    $user = W::subject();
    $clientOne = VisibilityClient::query()->findOrFail(101);

    // First evaluation reads from source once and caches under rev-1.
    expect($azguard->panel('admin')->for($user)->hasPermission('orders.view', $clientOne))->toBeTrue()
        ->and($source->grantReads)->toBe(1);

    // Next request scope with identical catalogRevision and scope hits cached permission set (0 new grant reads).
    app()->forgetScopedInstances();
    expect($azguard->panel('admin')->for($user)->hasPermission('orders.view', $clientOne))->toBeTrue()
        ->and($source->grantReads)->toBe(1);

    // O(1) catalogRevision bump immediately misses cache and reloads updated grants cleanly.
    $source->allowedProjects = [2];
    $source->revision = 'rev-2';
    app()->forgetScopedInstances();

    expect($azguard->panel('admin')->for($user)->hasPermission('orders.view', $clientOne))->toBeFalse()
        ->and($source->grantReads)->toBe(2);

    // Mutating catalogRevision mid-read across all 3 attempts fences both scalar check and Visibility::visibleTo().
    $source->revision = 'rev-race-vis';
    $source->mutateRevisionMidRead = true;
    app()->forgetScopedInstances();

    $visibilityError = null;

    try {
        app(Visibility::class)->visibleTo($panel, VisibilityClient::query(), $user, 'orders.view');
    } catch (VisibilityNotSupportedException $caught) {
        $visibilityError = $caught;
    }

    expect($visibilityError)->toBeInstanceOf(VisibilityNotSupportedException::class)
        ->and($visibilityError?->reason)->toBe('consistency_error')
        ->and($visibilityError?->component)->toBe(ConsistencyException::class);

    $source->revision = 'rev-race-scalar';
    $source->mutateRevisionMidRead = true;
    app()->forgetScopedInstances();

    $decision = app(AzGuard::class)->panel('admin')->for($user)->decide('orders.view', $clientOne);
    expect($decision->allowed())->toBeFalse()
        ->and($decision->reason->value)->toBe('consistency_error');
});

it('publishes grants under the exact catalogRevision verified by fenced() even if revision bumps before publication', function (): void {
    $racingSource = new TestDynamicRoleSource;
    $racingSource->bumpAfterRevisionCalls = 4;
    $racingSource->allowedProjects = [1];
    compileDynamicRolePanel($racingSource);

    $azguard = app(AzGuard::class);
    $user = W::subject();
    $clientOne = VisibilityClient::query()->findOrFail(101);

    // Call 1: cache lookup key ('rev-1'), Call 2: fenced pre-read ('rev-1'), Call 3: fenced post-read ('rev-1').
    // A bump occurring immediately after fenced() verification must NOT publish rev-1 grants under rev-2.
    expect($azguard->panel('admin')->for($user)->hasPermission('orders.view', $clientOne))->toBeTrue()
        ->and($racingSource->grantReads)->toBe(1);

    // Next request sees rev-2 (where project 1 was revoked) and MUST miss cache and deny.
    app()->forgetScopedInstances();
    expect($azguard->panel('admin')->for($user)->hasPermission('orders.view', $clientOne))->toBeFalse()
        ->and($racingSource->grantReads)->toBe(2);
});

it('resolves catalog revisions separately for scopes sharing one batch attempt', function (): void {
    $source = new TestDynamicRoleSource;
    $source->allowedProjects = [1, 2];
    $source->projectRevisions = ['1' => 7, '2' => 7];
    [, $panel, $engine] = W::compile(new VisibilitySource, static fn (PanelBuilder $builder): PanelBuilder => $builder->cache('array'), extra: [$source]);
    $permission = PermissionKey::of('admin', 'orders.view');
    $one = AccessRequest::for(W::subject(), $permission)->inScope(W::scope(1));
    $two = AccessRequest::for(W::subject(), $permission)->inScope(W::scope(2));

    expect($engine->decide($panel, $two)->reason)->toBe(DecisionReason::Granted);
    $source->projectRevisions['2'] = 8;
    $source->allowedProjects = [1];

    $set = $engine->decideMany([$one, $two]);
    expect($set->get(0)->reason)->toBe(DecisionReason::Granted)
        ->and($set->get(1)->reason)->toBe(DecisionReason::NotGranted)
        ->and($source->grantReads)->toBe(3);

    expect($engine->decide($panel, $one)->reason)->toBe(DecisionReason::Granted)
        ->and($engine->decide($panel, $two)->reason)->toBe(DecisionReason::NotGranted)
        ->and($source->grantReads)->toBe(3);
});
