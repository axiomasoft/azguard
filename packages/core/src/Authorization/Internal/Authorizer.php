<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Authorization\Internal\Pipeline\AccessPipeline;
use AzGuard\Authorization\Internal\Pipeline\Stages\AuthorityStage;
use AzGuard\Authorization\Internal\Pipeline\Stages\PrepareStage;
use AzGuard\Authorization\Internal\Pipeline\Trace;
use AzGuard\Authorization\Visibility;
use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Catalog\Internal\RoleCompiler;
use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Events\Access\AccessDecided;
use AzGuard\Events\Internal\EventObservers;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Exceptions\Authorization\DecisionSetTooLargeException;
use AzGuard\Exceptions\Authorization\RecursionDetectedException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\ConflictingPanelException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Decision\DecisionSet;
use AzGuard\Kernel\Decision\Explanation;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\PatternMatcher;
use AzGuard\Kernel\Permissions\PermissionSet;
use AzGuard\Panels\Internal\PanelResolver;
use AzGuard\Panels\Panel;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tenancy\Internal\TenantMembershipRestriction;
use Closure;
use DateTimeImmutable;
use Fiber;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Throwable;
use UnitEnum;

/** @phpstan-import-type CompiledRole from RoleCompiler */
#[Internal]
final class Authorizer
{
    /** @var array<string,true> */
    private array $active = [];

    public function __construct(private readonly PrepareStage $prepare, private readonly AccessPipeline $pipeline, private readonly AuthorityStage $authority, private readonly PanelResolver $resolver, private readonly BatchEvaluation $batch, private readonly TenantMembershipRestriction $membership, private readonly AzGuardConfig $config) {}

    /** @internal Joint host work on the panel's authority connection.
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withinAuthorityTransaction(Panel $panel, Closure $callback): mixed
    {
        $writer = $panel->writerSource();

        if (! $writer instanceof DatabaseSource) {
            throw InvalidConfigurationException::failing('authority_transaction', 'Joint authority work requires a DatabaseSource writer.');
        }

        return $writer->withinAuthorityTransaction($panel, $callback);
    }

    public function isSuperAdmin(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false): bool
    {
        $key = IdentityCodec::compose([$panel->id(), $subject->type(), $subject->id(), 'superadmin.qualify', $scope->tenant->key(), $scope->context->key(), (string) (Fiber::getCurrent() === null ? 0 : spl_object_id(Fiber::getCurrent()))]);

        if (isset($this->active[$key])) {
            throw new RecursionDetectedException('Recursive super-admin qualification of the same panel, subject and scope.');
        }
        $this->active[$key] = true;

        try {
            $now = Carbon::now('UTC')->toDateTimeImmutable();
            $trace = new Trace(false);
            [$request, $catalog, $frame, $denial] = $this->prepare->prepareSuperAdmin($panel, $subject, $scope, $trace, $now, $model, $primaryRequested);

            if ($denial !== null) {
                return false;
            }

            try {
                [$frame, , $denial] = $this->authority->qualify($request, $frame, $catalog, $trace);
                $frame = $frame->readAttempt?->confirm($frame) ?? $frame;

                return $denial === null && $frame->qualifiedSuperAdmin;
            } catch (Throwable $error) {
                $trace->error('state', $error instanceof ConsistencyException ? 'consistency_error' : 'source_error', 'sources', $error);

                return false;
            }
        } finally {
            unset($this->active[$key]);
        }
    }

    /**
     * The roles the subject holds in the scope: the role contributions that qualify there, the same way as for
     * `isSuperAdmin()`, each once in the order of the sources. Not a decision: `decide()` stays the answer to a check.
     *
     * @return list<RoleKey>
     */
    public function roles(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false, bool $modelResolved = false): array
    {
        $roles = [];
        foreach ($this->qualified($panel, $subject, $scope, $model, $primaryRequested, $modelResolved)[0] as [$item]) {
            if ($item instanceof RoleContribution) {
                $roles[$item->role->full()] ??= $item->role;
            }
        }

        return array_values($roles);
    }

    /**
     * The Grants permissions of the catalog of the tenant that the qualified contributions in the scope assign:
     * roles expanded by their code definitions, direct grants and grants to all; a super-admin role assigns every
     * Grants permission. PolicyOnly permissions are never in the set. Names are in byte order; the set is valid until
     * the earliest expiry of a contribution that adds to it. Not a decision: restrictions, policies and membership are applied by `decide()`.
     */
    public function permissionSet(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false): PermissionSet
    {
        [$qualified, $catalog] = $this->qualified($panel, $subject, $scope, $model, $primaryRequested);
        $grants = [];
        foreach ($catalog->all() as $local => $definition) {
            if ($definition->authority === PermissionAuthority::Grants) {
                $grants[] = $local;
            }
        }
        $assignable = array_fill_keys($grants, true);
        $held = [];
        $until = null;
        foreach ($qualified as [$item, $role]) {
            $everything = $item instanceof RoleContribution && $role !== null && $role['super_admin'];
            $patterns = $item instanceof Grant ? [$item->pattern->local()] : ($role['permissions'] ?? []);
            $covered = $everything ? $grants : [];
            // An exact pattern covers only itself: a lookup. Only wildcards are matched against the catalog. Patterns
            // come from grant values and compiled roles and catalog keys from definitions, all validated already.
            foreach ($everything ? [] : $patterns as $pattern) {
                if (! str_ends_with($pattern, '*')) {
                    if (isset($assignable[$pattern])) {
                        $covered[] = $pattern;
                    }

                    continue;
                }
                foreach ($grants as $local) {
                    if (PatternMatcher::coversValidated($pattern, $local)) {
                        $covered[] = $local;
                    }
                }
            }
            $adds = $covered !== [];
            foreach ($covered as $local) {
                $held[$local] = true;
            }

            if ($adds && $item->expiresAt !== null && ($until === null || $item->expiresAt < $until)) {
                $until = $item->expiresAt;
            }
        }

        $held = array_keys($held);
        sort($held, SORT_STRING);

        return PermissionSet::of(array_map(static fn (string $local): PermissionPattern => PermissionPattern::of($panel->id(), $local), $held), $until);
    }

    /**
     * Qualified contributions of the subject in the scope through the super-admin preparation and qualification; a
     * refusal of the scope, a source error or a changing read leaves none, as `isSuperAdmin()` answers false.
     *
     * @return array{list<array{Grant|RoleContribution, CompiledRole|null}>, PanelCatalog}
     */
    private function qualified(Panel $panel, SubjectRef $subject, AccessScope $scope, ?Model $model = null, bool $primaryRequested = false, bool $modelResolved = false): array
    {
        $key = IdentityCodec::compose([$panel->id(), $subject->type(), $subject->id(), 'contributions.qualify', $scope->tenant->key(), $scope->context->key(), (string) (Fiber::getCurrent() === null ? 0 : spl_object_id(Fiber::getCurrent()))]);

        if (isset($this->active[$key])) {
            throw new RecursionDetectedException('Recursive qualification of the same panel, subject and scope.');
        }
        $this->active[$key] = true;

        try {
            $now = Carbon::now('UTC')->toDateTimeImmutable();
            $trace = new Trace(false);
            [$request, $catalog, $frame, $denial] = $this->prepare->prepareSuperAdmin($panel, $subject, $scope, $trace, $now, $model, $primaryRequested, $modelResolved);

            if ($denial !== null) {
                return [[], $catalog];
            }

            try {
                if ($catalog->isDynamic() && $frame->readAttempt !== null) {
                    $catalog = $frame->readAttempt->catalog();
                    $frame = $frame->withDynamicRead();
                }
                [$frame, $qualified, $denial] = $this->authority->qualifiedContributions($request, $frame, $catalog, $trace);
                $frame->readAttempt?->confirm($frame);

                return [$denial === null ? $qualified : [], $catalog];
            } catch (Throwable $error) {
                $trace->error('state', $error instanceof ConsistencyException ? 'consistency_error' : 'source_error', 'sources', $error);

                return [[], $catalog];
            }
        } finally {
            unset($this->active[$key]);
        }
    }

    /**
     * @internal The scope a request of the subject takes in the panel together with the resolved subject model: the
     * given scope or tenant, otherwise the ambient scope of the panel and its tenant and assignment scope resolvers,
     * as for a decision. Null when the scope boundary refuses it, the subject is not a member of its tenant, or an
     * input fails. Scope membership is a restriction of the decisions inside the scope.
     *
     * @return array{AccessScope, ?Model}|null
     */
    public function admission(Panel $panel, SubjectRef $subject, AccessScope|TenantRef|null $scope = null, ?Model $model = null): ?array
    {
        $request = AccessRequest::for($subject, PermissionKey::of($panel->id(), 'superadmin.qualify'));
        $request = match (true) {
            $scope instanceof AccessScope => $request->inScope($scope),
            $scope instanceof TenantRef => $request->inTenant($scope),
            default => $request,
        };

        if ($model !== null) {
            $request = $request->withSubjectModel($model);
        }

        try {
            [, , $frame, $denial] = $this->prepare->inputs($panel, $request, null, new Trace(false), qualificationOnly: true);

            if ($denial !== null || $this->membership->check($request, $frame)->denied()) {
                return null;
            }

            return [$frame->scope(), $frame->subjectModel()];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @internal The scope a request of the subject takes in the panel: the given one, otherwise the ambient scope of
     * the panel and its tenant and assignment scope resolvers, as for a decision. Null when the scope boundary refuses
     * it, the subject is not a member of its tenant, or an input fails. Scope membership is a restriction of the decisions inside the scope.
     */
    public function admissionScope(Panel $panel, SubjectRef $subject, AccessScope|TenantRef|null $scope = null, ?Model $model = null): ?AccessScope
    {
        return $this->admission($panel, $subject, $scope, $model)[0] ?? null;
    }

    /**
     * @internal Whether the subject holds at least one qualifying role in the admitted scope, or (only when the
     * admitted context is global) in at least one eligible assignment scope of the tenant. Caller must already have
     * verified tenant membership for `$scope->tenant` via `admission()` / `admissionScope()`.
     */
    public function hasQualifyingRole(
        Panel $panel,
        SubjectRef $subject,
        AccessScope $scope,
        ?Model $model = null,
        bool $modelResolved = false,
        bool $primaryRequested = false,
    ): bool {
        if ($this->roles($panel, $subject, $scope, $model, $primaryRequested, $modelResolved) !== []) {
            return true;
        }

        if (! $scope->context->isGlobal() || ($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) === AssignmentScopeMode::None) {
            return false;
        }

        /** @var array<string, AssignmentScopeRef> $candidates */
        $candidates = [];

        foreach (array_keys($panel->scopeDefinitions()) as $type) {
            foreach ($this->roleScopes($panel, $subject, $scope->tenant, $type, $model, $modelResolved) ?? [] as $context) {
                $candidates[$context->key()] = $context;
            }
        }

        if ($candidates === []) {
            return false;
        }

        return $this->hasRoleInScopes($panel, $subject, $scope->tenant, array_values($candidates), $model, $modelResolved, $primaryRequested);
    }

    /**
     * @param  non-empty-list<AssignmentScopeRef>  $contexts
     */
    private function hasRoleInScopes(
        Panel $panel,
        SubjectRef $subject,
        TenantRef $tenant,
        array $contexts,
        ?Model $model,
        bool $modelResolved,
        bool $primaryRequested,
    ): bool {
        $batch = new BatchInputs;

        try {
            $now = Carbon::now('UTC')->toDateTimeImmutable();

            if ($modelResolved) {
                $batch->seedSubject($panel, $subject, $model);
            }

            /** @var list<array{Panel, AccessRequest}> $requests */
            $requests = [];

            foreach ($contexts as $context) {
                $request = AccessRequest::for($subject, PermissionKey::of($panel->id(), 'superadmin.qualify'))
                    ->inScope(AccessScope::in($tenant, $context));

                if ($model !== null) {
                    $request = $request->withSubjectModel($model);
                }

                if ($primaryRequested) {
                    $request = $request->onPrimary();
                }

                $requests[] = [$panel, $request];
            }

            if (! $modelResolved) {
                $batch->loadSubjects($requests, null);
            }

            /** @var list<array{request: AccessRequest, catalog: PanelCatalog, definition: ?PermissionDefinition, frame: EvaluationFrame, trace: Trace}> $raw */
            $raw = [];
            /** @var list<array{AccessRequest, EvaluationFrame}> $witnesses */
            $witnesses = [];

            foreach ($requests as [, $request]) {
                $trace = new Trace(false);

                try {
                    [$catalog, $definition, $frame, $denial] = $this->prepare->inputs($panel, $request, null, $trace, $now, $batch, qualificationOnly: true);
                } catch (Throwable) {
                    continue;
                }

                if ($denial !== null) {
                    continue;
                }

                $raw[] = ['request' => $request, 'catalog' => $catalog, 'definition' => $definition, 'frame' => $frame, 'trace' => $trace];
                $witnesses[] = [$request, $frame];
            }

            if ($raw === []) {
                return false;
            }

            $batch->loadScopes($witnesses);

            /** @var list<array{request: AccessRequest, catalog: PanelCatalog, frame: EvaluationFrame, trace: Trace}> $eligible */
            $eligible = [];
            /** @var array<int, ReadAttempt> $attempts */
            $attempts = [];
            /** @var array<int, array<string, AccessScope>> $attemptScopes */
            $attemptScopes = [];
            /** @var list<array{AccessRequest, EvaluationFrame}> $consuming */
            $consuming = [];

            foreach ($raw as $entry) {
                try {
                    [$catalog, , $frame, $denial] = $this->prepare->complete(
                        $entry['request'],
                        $entry['catalog'],
                        $entry['definition'],
                        $entry['frame'],
                        null,
                        $entry['trace'],
                        $batch,
                    );
                } catch (Throwable) {
                    continue;
                }

                if ($denial !== null) {
                    continue;
                }

                $eligible[] = ['request' => $entry['request'], 'catalog' => $catalog, 'frame' => $frame, 'trace' => $entry['trace']];
                $attempt = $frame->readAttempt;

                if ($attempt !== null) {
                    $id = spl_object_id($attempt);
                    $attempts[$id] = $attempt;
                    foreach ($frame->sourceScopes() as $sourceScope) {
                        $attemptScopes[$id][IdentityCodec::compose([$sourceScope])] = $sourceScope;
                    }
                    $consuming[] = [$entry['request'], $frame];
                }
            }

            if ($eligible === []) {
                return false;
            }

            foreach ($attempts as $id => $attempt) {
                $attempt->batch(array_values($attemptScopes[$id] ?? []));
            }

            if ($consuming !== []) {
                ReadAttempt::readMany($consuming);
            }

            $this->batch->seedRoleWitnesses($eligible);

            foreach ($eligible as ['request' => $request, 'catalog' => $catalog, 'frame' => $frame, 'trace' => $trace]) {
                $scope = $frame->scope();
                $key = IdentityCodec::compose([$panel->id(), $subject->type(), $subject->id(), 'contributions.qualify', $scope->tenant->key(), $scope->context->key(), (string) (Fiber::getCurrent() === null ? 0 : spl_object_id(Fiber::getCurrent()))]);

                if (isset($this->active[$key])) {
                    throw new RecursionDetectedException('Recursive qualification of the same panel, subject and scope.');
                }
                $this->active[$key] = true;

                try {
                    if ($catalog->isDynamic() && $frame->readAttempt !== null) {
                        $catalog = $frame->readAttempt->catalog();
                        $frame = $frame->withDynamicRead();
                    }
                    [$frame, $qualified, $denial] = $this->authority->qualifiedContributions($request, $frame, $catalog, $trace);
                    $frame->readAttempt?->confirm($frame);

                    if ($denial === null) {
                        foreach ($qualified as [$item]) {
                            if ($item instanceof RoleContribution) {
                                return true;
                            }
                        }
                    }
                } catch (Throwable $error) {
                    $trace->error('state', $error instanceof ConsistencyException ? 'consistency_error' : 'source_error', 'sources', $error);
                } finally {
                    unset($this->active[$key]);
                }
            }

            return false;
        } finally {
            $batch->close();
        }
    }

    /**
     * @internal Assignment scopes of one type of the tenant in which a source holds a role assignment of the subject.
     * A prefilter of raw witnesses, never an answer: each scope is qualified again on its own. Null when a source
     * cannot select assignment scopes or fails.
     *
     * @return list<AssignmentScopeRef>|null
     */
    public function roleScopes(Panel $panel, SubjectRef $subject, TenantRef $tenant, string $type, ?Model $model = null, bool $modelResolved = false): ?array
    {
        $now = Carbon::now('UTC')->toDateTimeImmutable();

        try {
            [$request, , $frame, $denial] = $this->prepare->prepareSuperAdmin($panel, $subject, AccessScope::in($tenant), new Trace(false), $now, $model, subjectResolved: $modelResolved);

            if ($denial !== null || $frame->readAttempt === null) {
                return null;
            }
            $scopes = [];
            foreach ($frame->readAttempt->selections($request, $frame, $type) as [, $item]) {
                if ($item instanceof RoleContribution && ! $item->scope->context->isGlobal()) {
                    $scopes[$item->scope->context->key()] = $item->scope->context;
                }
            }
            $frame->readAttempt->confirm($frame);

            return array_values($scopes);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{Panel, PermissionKey} */
    public function resolve(Model|SubjectRef $subject, UnitEnum|string $permission, ?string $panel = null): array
    {
        $resolved = $this->resolver->resolve($subject, $permission, $panel);

        return [$resolved['panel'], $resolved['key'] ?? throw InvalidConfigurationException::failing('permission', 'A permission key is required.')];
    }

    /**
     * @param  list<AccessRequest>  $requests
     *
     * @throws DecisionSetTooLargeException when the requests name more distinct subjects than decision_sets.max_subjects
     */
    public function decideMany(array $requests, ?ActorRef $actor = null): DecisionSet
    {
        $subjects = [];
        foreach ($requests as $request) {
            $subjects[$request->subject()->type()."\0".$request->subject()->id()] = true;
        }

        if (count($subjects) > $this->config->maxSetSubjects()) {
            throw new DecisionSetTooLargeException(count($subjects), $this->config->maxSetSubjects());
        }
        $selected = [];
        foreach ($requests as $request) {
            [$panel] = $this->resolve($request->subject(), $request->permission()->full());
            $key = $this->operationKey($panel, $request);

            if (isset($this->active[$key])) {
                throw new RecursionDetectedException('Recursive authorization of the same panel, subject, permission and scope.');
            }
            $selected[] = [$panel, $request];
        }

        $now = Carbon::now('UTC')->toDateTimeImmutable();
        $set = $this->batch->evaluate($selected, $actor, $now,
            enter: function (Panel $panel, AccessRequest $request): void {
                $key = $this->operationKey($panel, $request);

                if (isset($this->active[$key])) {
                    throw new RecursionDetectedException('Recursive authorization of the same panel, subject, permission and scope.');
                }
                $this->active[$key] = true;
            },
            leave: function (Panel $panel, AccessRequest $request): void {
                unset($this->active[$this->operationKey($panel, $request)]);
            });
        foreach ($selected as $i => [$panel, $request]) {
            $this->trace($panel, $request, $set->get($i), $actor, $now);
        }

        return $set;
    }

    private function operationKey(Panel $panel, AccessRequest $request): string
    {
        return IdentityCodec::compose([$panel->id(), $request->subject()->type(), $request->subject()->id(), $request->permission()->full(), ($request->tenant() ?? TenantRef::global())->key(), ($request->context() ?? AssignmentScopeRef::global())->key(), (string) (Fiber::getCurrent() === null ? 0 : spl_object_id(Fiber::getCurrent()))]);
    }

    public function decide(Panel $panel, AccessRequest $request, ?ActorRef $actor = null): Decision
    {
        return $this->evaluate($panel, $request, $actor)[0];
    }

    /** @template TModel of Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function visibleTo(Panel $panel, Builder $query, Model|SubjectRef|null $subject, UnitEnum|string $permission, ?AccessScope $scope = null): Builder
    {
        return $panel->sourceContainer()->make(Visibility::class)->visibleTo($panel, $query, $subject, $permission, $scope);
    }

    /** @internal Fixed clock for one bounded evaluation. */
    public function decideAt(Panel $panel, AccessRequest $request, DateTimeImmutable $now): Decision
    {
        return $this->evaluate($panel, $request, now: $now)[0];
    }

    public function explain(Panel $panel, AccessRequest $request, ?ActorRef $actor = null): Explanation
    {
        [$decision, $trace, $now] = $this->evaluate($panel, $request, $actor, diagnostic: true);

        return new Explanation($decision, $trace->steps(), $now, $request->subject(), $trace->resource());
    }

    /** @return array{Decision, Trace, DateTimeImmutable} */
    private function evaluate(Panel $panel, AccessRequest $request, ?ActorRef $actor = null, bool $diagnostic = false, ?DateTimeImmutable $now = null): array
    {
        if ($panel->id() !== $request->permission()->panel()) {
            throw new ConflictingPanelException('The selected panel differs from the request permission panel.');
        }
        $key = $this->operationKey($panel, $request);

        if (isset($this->active[$key])) {
            throw new RecursionDetectedException('Recursive authorization of the same panel, subject, permission and scope.');
        }
        $this->active[$key] = true;

        try {
            $now ??= Carbon::now('UTC')->toDateTimeImmutable();
            // One preparation, one consistent read of the sources, one evaluation: nothing here runs twice.
            $trace = new Trace($diagnostic || $request->isTraced(), diagnostic: $diagnostic);
            [$catalog,$definition,$frame,$denial] = $this->prepare->prepare($panel, $request, $actor, $trace, $now);
            $decision = $this->pipeline->evaluate($request, $frame, $catalog, $definition, $trace, $denial);
            $trace->finish();
            $this->trace($panel, $request, $decision, $actor, $now);

            return [$decision, $trace, $now];
        } finally {
            unset($this->active[$key]);
        }
    }

    /**
     * Publishes the decision when the panel traces decisions; otherwise nothing is built or dispatched. A decision
     * made inside a transaction the package holds open waits for its commit; a failing listener is reported and the
     * decision stands. The test kit watches the decisions of a panel that does not trace: it receives the event and the
     * dispatcher does not.
     */
    private function trace(Panel $panel, AccessRequest $request, Decision $decision, ?ActorRef $actor, DateTimeImmutable $now): void
    {
        $observers = $panel->sourceContainer()->make(EventObservers::class);
        $traced = $panel->settings()->traceDecisions();

        if (! $traced && ! $observers->active()) {
            return;
        }
        $event = new AccessDecided(
            eventId: strtolower((string) Str::ulid()), occurredAt: $now, panel: $panel->id(), tenant: $decision->scope->tenant, actor: $actor,
            correlationId: strtolower((string) Str::ulid()), state: $decision->state, subject: $request->subject(), permission: $request->permission(),
            context: $decision->scope->context, effect: $decision->effect, reason: $decision->reason, component: $decision->component,
        );
        $deliver = static function () use ($event, $observers, $traced, $panel): void {
            $observers->observe($event);

            if (! $traced) {
                return;
            }

            try {
                $panel->sourceContainer()->make(Dispatcher::class)->dispatch($event);
            } catch (Throwable $error) {
                report($error);
            }
        };
        $writer = $panel->writerSource();

        if (! $writer instanceof DatabaseSource || ! $writer->afterAuthorityCommit($deliver)) {
            $deliver();
        }
    }
}
