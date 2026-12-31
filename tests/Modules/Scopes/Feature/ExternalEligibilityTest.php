<?php

declare(strict_types=1);

use AzGuard\Context\AssignmentScopePhase;
use AzGuard\Context\AssignmentScopeRuntime;
use AzGuard\Contracts\Scopes\ResolvedAssignmentScope;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Scopes\Contracts\AssignmentScopeAccessAdapter;
use AzGuard\Scopes\Internal\ScopeEligibility;
use AzGuard\Scopes\ScopesPlugin;
use AzGuard\Tests\Fixtures\Authorization\GeneratedSource;
use AzGuard\Tests\Modules\Scopes\Fixtures\EligibilityExternalAdapter;
use AzGuard\Tests\Modules\Scopes\Fixtures\ScopeWorld;
use AzGuard\Tests\Modules\Scopes\Fixtures\StoreScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

afterEach(fn () => Relation::morphMap([], false));

it('runs external scalar eligibility after structural resolution without a query model', function (bool $allowed): void {
    $adapter = new EligibilityExternalAdapter(static fn (): bool => $allowed);
    $definition = new StoreScope;
    $source = new GeneratedSource(direct: [ScopeWorld::grant(ScopeWorld::scope(context: 1))]);
    [$engine, $panel, $request] = ScopeWorld::compile($source, definition: $definition, configure: fn (PanelBuilder $p) => $p->plugins([ScopesPlugin::inherit($definition)->accessAdapter('store', $adapter)]));
    $decision = $engine->decide($panel, $request->inScope(ScopeWorld::scope(context: 1)), ActorRef::system('worker'));
    expect($decision->allowed())->toBe($allowed)->and($definition->resolves)->toBe(1)->and($adapter->observed)->toHaveCount($allowed ? 2 : 1);
    $common = $adapter->observed[0];
    expect($common->role)->toBeNull()->and($common->grant)->toBeNull()->and($common->phase)->toBe(AssignmentScopePhase::Access)
        ->and($common->subject->id())->toBe('1')->and($common->user?->getKey())->toBe(1)->and($common->actorModel)->toBeNull();

    if (! $allowed) {
        expect($decision->reason)->toBe(DecisionReason::AssignmentScopeIneligible)->and($source->grantReads)->toBe(0);
    } else {
        expect($adapter->observed[1]->grant)->toBe($source->direct[0]);
    }
})->with([true, false]);

it('does not call external eligibility for unknown foreign owner or foreign identity', function (string $case): void {
    $adapter = new EligibilityExternalAdapter;
    $definition = new StoreScope;
    $source = new GeneratedSource;
    [$engine, $panel, $request] = ScopeWorld::compile($source, definition: $definition, configure: fn (PanelBuilder $p) => $p->plugins([ScopesPlugin::inherit($definition)->accessAdapter('store', $adapter)]));
    $scope = match ($case) {
        'owner' => ScopeWorld::scope(context: 2),
        'missing' => AccessScope::in(ScopeWorld::scope()->tenant, AssignmentScopeRef::of('store', 99)),
        default => AccessScope::in(ScopeWorld::scope()->tenant, AssignmentScopeRef::of('foreign', 1)),
    };
    expect($engine->decide($panel, $request->inScope($scope))->allowed())->toBeFalse()->and($adapter->observed)->toBe([]);
})->with(['owner', 'missing', 'foreign']);

it('fails closed on external exceptions without broad query fallback', function (): void {
    $adapter = new EligibilityExternalAdapter(static function (): bool {
        throw new RuntimeException('remote refused');
    });
    $definition = new StoreScope;
    [$engine, $panel, $request] = ScopeWorld::compile(new GeneratedSource, definition: $definition, configure: fn (PanelBuilder $p) => $p->plugins([ScopesPlugin::inherit($definition)->accessAdapter('store', $adapter)]));
    expect($engine->decide($panel, $request->inScope(ScopeWorld::scope(context: 1)))->reason)->toBe(DecisionReason::AssignmentScopeFilterError);
});

it('resolves the external adapter class at each operation with live inputs', function (): void {
    $created = 0;
    app()->bind(EligibilityExternalAdapter::class, function () use (&$created): EligibilityExternalAdapter {
        $created++;

        return new EligibilityExternalAdapter(static fn ($ref, AssignmentScopeRuntime $runtime): bool => $runtime->subject->id() === '1');
    });
    $definition = new StoreScope;
    $source = new GeneratedSource(direct: [ScopeWorld::grant(ScopeWorld::scope(context: 1))]);
    [$engine, $panel, $request] = ScopeWorld::compile($source, definition: $definition, configure: fn (PanelBuilder $p) => $p->plugins([ScopesPlugin::inherit($definition)->accessAdapter('store', EligibilityExternalAdapter::class)]));
    expect($created)->toBe(0);
    for ($i = 0; $i < 2; $i++) {
        expect($engine->decide($panel, $request->inScope(ScopeWorld::scope(context: 1)))->allowed())->toBeTrue();
    }
    expect($created)->toBe(4);
});

it('skips external scope eligibility for contributions that do not cover the requested permission', function (): void {
    $adapter = new EligibilityExternalAdapter(static function ($ref, AssignmentScopeRuntime $runtime): bool {
        if ($runtime->grant instanceof Grant && $runtime->grant->pattern->local() === 'inventory.view') {
            throw new RuntimeException('unrelated grant must not hit scope adapter');
        }

        return true;
    });
    $definition = new StoreScope;
    $scope = ScopeWorld::scope(context: 1);
    $unrelated = Grant::of(PermissionPattern::of('admin', 'inventory.view'), 'generated', $scope);
    $matching = ScopeWorld::grant($scope);
    $source = new GeneratedSource(direct: [$unrelated, $matching]);
    [$engine, $panel, $request] = ScopeWorld::compile($source, definition: $definition, configure: fn (PanelBuilder $p) => $p->plugins([ScopesPlugin::inherit($definition)->accessAdapter('store', $adapter)]));

    $decision = $engine->decide($panel, $request->inScope($scope));
    $batch = $engine->decideMany([$request->inScope($scope)]);

    expect($decision->allowed())->toBeTrue()
        ->and($batch->get(0)->allowed())->toBeTrue()
        ->and(array_map(static fn (AssignmentScopeRuntime $r): ?string => $r->grant instanceof Grant ? $r->grant->pattern->local() : null, $adapter->observed))
        ->toBe([null, 'orders.view', null, 'orders.view']);
});

it('groups compatible access checks into one adapter allowsMany call per runtime group', function (): void {
    $calls = [];
    $adapter = new class($calls) implements AssignmentScopeAccessAdapter
    {
        /** @param list<array{subject: string, grant: ?int, refs: list<string>}> $calls */
        public function __construct(public array &$calls) {}

        public function allows(AssignmentScopeRef $ref, AssignmentScopeRuntime $runtime): bool
        {
            throw new RuntimeException('allowsMany should be used');
        }

        public function allowsMany(array $refs, AssignmentScopeRuntime $runtime): array
        {
            $this->calls[] = [
                'subject' => $runtime->subject->key(),
                'grant' => $runtime->grant === null ? null : spl_object_id($runtime->grant),
                'refs' => array_map(static fn (AssignmentScopeRef $r): string => $r->key(), $refs),
            ];
            $out = [];
            foreach ($refs as $ref) {
                $out[$ref->key()] = in_array($ref->id(), ['1', '3', '5'], true);
            }

            return $out;
        }

        public function constrain(Builder $contextQuery, AssignmentScopeRuntime $runtime): Builder
        {
            return $contextQuery;
        }
    };

    $definition = new StoreScope;
    [, $panel] = ScopeWorld::compile(new GeneratedSource, definition: $definition, configure: fn (PanelBuilder $p) => $p->plugins([ScopesPlugin::inherit($definition)->accessAdapter('store', $adapter)]));
    $now = new DateTimeImmutable('2026-10-05T12:00:00Z');
    $subject1 = SubjectRef::of('user', 1);
    $subject2 = SubjectRef::of('user', 2);
    $grantA = ScopeWorld::grant(ScopeWorld::scope(context: 1));
    $grantB = ScopeWorld::grant(ScopeWorld::scope(context: 2));

    $checks = [];
    foreach ([1, 2, 3, 4, 5] as $id) {
        $scope = ScopeWorld::scope(context: $id);
        $runtime = new AssignmentScopeRuntime($panel, $scope, $subject1, null, null, null, null, null, $now, AssignmentScopePhase::Access);
        $checks[] = [$runtime, new ResolvedAssignmentScope($scope->context, $scope->tenant)];
    }
    // Distinct subject stays in its own group.
    $scope1 = ScopeWorld::scope(context: 1);
    $checks[] = [new AssignmentScopeRuntime($panel, $scope1, $subject2, null, null, null, null, null, $now, AssignmentScopePhase::Access), new ResolvedAssignmentScope($scope1->context, $scope1->tenant)];
    // Distinct grants stay in separate groups.
    $checks[] = [new AssignmentScopeRuntime($panel, $scope1, $subject1, null, null, $grantA, null, null, $now, AssignmentScopePhase::Access), new ResolvedAssignmentScope($scope1->context, $scope1->tenant)];
    $scope2 = ScopeWorld::scope(context: 2);
    $checks[] = [new AssignmentScopeRuntime($panel, $scope2, $subject1, null, null, $grantB, null, null, $now, AssignmentScopePhase::Access), new ResolvedAssignmentScope($scope2->context, $scope2->tenant)];

    $answers = (new ScopeEligibility(app()))->allowsMany($checks);

    expect($answers)->toBe([true, false, true, false, true, true, true, false])
        ->and($calls)->toHaveCount(4)
        ->and($calls[0]['refs'])->toBe(['store:1', 'store:2', 'store:3', 'store:4', 'store:5'])
        ->and($calls[1]['subject'])->toBe('user:2')
        ->and($calls[2]['grant'])->toBe(spl_object_id($grantA))
        ->and($calls[3]['grant'])->toBe(spl_object_id($grantB));
});
