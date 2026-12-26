<?php

declare(strict_types=1);

namespace AzGuard\Authorization;

use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\Authorization\Internal\ContributionQualifier;
use AzGuard\Authorization\Internal\EvaluationFrame;
use AzGuard\Authorization\Internal\ModelSubjectResolver;
use AzGuard\Authorization\Internal\Query\PredicateCompiler;
use AzGuard\Authorization\Internal\Query\ResourceContextMapping;
use AzGuard\Authorization\Internal\ReadAttempt;
use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Context\Internal\CurrentContext;
use AzGuard\Context\Internal\RequiredTenant;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Authorization\Restriction;
use AzGuard\Contracts\Scopes\MapsAssignmentScope;
use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Contracts\Scopes\ProvidesAssignmentScope;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition;
use AzGuard\Contracts\Tenancy\MapsTenant;
use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Exceptions\Changes\TenantMismatchException;
use AzGuard\Exceptions\Definitions\ConflictingPanelException;
use AzGuard\Exceptions\Definitions\SubjectNotAcceptedException;
use AzGuard\Kernel\Decision\AccessPredicate as P;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Kernel\Internal\PatternMatcher;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Policies\Internal\NativeGateBinding;
use AzGuard\Roles\BaseRole;
use AzGuard\Sources\Internal\PanelSources;
use AzGuard\Support\ModelKey;
use AzGuard\Tenancy\TenantMode;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Throwable;
use UnitEnum;

/**
 * Exact final access before aggregation or pagination. Bounded fallback checks the whole host universe.
 */
#[Api(since: '1.0')]
final readonly class Visibility
{
    #[Internal('built by the container')]
    public function __construct(private Container $container) {}

    /** @template TModel of Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function visibleTo(Panel $panel, Builder $query, Model|SubjectRef|null $subject, UnitEnum|string $permission, ?AccessScope $scope = null): Builder
    {
        if ($subject === null) {
            try {
                return (new PredicateCompiler)->constrain($query, P::deny());
            } catch (Throwable $error) {
                throw new VisibilityNotSupportedException('unsafe_host_query', $error::class);
            }
        }
        $now = Carbon::now('UTC')->toDateTimeImmutable();

        try {
            $candidate = $this->build($panel, clone $query, $subject, $permission, $scope, $now);
            $query->setQuery($candidate->getQuery())->setEagerLoads($candidate->getEagerLoads())->withoutGlobalScopes();

            return $query;
        } catch (VisibilityNotSupportedException|ConflictingPanelException|SubjectNotAcceptedException $error) {
            throw $error;
        } catch (Throwable $error) {
            // A source read that stayed inconsistent is consistency_error; nothing is retried with host inputs.
            throw new VisibilityNotSupportedException($error instanceof ConsistencyException ? 'consistency_error' : 'source_error', $error::class);
        }
    }

    /** @template TModel of Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function build(Panel $panel, Builder $query, Model|SubjectRef $subject, UnitEnum|string $permission, ?AccessScope $scope, DateTimeImmutable $now): Builder
    {
        [$request, $frame, $catalog] = $this->inputs($panel, $subject, $permission, $scope, $now);
        $sourceRead = new ReadAttempt($catalog, PanelSources::of($this->container->make(PanelRegistry::class)->recipe($panel->id()), $this->container, catalog: $catalog)->all(), $frame, publish: false);

        if (! $catalog->has($request->permission()) && $catalog->isDynamic()) {
            $catalog = $sourceRead->catalog();
        }
        $definition = $catalog->get($request->permission());
        $compiler = new PredicateCompiler;
        $mapping = $this->mapping($query, $frame, $compiler);
        $tenantPredicate = $this->tenantPredicate($query, $frame);
        $contributions = $definition->authority === PermissionAuthority::Grants ? $sourceRead->selections($request, $frame, $mapping?->definition->type()) : [];
        $frame = $sourceRead->consumedFrame($frame);
        $compiler->constrain($query, P::pass());
        // Assemble on a detached group so an unsupported sibling never mutates the caller.
        $group = $query->getModel()->newModelQuery();

        if ($mapping !== null) {
            $mapping->constrain($group, $mapping->query($request, $frame, true));
        }

        if ($tenantPredicate !== null) {
            $compiler->constrain($group, $tenantPredicate);
        }
        // Tenant membership is one fixed subject/tenant input for the entire operation.
        $declared = $panel->tenants()->membership();

        if ($declared !== null && ! $frame->scope()->tenant->isGlobal()) {
            $member = Narrow::instance(is_string($declared) ? $this->container->make($declared) : $declared, TenantMembership::class, 'tenant membership');

            if (! $member->isMember($request->subject(), $frame->scope()->tenant)) {
                $group->getQuery()->whereRaw('1 = 0');
            }
        }
        foreach ($panel->before() as $declared) {
            $hook = is_string($declared) ? $this->container->make($declared) : $declared;
            $predicate = $this->predicate($hook, $request, $frame, $query->getModel()::class);
            $predicate->assertPartition(before: true);
            $compiler->constrain($group, $predicate->outcome('pass'));
        }
        $binding = $catalog->policyBindings()[$request->permission()->local()] ?? null;
        $policy = P::policyResult(null);

        if ($binding !== null) {
            $component = $binding->kind === 'gate'
                ? $this->container->make(NativeGateBinding::class)->resolve($binding)['policy']
                : $this->container->make($binding->policy ?? throw new VisibilityNotSupportedException('policy_binding'));
            // A grants-authority policy sees the qualified grants in a scalar check; they differ per row here.
            $policy = $this->predicate($component, $request, $definition->authority === PermissionAuthority::Grants ? $frame->withRowAuthority(false) : $frame, $query->getModel()::class);
            $policy->assertPartition();
        }
        $authority = $query->getModel()->newModelQuery();

        if ($definition->authority === PermissionAuthority::Policy) {
            $compiler->constrain($authority, $policy->outcome('allow'));
            $this->restrictions($authority, $request, $frame, $compiler);
        } else {
            $branches = [];
            foreach ($contributions as [$source, $item, $everyContext]) {
                [$roleDefinition, $reason] = ContributionQualifier::qualify($source, $item, $catalog, $panel, $frame->scope()->tenant, $now);

                if ($reason !== null) {
                    continue;
                }
                $ref = $item->scope->context;
                $fixed = $everyContext;

                if ($ref->isGlobal() && $mapping !== null && ($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) === AssignmentScopeMode::Isolated && ! $fixed) {
                    continue;
                }

                if (! $ref->isGlobal() && (! $frame->scope()->context->isGlobal() && ! $ref->equals($frame->scope()->context))) {
                    continue;
                }

                $admin = $item instanceof RoleContribution && ($roleDefinition['super_admin'] ?? false);
                $covers = $item instanceof Grant ? PatternMatcher::coversValidated($item->pattern->local(), $request->permission()->local())
                    : array_filter($roleDefinition['permissions'] ?? [], static fn (string $pattern): bool => PatternMatcher::coversValidated($pattern, $request->permission()->local())) !== [];
                // Conditions and role eligibility qualify each live contribution before permission matching.
                $role = $roleDefinition === null ? null : Narrow::instance($this->container->make($roleDefinition['class']), BaseRole::class, 'role');
                $branchFrame = ($ref->isGlobal() ? $frame : $frame->withScope(AccessScope::in($frame->scope()->tenant, $ref)))->forContribution($item, $role);
                $branch = $query->getModel()->newModelQuery();

                if ($mapping !== null) {
                    $mapping->constrain($branch, $mapping->query($request, $branchFrame));
                } elseif (! $ref->isGlobal()) {
                    throw new VisibilityNotSupportedException('unexpected_scoped_witness');
                }
                $conditions = [];
                foreach ($panel->grantConditions() as $declared) {
                    $condition = is_string($declared) ? $this->container->make($declared) : $declared;
                    $conditions[] = $this->predicate($condition, $request, $branchFrame, $query->getModel()::class, $item);
                }
                $compiler->constrain($branch, P::branch($item, P::all(...$conditions)));

                if (! $admin && ! $covers) {
                    continue;
                }
                $qualified = $branchFrame->withRowAuthority($admin);
                $this->restrictions($branch, $request, $qualified, $compiler);
                $branches[] = $branch;
            }
            $this->orBranches($authority->getQuery(), array_map(static fn (Builder $branch): QueryBuilder => $branch->getQuery(), $branches));
            $compiler->constrain($authority, P::not($policy->outcome('deny')));
        }
        $group->getQuery()->addNestedWhereQuery($authority->getQuery());
        $sourceRead->confirm($frame);
        $query->getQuery()->addNestedWhereQuery($group->getQuery());

        // Context relations also contribute native constraints after predicate compilation.
        return $compiler->constrain($query, P::pass());
    }

    /** @param list<QueryBuilder> $branches */
    private function orBranches(QueryBuilder $query, array $branches): void
    {
        $or = $query->forNestedWhere();

        if ($branches === []) {
            $or->whereRaw('1 = 0');
        } elseif (count($branches) <= 16) {
            foreach ($branches as $branch) {
                $or->addNestedWhereQuery($branch, 'or');
            }
        } else {
            $halves = [array_slice($branches, 0, intdiv(count($branches), 2)), array_slice($branches, intdiv(count($branches), 2))];
            foreach ($halves as $chunk) {
                $group = $query->forNestedWhere();
                $this->orBranches($group, $chunk);
                $or->addNestedWhereQuery($group, 'or');
            }
        }
        $query->addNestedWhereQuery($or);
    }

    /** @return array{AccessRequest, EvaluationFrame, PanelCatalog} */
    private function inputs(Panel $panel, Model|SubjectRef $subject, UnitEnum|string $permission, ?AccessScope $scope, DateTimeImmutable $now): array
    {
        $subjectResolver = $this->container->make(ModelSubjectResolver::class);
        $ref = $subject instanceof Model
            ? ($panel->subjectResolver() !== null ? $subjectResolver->resolveSubject($panel, $subject) : SubjectRef::of($subject->getMorphClass(), ModelKey::of($subject)))
            : $subject;

        if (! $panel->accepts($ref)) {
            throw new SubjectNotAcceptedException('Selected panel does not accept this subject.');
        }
        $registry = $this->container->make(PanelRegistry::class);
        $catalog = $registry->catalog($panel->id());
        $key = $permission instanceof UnitEnum ? $catalog->keyOf($permission) : (str_contains($permission, ':') ? PermissionKey::parse($permission) : PermissionKey::of($panel->id(), $permission));

        if ($key->panel() !== $panel->id()) {
            throw new ConflictingPanelException('Visibility permission belongs to another panel.');
        }
        $ambient = $this->container->make(CurrentContext::class)->get($panel);

        try {
            $host = RequiredTenant::host($panel, $scope?->tenant, $ambient?->tenant);
        } catch (TenantMismatchException) {
            throw new VisibilityNotSupportedException('selected_scope');
        }

        if ($scope !== null) {
            $scope = $host !== null ? AccessScope::in($host, $scope->context) : $scope;
        } elseif ($ambient !== null) {
            $scope = $host !== null ? AccessScope::in($host, $ambient->context) : $ambient;
        } else {
            $scope = AccessScope::in($host ?? TenantRef::global());
        }

        if (($panel->tenants()->mode() === TenantMode::Required && ($scope->tenant->isGlobal() || $scope->tenant->type() !== $panel->tenants()->definition()?->type()))
            || ($panel->tenants()->mode() === TenantMode::None && ! $scope->tenant->isGlobal())
            || (! $scope->context->isGlobal() && (($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) === AssignmentScopeMode::None || $panel->scopeDefinition($scope->context->type() ?? '') === null))) {
            throw new VisibilityNotSupportedException('selected_scope');
        }
        $model = ModelSubjectResolver::given($panel, $subject, $ref) ?? $subjectResolver->resolve($panel, $ref);
        $frame = new EvaluationFrame($panel, $scope, CodeStateToken::of($panel->id(), $registry->buildId(), $registry->fingerprint($panel->id())), $now,
            ActorRef::of($ref->type(), $ref->id()), $model, $model);

        $request = AccessRequest::for($ref, $key)->inScope($scope);

        return [$model === null ? $request : $request->withSubjectModel($model), $frame, $catalog];
    }

    /** @param Builder<*> $query */
    private function mapping(Builder $query, EvaluationFrame $frame, PredicateCompiler $compiler): ?ResourceContextMapping
    {
        $panel = $frame->panel();
        $model = $query->getModel();
        $hasResourceScope = $this->hasResourceScope($panel, $model);

        if (($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) === AssignmentScopeMode::None) {
            if ($panel->tenants()->mode() === TenantMode::Required) {
                if (! $model instanceof MapsTenant || $model instanceof ProvidesAssignmentScope || $hasResourceScope) {
                    throw new VisibilityNotSupportedException('resource_owner_adapter');
                }

                return null;
            }

            if ($model instanceof ProvidesAccessScope || $model instanceof ProvidesAssignmentScope || $hasResourceScope) {
                throw new VisibilityNotSupportedException('resource_owner_adapter');
            }

            return null;
        }

        if (! $model instanceof MapsAssignmentScope
            || ($panel->tenants()->mode() === TenantMode::Required ? ! $model instanceof ProvidesAccessScope : ! $model instanceof ProvidesAssignmentScope)
            || $hasResourceScope) {
            throw new VisibilityNotSupportedException('resource_context_mapping');
        }
        $type = $model->azguardContextType();
        $definition = $panel->scopeDefinition($type);

        if (! $definition instanceof QueryableAssignmentScopeDefinition
            || (! $frame->scope()->context->isGlobal() && $frame->scope()->context->type() !== $type)) {
            throw new VisibilityNotSupportedException('resource_context_type');
        }

        return new ResourceContextMapping($query, $definition, $model->azguardContextRelation(), $this->container, $compiler);
    }

    /** @param Builder<*> $query */
    private function tenantPredicate(Builder $query, EvaluationFrame $frame): ?P
    {
        $panel = $frame->panel();

        if (($panel->scopeDeclaration()->mode ?? AssignmentScopeMode::None) !== AssignmentScopeMode::None
            || $panel->tenants()->mode() !== TenantMode::Required) {
            return null;
        }

        $model = $query->getModel();

        if (! $model instanceof MapsTenant) {
            return null;
        }

        $tenant = $frame->scope()->tenant;
        $tenantId = $tenant->id();
        $definition = $panel->tenants()->definition();

        if ($tenant->isGlobal() || $tenantId === null || $definition === null) {
            return P::deny();
        }

        $tenantModelClass = $definition->model();
        $tenantModel = new $tenantModelClass;

        if (! ModelKey::canHold($tenantModel, $tenantId)) {
            return P::deny();
        }

        $column = $model->azguardTenantColumn();

        if ($column === '') {
            throw new VisibilityNotSupportedException('resource_owner_adapter');
        }

        return P::eq($column, $tenantModel->getKeyType() === 'int' ? (int) $tenantId : $tenantId);
    }

    private function hasResourceScope(Panel $panel, Model $model): bool
    {
        return array_any(array_keys($panel->resourceScopes()), static fn (string $class): bool => $model instanceof $class);
    }

    private function predicate(mixed $component, AccessRequest $request, EvaluationFrame $frame, string $type, Grant|RoleContribution|null $contribution = null): P
    {
        if (! $component instanceof FiltersAccessQueries) {
            throw new VisibilityNotSupportedException('missing_exact_adapter', is_object($component) ? $component::class : null);
        }
        $predicate = $component->predicate($request, $type, $frame, $contribution);

        if (! $predicate->isSupported()) {
            throw new VisibilityNotSupportedException('unsupported_predicate', $component::class);
        }

        if ($contribution !== null) {
            $predicate->assertContribution($contribution);
        }

        return $predicate;
    }

    /** @template TModel of Model
     * @param  Builder<TModel>  $query
     */
    private function restrictions(Builder $query, AccessRequest $request, EvaluationFrame $frame, PredicateCompiler $compiler): void
    {
        $keys = [];
        foreach ($frame->panel()->restrictions() as $declared) {
            $restriction = Narrow::instance(is_string($declared) ? $this->container->make($declared) : $declared, Restriction::class, 'restriction');
            $key = $restriction->key();

            if (isset($keys[$key])) {
                throw new VisibilityNotSupportedException('duplicate_restriction');
            }
            $keys[$key] = true;

            if (($frame->qualifiedSuperAdmin && $restriction->exemptsSuperAdmin()) || (! $restriction instanceof FiltersAccessQueries && ! $restriction->appliesTo($request, $frame))) {
                continue;
            }
            $compiler->constrain($query, $this->predicate($restriction, $request, $frame, $query->getModel()::class));
        }
    }

    /** @template TModel of Model
     * @param  Builder<TModel>  $query
     * @return LengthAwarePaginator<int, TModel>
     */
    public function bounded(Panel $panel, Builder $query, Model|SubjectRef|null $subject, UnitEnum|string $permission, ?AccessScope $scope = null, int $limit = 1000, int $perPage = 15, int $page = 1): LengthAwarePaginator
    {
        if ($limit < 1 || $perPage < 1 || $page < 1) {
            throw new VisibilityNotSupportedException('invalid_bounds');
        }

        if ($subject === null) {
            return new LengthAwarePaginator([], 0, $perPage, $page);
        }
        $now = Carbon::now('UTC')->toDateTimeImmutable();
        [$request, $frame] = $this->inputs($panel, $subject, $permission, $scope, $now);
        $candidate = (new PredicateCompiler)->constrain(clone $query, P::pass());

        if ($candidate->getQuery()->limit !== null || $candidate->getQuery()->offset !== null
            || $candidate->getQuery()->groups !== null || $candidate->getQuery()->havings !== null
            || $candidate->getQuery()->columns !== null) {
            throw new VisibilityNotSupportedException('incomplete_host_universe');
        }

        // Narrow only structural ownership, never assignments or arbitrary authority candidates.
        if ($candidate->getModel() instanceof MapsAssignmentScope) {
            $mapping = $this->mapping($candidate, $frame, new PredicateCompiler);

            if ($mapping !== null) {
                $mapping->constrain($candidate, $mapping->query($request, $frame, false, false));
            }
        } elseif ($candidate->getModel() instanceof MapsTenant && ! $this->hasResourceScope($panel, $candidate->getModel())) {
            $tenantPredicate = $this->tenantPredicate($candidate, $frame);

            if ($tenantPredicate !== null) {
                (new PredicateCompiler)->constrain($candidate, $tenantPredicate);
            }
        }
        $candidate->getQuery()->limit($limit + 1);
        $records = $candidate->get();

        if ($records->count() > $limit) {
            throw new VisibilityNotSupportedException('bounded_universe_limit');
        }
        $authorizer = $this->container->make(Authorizer::class);
        $context = $request->context();
        $targetContext = $context === null || $context->isGlobal() ? null : $context;
        $allowed = [];
        foreach ($records as $record) {
            if ($authorizer->decideAt($panel, $request->on($targetContext, $record), $now)->allowed()) {
                $allowed[] = $record;
            }
        }

        return new LengthAwarePaginator(array_slice($allowed, ($page - 1) * $perPage, $perPage), count($allowed), $perPage, $page);
    }
}
