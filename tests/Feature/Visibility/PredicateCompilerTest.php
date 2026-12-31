<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\Query\PredicateCompiler;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Kernel\Decision\AccessPredicate as P;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\BeforeResult;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PredicateResource extends Model
{
    protected $table = 'predicate_resources';

    public $timestamps = false;

    /** @return BelongsTo<PredicateProject, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(PredicateProject::class, 'project_id');
    }

    /** @return BelongsTo<PredicateResource, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return BelongsTo<PredicateForeignProject, $this> */
    public function foreignProject(): BelongsTo
    {
        return $this->belongsTo(PredicateForeignProject::class, 'project_id');
    }

    /** @return BelongsTo<PredicateProject, $this> */
    public function rawProject(): BelongsTo
    {
        return $this->project()->whereRaw('active = ? or active = ?', [true, false]);
    }

    /** @return BelongsTo<PredicateProject, $this> */
    public function groupedRawProject(): BelongsTo
    {
        return $this->project()->where(fn (Builder $query) => $query->whereRaw('active = ? or active = ?', [true, false]));
    }

    public static string $relationBoolean = 'OR';

    /** @return BelongsTo<PredicateProject, $this> */
    public function orProject(): BelongsTo
    {
        return $this->project()->where('active', true)->orWhere('active', false);
    }

    /** @return BelongsTo<PredicateProject, $this> */
    public function nonConjunctiveProject(): BelongsTo
    {
        return $this->project()->where('active', true)->where('active', '=', false, self::$relationBoolean);
    }

    /** @return BelongsTo<PredicateScopedProject, $this> */
    public function scopedProject(): BelongsTo
    {
        return $this->belongsTo(PredicateScopedProject::class, 'project_id');
    }

    /** @return BelongsTo<PredicateUnionProject, $this> */
    public function unionProject(): BelongsTo
    {
        return $this->belongsTo(PredicateUnionProject::class, 'project_id');
    }
}

class PredicateProject extends Model
{
    protected $table = 'predicate_projects';

    public $timestamps = false;

    /** @return HasMany<PredicateMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(PredicateMember::class, 'project_id');
    }

    /** @return HasMany<PredicateMember, $this> */
    public function rawMembers(): HasMany
    {
        return $this->members()->whereRaw('active = ? or active = ?', [true, false]);
    }
}

class PredicateScopedProject extends PredicateProject
{
    protected static function booted(): void
    {
        static::addGlobalScope('raw-or', fn (Builder $query) => $query->whereRaw('active = ? or active = ?', [true, false]));
    }
}

class PredicateUnionProject extends PredicateProject
{
    protected static function booted(): void
    {
        static::addGlobalScope('union', fn (Builder $query) => $query->union(PredicateProject::query()));
    }
}

class PredicateForeignProject extends PredicateProject
{
    protected $connection = 'secondary';
}

class PredicateMember extends Model
{
    protected $table = 'predicate_members';

    public $timestamps = false;
}

beforeEach(function (): void {
    expect(DB::connection()->getDatabaseName())->toMatch('/^:memory:$|_test$/');
    Schema::create('predicate_resources', function (Blueprint $table): void {
        $table->id();
        $table->integer('tenant_id');
        $table->integer('project_id')->nullable();
        $table->integer('parent_id')->nullable();
        $table->string('city')->nullable();
        $table->string('state')->nullable();
        $table->integer('score')->nullable();
    });
    Schema::create('predicate_projects', function (Blueprint $table): void {
        $table->id();
        $table->boolean('active')->nullable();
    });
    Schema::create('predicate_members', function (Blueprint $table): void {
        $table->id();
        $table->integer('project_id');
        $table->boolean('active')->nullable();
    });
    PredicateResource::query()->insert([
        ['id' => 1, 'tenant_id' => 1, 'project_id' => 1, 'parent_id' => null, 'city' => 'Paris', 'state' => 'allow', 'score' => 10],
        ['id' => 2, 'tenant_id' => 1, 'project_id' => 2, 'parent_id' => 1, 'city' => 'Rome', 'state' => 'deny', 'score' => 20],
        ['id' => 3, 'tenant_id' => 1, 'project_id' => 1, 'parent_id' => 2, 'city' => null, 'state' => null, 'score' => null],
        ['id' => 4, 'tenant_id' => 2, 'project_id' => 2, 'parent_id' => null, 'city' => 'Paris', 'state' => 'allow', 'score' => 30],
        ['id' => 5, 'tenant_id' => 1, 'project_id' => null, 'parent_id' => null, 'city' => "x' OR 1=1 --", 'state' => 'allow', 'score' => 5],
    ]);
    PredicateProject::query()->insert([['id' => 1, 'active' => true], ['id' => 2, 'active' => false]]);
    PredicateMember::query()->insert([
        ['id' => 1, 'project_id' => 1, 'active' => true], ['id' => 2, 'project_id' => 2, 'active' => false],
    ]);
});

/** @return list<int> */
function predicateIds(P $predicate): array
{
    return (new PredicateCompiler)->constrain(PredicateResource::query(), $predicate)->orderBy('id')->pluck('id')->all();
}

it('compiles total boolean comparisons and their complements including NULL', function (P $predicate, array $ids): void {
    expect(predicateIds($predicate))->toBe($ids)
        ->and(predicateIds(P::not($predicate)))->toBe(array_values(array_diff([1, 2, 3, 4, 5], $ids)))
        ->and(predicateIds(P::not(P::not($predicate))))->toBe($ids);
})->with([
    'pass' => [P::pass(), [1, 2, 3, 4, 5]], 'deny' => [P::deny(), []],
    'empty all' => [P::all(), [1, 2, 3, 4, 5]], 'empty any' => [P::any(), []],
    'eq' => [P::eq('city', 'Paris'), [1, 4]], 'eq NULL' => [P::eq('city', null), [3]],
    'is NULL' => [P::isNull('city'), [3]], 'not NULL' => [P::notNull('city'), [1, 2, 4, 5]],
    'in' => [P::in('score', [10, 20]), [1, 2]], 'in NULL' => [P::in('score', [10, null]), [1, 3]],
    'in only NULL' => [P::in('score', [null]), [3]], 'empty in' => [P::in('score', []), []],
    'gte' => [P::gte('score', 20), [2, 4]], 'lt' => [P::lt('score', 20), [1, 5]],
    'range' => [P::all(P::gte('score', 10), P::lt('score', 30)), [1, 2]],
    'any' => [P::any(P::isNull('score'), P::eq('city', 'Paris')), [1, 3, 4]],
    'exists' => [P::exists('project', P::eq('active', true)), [1, 3]],
    'exists single any' => [P::exists('project', P::any(P::eq('active', true))), [1, 3]],
    'exists any' => [P::exists('project', P::any(P::eq('active', true), P::eq('active', false))), [1, 2, 3, 4]],
    'nested exists any' => [P::exists('project', P::exists('members', P::any(P::eq('active', true)))), [1, 3]],
    'nested relation' => [P::exists('project.members', P::eq('active', true)), [1, 3]],
    'nested exists' => [P::exists('project', P::exists('members', P::eq('active', true))), [1, 3]],
    'self relation' => [P::exists('parent', P::eq('city', 'Paris')), [2]],
]);

it('keeps bound SQL-looking values literal', function (): void {
    $value = "x' OR 1=1 --";
    $query = (new PredicateCompiler)->constrain(PredicateResource::query(), P::eq('city', $value));
    expect($query->getBindings())->toBe([$value])->and($query->toSql())->not->toContain($value)
        ->and($query->pluck('id')->all())->toBe([5]);
});

it('preserves the grouped host WHERE and all non-WHERE query settings', function (): void {
    $query = PredicateResource::query()->where('tenant_id', 1)
        ->where(fn (Builder $query) => $query->where('city', 'Rome')->orWhereNull('city'))
        ->select('id')->orderBy('id')->limit(20)->offset(0);
    $before = $query->getQuery()->wheres;
    $shape = predicateHostShape($query);
    $compiler = new PredicateCompiler;
    expect($compiler->constrain($query, P::any(P::eq('state', 'allow'), P::isNull('state'))))->toBe($query)
        ->and(array_slice($query->getQuery()->wheres, 0, count($before)))->toBe($before)
        ->and($query->getQuery()->wheres[array_key_last($query->getQuery()->wheres)]['boolean'])->toBe('and')
        ->and(predicateHostShape($query))->toBe($shape)
        ->and($query->pluck('id')->all())->toBe([3]);
});

/** @param Builder<*> $query
 * @return array<string, mixed>
 */
function predicateHostShape(Builder $query): array
{
    $shape = get_object_vars($query->getQuery());
    unset($shape['wheres'], $shape['bindings']);

    return $shape;
}

it('rejects ungrouped host OR without weakening it', function (): void {
    $query = PredicateResource::query()->where('tenant_id', 2)->orWhere('city', 'Paris');
    $sql = $query->toSql();
    $bindings = $query->getBindings();
    expect(fn () => (new PredicateCompiler)->constrain($query, P::deny()))->toThrow(DefinitionException::class)
        ->and($query->toSql())->toBe($sql)->and($query->getBindings())->toBe($bindings);
});

it('keeps a host raw OR inside its own group with its bindings in order', function (): void {
    $query = PredicateResource::query()->whereRaw('city = ? or city = ?', ['Paris', 'Rome']);
    $constrained = (new PredicateCompiler)->constrain($query, P::eq('state', 'allow'));
    expect($constrained->toSql())->toContain('where (city = ? or city = ?) and (')
        ->and($constrained->getBindings())->toBe(['Paris', 'Rome', 'allow'])
        ->and($constrained->orderBy('id')->pluck('id')->all())->toBe([1, 4]);
});

it('constrains a guest-style deny over a host raw OR without leaking rows', function (): void {
    $query = PredicateResource::query()->whereRaw("city = 'Rome' or city = 'Paris'");
    expect((new PredicateCompiler)->constrain($query, P::deny())->pluck('id')->all())->toBe([]);
});

it('rejects host UNION arms before appending a predicate', function (bool $all): void {
    $query = PredicateResource::query()->where('tenant_id', 1);
    $query->union(PredicateResource::query()->where('tenant_id', 2), $all);
    $sql = $query->toSql();
    $bindings = $query->getBindings();
    expect(fn () => (new PredicateCompiler)->constrain($query, P::deny()))->toThrow(DefinitionException::class)
        ->and($query->toSql())->toBe($sql)->and($query->getBindings())->toBe($bindings);
})->with([false, true]);

it('rejects UNION introduced by a deferred global scope atomically', function (): void {
    $query = PredicateResource::query()->where('id', 1)->withGlobalScope('union', function (Builder $query): void {
        $query->union(PredicateResource::query()->where('id', 2));
    });
    $wheres = $query->getQuery()->wheres;
    $bindings = $query->getQuery()->getBindings();
    expect(fn () => (new PredicateCompiler)->constrain($query, P::deny()))->toThrow(DefinitionException::class)
        ->and($query->getQuery()->wheres)->toBe($wheres)
        ->and($query->getQuery()->getBindings())->toBe($bindings);
});

it('materializes supported global scopes once before attaching the predicate', function (): void {
    $calls = 0;
    $query = PredicateResource::query()->withGlobalScope('tenant', function (Builder $query) use (&$calls): void {
        $calls++;
        $query->where('tenant_id', 1);
    });
    (new PredicateCompiler)->constrain($query, P::any(P::eq('city', 'Paris'), P::eq('city', 'Rome')));
    expect($query->orderBy('id')->pluck('id')->all())->toBe([1, 2])->and($calls)->toBe(1);
    expect($query->count())->toBe(2)->and($calls)->toBe(1);
});

it('rejects unsupported or unknown nodes atomically even behind a constant', function (P $predicate): void {
    $query = PredicateResource::query()->where('tenant_id', 1);
    $sql = $query->toSql();
    $bindings = $query->getBindings();
    expect(fn () => (new PredicateCompiler)->constrain($query, $predicate))->toThrow(DefinitionException::class)
        ->and($query->toSql())->toBe($sql)->and($query->getBindings())->toBe($bindings);
})->with([
    [P::unsupported()], [P::any(P::pass(), P::unsupported())], [P::all(P::deny(), P::unsupported())],
    [P::all(P::eq('city', 'Paris'), P::eq('missing', 1))], [P::exists('missing', P::pass())],
    [P::exists('project.missing', P::pass())], [P::exists('delete', P::pass())],
    [P::exists('save', P::pass())], [P::exists('foreignProject', P::pass())],
]);

it('rejects partition trees until the caller chooses an outcome', function (): void {
    expect(fn () => (new PredicateCompiler)->constrain(PredicateResource::query(), P::policyResult(true)))
        ->toThrow(InvalidSourceContributionException::class);
});

it('rejects relation constraints that could bypass the correlation and nested denial', function (string $relation): void {
    $query = PredicateResource::query()->where('tenant_id', 1);
    $sql = $query->toSql();
    $bindings = $query->getBindings();

    expect(fn () => (new PredicateCompiler)->constrain($query, P::exists($relation, P::deny())))
        ->toThrow(DefinitionException::class)
        ->and($query->toSql())->toBe($sql)->and($query->getBindings())->toBe($bindings);
})->with(['rawProject', 'orProject', 'scopedProject', 'unionProject', 'project.rawMembers']);

it('keeps grouped native relation raw predicates correlated with the nested authority', function (): void {
    expect(predicateIds(P::exists('groupedRawProject', P::eq('active', true))))->toBe([1, 3])
        ->and(predicateIds(P::exists('groupedRawProject', P::deny())))->toBe([]);
});

it('rejects replaced and aliased roots without mutating their queries', function (string $from): void {
    $query = PredicateResource::query()->from($from)->where('id', 1);
    $sql = $query->toSql();
    expect(fn () => (new PredicateCompiler)->constrain($query, P::eq('id', 1)))->toThrow(DefinitionException::class)
        ->and($query->toSql())->toBe($sql);
})->with(['predicate_projects', 'predicate_resources as resource']);

it('maps boolean NULL and Laravel Response policy outcomes into exhaustive disjoint sets', function (): void {
    $adapter = new class implements FiltersAccessQueries
    {
        public function predicate(AccessRequest $request, string $resourceType, EvaluationContext $context, Grant|RoleContribution|null $contribution = null): P
        {
            return P::partition(P::eq('state', 'allow'), P::eq('state', 'deny'), P::isNull('state'));
        }

        public function scalar(PredicateResource $row): ?Response
        {
            return match ($row->state) {
                'allow' => Response::allow(), 'deny' => Response::deny('denied'), default => null,
            };
        }
    };
    // The adapter declares exact semantics; its acceptance corpus proves both directions.
    $partition = $adapter->predicate(AccessRequest::for(SubjectRef::of('user', 1), PermissionKey::of('admin', 'orders.view')), PredicateResource::class, Mockery::mock(EvaluationContext::class));
    $sets = [];
    foreach (['allow', 'deny', 'abstain'] as $outcome) {
        $sets[$outcome] = predicateIds($partition->outcome($outcome));
    }
    expect($sets)->toBe(['allow' => [1, 4, 5], 'deny' => [2], 'abstain' => [3]]);
    foreach (PredicateResource::query()->get() as $row) {
        $response = $adapter->scalar($row);
        $outcome = $response === null ? 'abstain' : ($response->allowed() ? 'allow' : 'deny');
        expect(array_filter($sets, fn (array $ids): bool => in_array($row->id, $ids, true)))->toHaveCount(1)
            ->and($sets[$outcome])->toContain($row->id);
    }
    expect(predicateIds(P::not($partition->outcome('deny'))))->toBe([1, 3, 4, 5]);
});

it('before pass constrains rows without creating policy authority', function (): void {
    $before = P::beforePartition(P::gte('score', 20), P::not(P::gte('score', 20)));
    expect(predicateIds($before->outcome('deny')))->toBe([2, 4])
        ->and(predicateIds($before->outcome('pass')))->toBe([1, 3, 5])
        ->and(predicateIds(P::all($before->outcome('pass'), P::policyResult(null)->outcome('allow'))))->toBe([])
        ->and(predicateIds(P::beforeResult(BeforeResult::Deny)->outcome('pass')))->toBe([]);
});

it('ORs complete typed contribution branches without mixing witness conditions', function (): void {
    $first = Grant::of(PermissionPattern::of('admin', 'orders.view'), 'database', AccessScope::in(TenantRef::global()), fields: ['city' => 'Paris', 'minimum' => 20]);
    $second = Grant::of(PermissionPattern::of('admin', 'orders.view'), 'database', AccessScope::in(TenantRef::global()), fields: ['city' => 'Rome', 'minimum' => 30]);
    $branch = fn (Grant $grant): P => P::branch($grant, P::all(P::eq('city', $grant->fields()['city']), P::gte('score', $grant->fields()['minimum'])));
    expect(predicateIds(P::any($branch($first), $branch($second))))->toBe([4])
        ->and(predicateIds(P::all(P::eq('tenant_id', 1), P::any($branch($first), $branch($second)))))->toBe([]);
});

it('rejects ungrouped non-conjunctive host booleans regardless of case or whitespace', function (string $boolean): void {
    $query = PredicateResource::query()->where('tenant_id', 1)->where('city', '=', 'Paris', $boolean);
    $sql = $query->toSql();
    $bindings = $query->getBindings();

    expect(fn () => (new PredicateCompiler)->constrain($query, P::deny()))
        ->toThrow(DefinitionException::class)
        ->and($query->toSql())->toBe($sql)
        ->and($query->getBindings())->toBe($bindings);
})->with(['OR', 'Or', ' or', 'xor', 'XOR', 'or not']);

it('rejects non-conjunctive booleans inside correlated whereHas queries', function (string $boolean): void {
    $query = PredicateResource::query()->whereHas('project', function (Builder $related) use ($boolean): void {
        $related->where('active', true)->where('active', '=', false, $boolean);
    });
    $sql = $query->toSql();
    $bindings = $query->getBindings();

    expect(fn () => (new PredicateCompiler)->constrain($query, P::deny()))
        ->toThrow(DefinitionException::class)
        ->and($query->toSql())->toBe($sql)
        ->and($query->getBindings())->toBe($bindings);
})->with(['OR', 'Or', 'XOR']);

it('rejects non-conjunctive booleans inside native relation constraints', function (string $boolean): void {
    PredicateResource::$relationBoolean = $boolean;
    $query = PredicateResource::query()->where('tenant_id', 1);
    $sql = $query->toSql();
    $bindings = $query->getBindings();

    expect(fn () => (new PredicateCompiler)->constrain($query, P::exists('nonConjunctiveProject', P::deny())))
        ->toThrow(DefinitionException::class)
        ->and($query->toSql())->toBe($sql)
        ->and($query->getBindings())->toBe($bindings);
})->with(['OR', 'Or', ' or', 'xor', 'XOR', 'or not']);

it('isolates host whereIn and whereBetween expressions inside a nested group', function (): void {
    $inQuery = PredicateResource::query()->whereIn('score', [10, DB::raw('20) or (1 = 1')]);
    $constrainedIn = (new PredicateCompiler)->constrain($inQuery, P::deny());

    expect($constrainedIn->getQuery()->wheres)->toHaveCount(2)
        ->and($constrainedIn->getQuery()->wheres[0]['type'])->toBe('Nested')
        ->and($constrainedIn->pluck('id')->all())->toBe([]);

    $betweenQuery = PredicateResource::query()->whereBetween('score', [10, DB::raw('20 or 1 = 1')]);
    $constrainedBetween = (new PredicateCompiler)->constrain($betweenQuery, P::deny());

    expect($constrainedBetween->getQuery()->wheres)->toHaveCount(2)
        ->and($constrainedBetween->getQuery()->wheres[0]['type'])->toBe('Nested')
        ->and($constrainedBetween->pluck('id')->all())->toBe([]);
});

it('rejects correlated whereHas with whereIn raw expression values', function (): void {
    $query = PredicateResource::query()->whereHas('project', function (Builder $related): void {
        $related->whereIn('id', [1, DB::raw('2) or (1 = 1')]);
    });

    expect(fn () => (new PredicateCompiler)->constrain($query, P::deny()))
        ->toThrow(DefinitionException::class);
});

it('rejects predicate values that would trigger lossy type coercion', function (P $predicate): void {
    expect(fn () => (new PredicateCompiler)->constrain(PredicateResource::query(), $predicate))
        ->toThrow(DefinitionException::class);
})->with([
    'int on varchar eq' => [P::eq('city', 0)],
    'int on varchar in' => [P::in('city', [0])],
    'mixed int on varchar in' => [P::in('city', ['Paris', 0])],
    'bool on varchar eq' => [P::eq('city', true)],
    'float on varchar eq' => [P::eq('city', 1.5)],
    'trailing chars on int eq' => [P::eq('score', '10abc')],
    'alpha on int eq' => [P::eq('score', 'abc')],
    'mixed trailing chars on int in' => [P::in('score', [10, '20abc'])],
    'overflow int string' => [P::eq('score', '9223372036854775808')],
    'float on int gte' => [P::gte('score', 10.5)],
    'bool on int eq' => [P::eq('score', true)],
    'string on boolean eq' => [P::exists('project', P::eq('active', 'true'))],
]);

it('allows safe lossless predicate values across SQLite, MySQL, and PostgreSQL', function (): void {
    expect(predicateIds(P::eq('score', '10')))->toBe([1])
        ->and(predicateIds(P::in('score', ['10', '20'])))->toBe([1, 2])
        ->and(predicateIds(P::eq('city', '0')))->toBe([])
        ->and(predicateIds(P::exists('project', P::eq('active', true))))->toBe([1, 3]);

    Schema::dropIfExists('predicate_decimals');
    Schema::create('predicate_decimals', function (Blueprint $table): void {
        $table->id();
        $table->decimal('amount', 10, 2)->nullable();
    });

    try {
        DB::table('predicate_decimals')->insert([
            ['id' => 1, 'amount' => '10.00'],
            ['id' => 2, 'amount' => '10.50'],
            ['id' => 3, 'amount' => '25.00'],
        ]);
        $model = new class extends Model
        {
            protected $table = 'predicate_decimals';

            public $timestamps = false;
        };
        $compiler = new PredicateCompiler;

        expect($compiler->constrain($model->newQuery(), P::gte('amount', '10.50'))->orderBy('id')->pluck('id')->all())->toBe([2, 3])
            ->and($compiler->constrain($model->newQuery(), P::eq('amount', 10))->orderBy('id')->pluck('id')->all())->toBe([1])
            ->and(fn () => $compiler->constrain($model->newQuery(), P::eq('amount', '10.50abc')))->toThrow(DefinitionException::class);
    } finally {
        Schema::dropIfExists('predicate_decimals');
    }
});
