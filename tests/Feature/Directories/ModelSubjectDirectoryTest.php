<?php

declare(strict_types=1);

use AzGuard\Context\AssignmentScopePhase;
use AzGuard\Contracts\Tenancy\BatchesTenantMembership;
use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Directories\Internal\DirectoryResolver;
use AzGuard\Directories\Internal\ModelLookup;
use AzGuard\Directories\Internal\ModelSubjectDirectory;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Tenancy\TenantPolicy;
use AzGuard\Tests\Feature\Directories\Support\FixtureSubjectDirectory;
use AzGuard\Tests\Feature\Directories\Support\Lookups;
use AzGuard\Tests\Feature\Directories\Support\Person;
use AzGuard\Tests\Feature\Directories\Support\UnsafePerson;
use AzGuard\Tests\Fixtures\Crm\CrmWorld as World;
use AzGuard\Tests\Fixtures\Crm\Models\Organization;
use AzGuard\Tests\Fixtures\Crm\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    World::seed();
    Schema::create('people', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
    });
    Person::query()->insert([
        ['id' => 1, 'name' => 'Ольга', 'email' => 'olga@example.test'],
        ['id' => 2, 'name' => '50% скидка', 'email' => 'sale@example.test'],
        ['id' => 3, 'name' => '5000 скидка', 'email' => 'bulk@example.test'],
        ['id' => 12, 'name' => 'Иван', 'email' => 'ivan_12@example.test'],
    ]);
});

afterEach(function (): void {
    World::resetRuntime();
    Carbon::setTestNow();
    Relation::morphMap([], false);
});

function people(?Closure $configure = null): Panel
{
    $allMembers = new class implements TenantMembership
    {
        public function isMember(SubjectRef $subject, TenantRef $tenant): bool
        {
            return true;
        }
    };

    return World::compile(function (PanelBuilder $panel) use ($configure, $allMembers): PanelBuilder {
        $panel = $panel->for(model: Person::class)
            ->tenants(TenantPolicy::required(Organization::class)->requireMembership($allMembers));

        return $configure === null ? $panel : $configure($panel);
    });
}

it('searches subjects by key and by the declared columns and labels them with azguardLabel', function (): void {
    $panel = people();
    $lookup = Lookups::make($panel, target: null);
    $directory = DirectoryResolver::for($panel, app())->subjects('dir.person');

    expect(array_map(fn ($o) => $o->subject->key(), $directory->search('', $lookup, 10)))->toBe(['dir.person:1', 'dir.person:2', 'dir.person:3', 'dir.person:12'])
        ->and(array_map(fn ($o) => $o->subject->id(), $directory->search('Ольг', $lookup, 10)))->toBe(['1'])
        ->and($directory->search('olga', $lookup, 10)[0]->label)->toBe('Ольга <olga@example.test>')
        ->and(array_map(fn ($o) => $o->subject->id(), $directory->search('12', $lookup, 10)))->toBe(['12'])
        ->and(array_map(fn ($o) => $o->subject->id(), $directory->search('ivan', $lookup, 10)))->toBe(['12'])
        ->and($directory->search('nobody', $lookup, 10))->toBe([]);
});

it('treats wildcards of the term as text and never as a pattern', function (): void {
    $panel = people();
    $lookup = Lookups::make($panel, target: null);
    $directory = DirectoryResolver::for($panel, app())->subjects('dir.person');
    $ids = fn (string $term): array => array_map(fn ($o) => $o->subject->id(), $directory->search($term, $lookup, 10));
    expect($ids('50%'))->toBe(['2'])
        ->and($ids('1%2'))->toBe([])
        ->and($ids('%'))->toBe(['2'])
        ->and($ids('_'))->toBe(['12'])
        ->and($ids('"; drop table people; --'))->toBe([]);
});

it('finds literal underscores and escape characters without matching the spelling with them removed', function (): void {
    Person::query()->insert([
        ['id' => 20, 'name' => 'foo_bar', 'email' => 'literal@example.test'],
        ['id' => 21, 'name' => 'foobar', 'email' => 'plain@example.test'],
        ['id' => 22, 'name' => 'path\\name', 'email' => 'slash@example.test'],
        ['id' => 23, 'name' => 'pathname', 'email' => 'noslash@example.test'],
        ['id' => 24, 'name' => 'wow!50%_', 'email' => 'escape@example.test'],
    ]);
    $panel = people();
    $lookup = Lookups::make($panel, target: null);
    $directory = DirectoryResolver::for($panel, app())->subjects('dir.person');
    $ids = fn (string $term): array => array_map(fn ($o) => $o->subject->id(), $directory->search($term, $lookup, 10));

    expect($ids('foo_bar'))->toBe(['20'])
        ->and($ids('path\\name'))->toBe(['22'])
        ->and($ids('wow!50%_'))->toBe(['24']);
});

it('limits and orders results by key and selects the model by morph type', function (): void {
    $panel = people();
    $lookup = Lookups::make($panel, target: null);
    $all = DirectoryResolver::for($panel, app())->subjects();

    expect(array_map(fn ($o) => $o->subject->key(), $all->search('', $lookup, 3)))->toBe(['crm.user:1', 'crm.user:2', 'crm.user:3'])
        ->and(array_map(fn ($o) => $o->subject->key(), $all->search('', $lookup, 6)))->toBe(['crm.user:1', 'crm.user:2', 'crm.user:3', 'crm.user:4', 'dir.person:1', 'dir.person:2'])
        ->and($all->search('', $lookup, 0))->toBe([])
        ->and(array_map(fn ($o) => $o->subject->key(), $all->search('', $lookup, 2, 'dir.person')))->toBe(['dir.person:1', 'dir.person:2'])
        ->and($all->search('', $lookup, 5, 'unknown.type'))->toBe([])
        ->and(DirectoryResolver::for($panel, app())->subjects('unknown.type')->search('', $lookup, 5))->toBe([]);
});

it('describes a subject of the panel and nothing else', function (): void {
    $panel = people();
    $lookup = Lookups::make($panel, target: null);
    $directory = DirectoryResolver::for($panel, app())->subjects();

    expect($directory->describe(SubjectRef::of('dir.person', 1), $lookup)?->label)->toBe('Ольга <olga@example.test>')
        ->and($directory->describe(SubjectRef::of('crm.user', 2), $lookup)?->label)->toBe('2')
        ->and($directory->describe(SubjectRef::of('dir.person', 99), $lookup))->toBeNull()
        ->and($directory->describe(SubjectRef::of('foreign.type', 1), $lookup))->toBeNull();
});

it('works without a selected target and for every phase', function (AssignmentScopePhase $phase): void {
    $panel = people();
    $lookup = Lookups::make($panel, target: null, actor: null, phase: $phase);

    expect(DirectoryResolver::for($panel, app())->subjects('dir.person')->search('olga', $lookup, 5))->toHaveCount(1);
})->with([[AssignmentScopePhase::Assignment], [AssignmentScopePhase::Inspection], [AssignmentScopePhase::Revocation]]);

it('refuses search columns that are not plain column names or end with a newline', function (): void {
    $panel = World::compile(fn (PanelBuilder $p) => $p->for(model: UnsafePerson::class));
    $lookup = Lookups::make($panel, target: null);
    $newlineModel = new class extends Model
    {
        /** @return list<string> */
        public static function azguardSearchColumns(): array
        {
            return ["name\n"];
        }
    };

    expect(fn () => DirectoryResolver::for($panel, app())->subjects('dir.unsafe')->search('x', $lookup, 5))->toThrow(DefinitionException::class)
        ->and(fn () => ModelLookup::searchColumns($newlineModel))->toThrow(DefinitionException::class);
});

it('keeps a custom subject directory declared with for() and selects the default for the others', function (): void {
    $panel = people(fn (PanelBuilder $p) => $p->for(model: User::class, directory: FixtureSubjectDirectory::class));
    $lookup = Lookups::make($panel, target: null);
    $resolver = DirectoryResolver::for($panel, app());

    expect($panel->subject(User::class)?->directory)->toBe(FixtureSubjectDirectory::class)
        ->and($resolver->subjects('crm.user'))->toBeInstanceOf(FixtureSubjectDirectory::class)
        ->and($resolver->subjects('crm.user')->search('x', $lookup, 5)[0]->label)->toBe('custom:x')
        ->and($resolver->subjects('dir.person'))->toBeInstanceOf(ModelSubjectDirectory::class)
        ->and(array_map(fn ($o) => $o->subject->key(), $resolver->subjects()->search('olga', $lookup, 5)))->toBe(['crm.user:1', 'dir.person:1'])
        ->and($resolver->subjects()->describe(SubjectRef::of('dir.person', 1), $lookup)?->label)->toBe('Ольга <olga@example.test>');
});

it('refuses a subject directory class that does not implement the contract', function (): void {
    $panel = World::compile(fn (PanelBuilder $p) => $p->for(model: User::class, directory: stdClass::class));

    expect(fn () => DirectoryResolver::for($panel, app())->subjects())->toThrow(DefinitionException::class);
});

it('filters subjects by tenant membership in TenantMode::Required panels for both search and describe', function (): void {
    $crm = World::compile();
    $org1 = Lookups::make($crm, tenant: 1, target: null);
    $org2 = Lookups::make($crm, tenant: 2, target: null);
    $crmDirectory = DirectoryResolver::for($crm, app())->subjects('crm.user');

    expect(array_map(fn ($o) => $o->subject->id(), $crmDirectory->search('', $org1, 10)))->toBe(['1', '2', '3'])
        ->and(array_map(fn ($o) => $o->subject->id(), $crmDirectory->search('', $org2, 10)))->toBe(['1'])
        ->and($crmDirectory->describe(SubjectRef::of('crm.user', 4), $org1))->toBeNull()
        ->and($crmDirectory->describe(SubjectRef::of('crm.user', 2), $org2))->toBeNull()
        ->and($crmDirectory->describe(SubjectRef::of('crm.user', 1), $org2)?->label)->toBe('1');

    $membership = new class implements TenantMembership
    {
        public function isMember(SubjectRef $subject, TenantRef $tenant): bool
        {
            return match ($tenant->id()) {
                '1' => in_array($subject->id(), ['1', '12'], true),
                '2' => in_array($subject->id(), ['2', '3'], true),
                default => false,
            };
        }
    };

    $panel = people(fn (PanelBuilder $p): PanelBuilder => $p->tenants(
        TenantPolicy::required(Organization::class)->requireMembership($membership),
    ));

    $lookupTenantA = Lookups::make($panel, tenant: 1, target: null);
    $lookupTenantB = Lookups::make($panel, tenant: 2, target: null);
    $directory = DirectoryResolver::for($panel, app())->subjects('dir.person');

    expect(array_map(fn ($o) => $o->subject->id(), $directory->search('', $lookupTenantA, 10)))->toBe(['1', '12'])
        ->and(array_map(fn ($o) => $o->subject->id(), $directory->search('', $lookupTenantB, 10)))->toBe(['2', '3'])
        ->and($directory->describe(SubjectRef::of('dir.person', 1), $lookupTenantA)?->label)->toBe('Ольга <olga@example.test>')
        ->and($directory->describe(SubjectRef::of('dir.person', 2), $lookupTenantA))->toBeNull()
        ->and($directory->describe(SubjectRef::of('dir.person', 1), $lookupTenantB))->toBeNull();
});

it('paginates across non-member rows to fill the requested limit while honoring the scan budget', function (): void {
    Person::query()->delete();
    for ($id = 1; $id <= 8; $id++) {
        Person::query()->insert(['id' => $id, 'name' => 'Person '.$id, 'email' => 'p'.$id.'@example.test']);
    }

    $checked = [];
    $membership = new class($checked) implements TenantMembership
    {
        /** @param list<string> $checked */
        public function __construct(private array &$checked) {}

        public function isMember(SubjectRef $subject, TenantRef $tenant): bool
        {
            $this->checked[] = $subject->id();

            return $tenant->id() === '1' && in_array($subject->id(), ['6', '7', '8'], true);
        }
    };

    $panel = people(fn (PanelBuilder $p): PanelBuilder => $p->tenants(
        TenantPolicy::required(Organization::class)->requireMembership($membership),
    ));
    $lookupTenantA = Lookups::make($panel, tenant: 1, target: null);

    $directory = new ModelSubjectDirectory([Person::class], app(), chunk: 2, maxScan: 10);
    $results = $directory->search('', $lookupTenantA, 2);

    expect(array_map(fn ($o) => $o->subject->id(), $results))->toBe(['6', '7'])
        ->and($checked)->toBe(['1', '2', '3', '4', '5', '6', '7']);

    $checked = [];
    $bounded = new ModelSubjectDirectory([Person::class], app(), chunk: 2, maxScan: 4);

    expect($bounded->search('', $lookupTenantA, 2))->toBe([])
        ->and($checked)->toBe(['1', '2', '3', '4']);
});

it('uses BatchesTenantMembership once per chunk with strict boolean checks', function (): void {
    Person::query()->delete();
    for ($id = 1; $id <= 5; $id++) {
        Person::query()->insert(['id' => $id, 'name' => 'Person '.$id, 'email' => 'p'.$id.'@example.test']);
    }

    $batchCalls = [];
    $singleCalls = 0;
    $membership = new class($batchCalls, $singleCalls) implements BatchesTenantMembership
    {
        /** @param list<list<string>> $batchCalls */
        public function __construct(public array &$batchCalls, public int &$singleCalls) {}

        public function isMember(SubjectRef $subject, TenantRef $tenant): bool
        {
            $this->singleCalls++;

            return false;
        }

        public function members(array $subjects, TenantRef $tenant): array
        {
            $ids = array_map(static fn (SubjectRef $s): string => $s->id(), $subjects);
            $this->batchCalls[] = $ids;

            return [
                'dir.person:1' => false,
                'dir.person:2' => true,
                // Non-boolean truthy value must not pass strict === true check.
                'dir.person:3' => 1,
                'dir.person:4' => true,
                'dir.person:5' => true,
            ];
        }
    };

    $panel = people(fn (PanelBuilder $p): PanelBuilder => $p->tenants(
        TenantPolicy::required(Organization::class)->requireMembership($membership),
    ));
    $lookup = Lookups::make($panel, tenant: 1, target: null);
    $directory = new ModelSubjectDirectory([Person::class], app(), chunk: 3, maxScan: 10);

    $results = $directory->search('', $lookup, 2);

    expect(array_map(fn ($o) => $o->subject->id(), $results))->toBe(['2', '4'])
        ->and($batchCalls)->toBe([['1', '2', '3'], ['4', '5']])
        ->and($singleCalls)->toBe(0);
});
