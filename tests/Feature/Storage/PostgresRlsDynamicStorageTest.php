<?php

declare(strict_types=1);

use AzGuard\Authorization\Visibility;
use AzGuard\AzGuard;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Context\AssignmentScopeDeclaration;
use AzGuard\Context\AssignmentScopeMode;
use AzGuard\Context\AssignmentScopeRuntime;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\MapsAssignmentScope;
use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator;
use AzGuard\Contracts\Scopes\ResolvedAssignmentScope;
use AzGuard\Contracts\Storage\TransactionContextInitializer;
use AzGuard\Contracts\Tenancy\TenantMembership;
use AzGuard\Exceptions\Storage\StorageMismatchException;
use AzGuard\Kernel\Decision\AccessPredicate as P;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\Reads;
use AzGuard\Policies\PolicyBinding;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Contracts\ConnectionResolverInterface;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Schema\StorageSchema;
use AzGuard\Tenancy\TenantPolicy;
use AzGuard\Tests\Fixtures\Panels\AdminPanel;
use AzGuard\Tests\Fixtures\Panels\FixturePanel;
use AzGuard\Tests\Fixtures\Panels\PanelWorld;
use AzGuard\Tests\Fixtures\Panels\User;
use AzGuard\Tests\Fixtures\Sources\Database\DatabasePermission;
use AzGuard\Tests\Fixtures\Sources\Database\DatabasePolicy;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PgRlsOrg extends Model
{
    protected $table = 'pg_rls_orgs';

    public $timestamps = false;

    protected $guarded = [];
}

final class PgRlsMembership implements TenantMembership
{
    /** @param list<string> $members */
    public function __construct(private readonly array $members = ['1']) {}

    public function isMember(SubjectRef $subject, TenantRef|AssignmentScopeRef $tenant): bool
    {
        return in_array($subject->id(), $this->members, true);
    }
}

final class PgRlsScopeEvaluator implements QueryableAssignmentScopeEvaluator
{
    public function validate(AssignmentScopeDefinition $definition, ?AssignmentScopeDefinition $registered): void {}

    public function allows(AssignmentScopeRuntime $runtime, ResolvedAssignmentScope $resolved): bool
    {
        return true;
    }

    public function allowsMany(array $checks): array
    {
        return array_fill(0, count($checks), true);
    }

    public function eligibleContexts(AssignmentScopeRuntime $runtime, QueryableAssignmentScopeDefinition $definition, Builder $contexts): bool
    {
        return true;
    }
}

final class PgRlsProjectScope implements FiltersAccessQueries, QueryableAssignmentScopeDefinition
{
    public function type(): string
    {
        return 'tenant_doc';
    }

    public function model(): ?string
    {
        return PgRlsDocument::class;
    }

    public function resolve(AssignmentScopeRef $ref): ?ResolvedAssignmentScope
    {
        $record = PgRlsDocument::on('pgsql_rls')->find($ref->id());

        return $record === null ? null : new ResolvedAssignmentScope($ref, $this->tenantOf($record), $record);
    }

    public function query(): Builder
    {
        return PgRlsDocument::on('pgsql_rls');
    }

    public function tenantOf(Model $record): TenantRef
    {
        return TenantRef::of('org', (string) $record->getAttribute('tenant_id'));
    }

    public function predicate(AccessRequest $request, string $resourceType, EvaluationContext $context, Grant|RoleContribution|null $contribution = null): P
    {
        return P::eq('tenant_id', $context->scope()->tenant->id());
    }
}

final class PgRlsDocument extends Model implements MapsAssignmentScope, ProvidesAccessScope
{
    protected $table = 'pg_rls_documents';

    public $timestamps = false;

    protected $guarded = [];

    public function azguardContextType(): string
    {
        return 'tenant_doc';
    }

    public function azguardContextRelation(): ?string
    {
        return null;
    }

    public function azguardScope(): AccessScope
    {
        return AccessScope::in(
            TenantRef::of('org', (string) $this->getAttribute('tenant_id')),
            AssignmentScopeRef::of('tenant_doc', (string) $this->getKey()),
        );
    }

    public function azguardContext(): ?AssignmentScopeRef
    {
        return AssignmentScopeRef::of('tenant_doc', (string) $this->getKey());
    }

    public function azguardTenant(): TenantRef
    {
        return TenantRef::of('org', (string) $this->getAttribute('tenant_id'));
    }
}

final class PgRlsConnectionResolver implements ConnectionResolverInterface
{
    public static string $connection = 'testbench';

    public function connectionName(): string
    {
        return self::$connection;
    }
}

final class PgRlsTransactionInitializer implements TransactionContextInitializer
{
    public static bool $applyGucs = true;

    public static string $tenantId = '42';

    /** @var list<array{driver: string, panel: ?string}> */
    public static array $invocations = [];

    public function initialize(ConnectionInterface $connection, ?string $panel = null): void
    {
        $driver = method_exists($connection, 'getDriverName') ? $connection->getDriverName() : 'unknown';
        self::$invocations[] = ['driver' => $driver, 'panel' => $panel];

        if (! self::$applyGucs) {
            return;
        }

        $connection->select('SELECT set_config(?, ?, true), set_config(?, ?, true)', [
            'app.rls_active',
            '1',
            'app.tenant_id',
            self::$tenantId,
        ]);
    }
}

function pgBaseConnectionName(): string
{
    return (string) config('database.default');
}

/** @return array{secondary_is_schema: bool} */
function configurePgSecondaryConnection(): array
{
    $baseConn = pgBaseConnectionName();
    $base = config("database.connections.{$baseConn}");
    $secondaryDb = env('PGSQL_SECONDARY_DATABASE', 'azguard_secondary_test');
    config(['database.connections.pgsql_secondary' => array_merge($base, ['database' => $secondaryDb])]);
    DB::purge('pgsql_secondary');

    try {
        DB::connection('pgsql_secondary')->getPdo();

        return ['secondary_is_schema' => false];
    } catch (Throwable) {
        DB::connection($baseConn)->statement('CREATE SCHEMA IF NOT EXISTS azg_secondary_test');
        config(['database.connections.pgsql_secondary' => array_merge($base, ['search_path' => 'azg_secondary_test'])]);
        DB::purge('pgsql_secondary');

        return ['secondary_is_schema' => true];
    }
}

beforeEach(function (): void {
    $baseConn = pgBaseConnectionName();
    expect(DB::connection($baseConn)->getDriverName())->toBe('pgsql');
    FixturePanel::reset();
    PgRlsConnectionResolver::$connection = $baseConn;
    PgRlsTransactionInitializer::$applyGucs = true;
    PgRlsTransactionInitializer::$tenantId = '42';
    PgRlsTransactionInitializer::$invocations = [];
});

afterEach(function (): void {
    $baseConn = pgBaseConnectionName();
    DB::purge('pgsql_rls');
    DB::purge('pgsql_secondary');

    Schema::connection($baseConn)->dropIfExists('pg_rls_documents');
    Schema::connection($baseConn)->dropIfExists('pg_rls_orgs');
    Schema::connection($baseConn)->dropIfExists('users');
    foreach (['azg_permission_grants', 'azg_role_grants', 'azg_permissions', 'azg_subject_revisions', 'azg_panel_state', 'azg_storage_state', 'azg_audit_log'] as $table) {
        Schema::connection($baseConn)->dropIfExists($table);
    }

    try {
        DB::connection($baseConn)->statement('REVOKE ALL ON SCHEMA public FROM azg_rls_app');
        DB::connection($baseConn)->statement('DROP ROLE IF EXISTS azg_rls_app');
    } catch (Throwable) {
        // Ignore if role was not created in tests that failed earlier.
    }

    try {
        $sec = configurePgSecondaryConnection();

        if ($sec['secondary_is_schema']) {
            DB::connection($baseConn)->statement('DROP SCHEMA IF EXISTS azg_secondary_test CASCADE');
        } else {
            Schema::connection('pgsql_secondary')->dropIfExists('pg_rls_documents');
            Schema::connection('pgsql_secondary')->dropIfExists('users');
            foreach (['azg_permission_grants', 'azg_role_grants', 'azg_permissions', 'azg_subject_revisions', 'azg_panel_state', 'azg_storage_state'] as $table) {
                Schema::connection('pgsql_secondary')->dropIfExists($table);
            }
        }
    } catch (Throwable) {
        // Ignore cleanup noise if secondary connection was never used.
    }

    Relation::morphMap([], false);
    FixturePanel::reset();
});

it('switches between two PostgreSQL 19 databases mid-process via ConnectionResolverInterface', function (): void {
    $baseConn = pgBaseConnectionName();
    $sec = configurePgSecondaryConnection();

    config()->set('azguard.storages.default', [
        'connection' => null,
        'connection_resolver' => PgRlsConnectionResolver::class,
        'transaction_initializer' => null,
        'table_prefix' => 'azg_',
        'host_keys' => 'string',
    ]);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);

    Relation::morphMap(['user' => User::class], false);

    foreach ([$baseConn, 'pgsql_secondary'] as $connName) {
        PgRlsConnectionResolver::$connection = $connName;
        Schema::connection($connName)->dropIfExists('users');
        Schema::connection($connName)->create('users', static function (Blueprint $table): void {
            $table->id();
        });
        DB::connection($connName)->table('users')->insert(['id' => 1]);
        app(StorageSchema::class)->drop('default');
        app(StorageSchema::class)->create('default');
    }

    [, , $registry] = PanelWorld::compile([
        AdminPanel::class => static fn (PanelBuilder $panel): PanelBuilder => $panel
            ->for(User::class)
            ->default()
            ->permissions([DatabasePermission::class, DatabaseSource::make()])
            ->policies([PolicyBinding::for(DatabasePermission::Policy, DatabasePolicy::class)])
            ->consistency(Reads::Primary),
    ]);
    app()->instance(PanelRegistry::class, $registry);

    $azguard = app(AzGuard::class);
    $user = User::on($baseConn)->findOrFail(1);

    PgRlsConnectionResolver::$connection = $baseConn;
    $azguard->actingAs('pg-switch-test', fn () => $azguard->panel('admin')->for($user)->grantPermission(DatabasePermission::View));
    expect($azguard->check($user, DatabasePermission::View))->toBeTrue();

    PgRlsConnectionResolver::$connection = 'pgsql_secondary';
    app()->forgetScopedInstances();
    expect($azguard->check($user, DatabasePermission::View))->toBeFalse();

    $azguard->actingAs('pg-switch-test', fn () => $azguard->panel('admin')->for($user)->grantPermission(DatabasePermission::Edit));
    expect($azguard->check($user, DatabasePermission::Edit))->toBeTrue()
        ->and($azguard->check($user, DatabasePermission::View))->toBeFalse();

    PgRlsConnectionResolver::$connection = $baseConn;
    app()->forgetScopedInstances();
    expect($azguard->check($user, DatabasePermission::View))->toBeTrue()
        ->and($azguard->check($user, DatabasePermission::Edit))->toBeFalse()
        ->and($sec['secondary_is_schema'])->toBeFalse();
})->group('pg');

it('executes TransactionContextInitializer inside read snapshot and write root TX under PG 19 ENABLE FORCE RLS with non-bypass role', function (): void {
    $baseConn = pgBaseConnectionName();
    $admin = DB::connection($baseConn);

    foreach (['pg_rls_documents', 'pg_rls_orgs', 'users', 'azg_permission_grants', 'azg_role_grants', 'azg_permissions', 'azg_subject_revisions', 'azg_panel_state', 'azg_storage_state'] as $table) {
        Schema::connection($baseConn)->dropIfExists($table);
    }

    Schema::connection($baseConn)->create('users', static function (Blueprint $table): void {
        $table->id();
    });
    Schema::connection($baseConn)->create('pg_rls_orgs', static function (Blueprint $table): void {
        $table->id();
    });
    Schema::connection($baseConn)->create('pg_rls_documents', static function (Blueprint $table): void {
        $table->id();
        $table->string('tenant_id');
    });

    DB::connection($baseConn)->table('users')->insert(['id' => 1]);
    DB::connection($baseConn)->table('pg_rls_orgs')->insert([['id' => 42], ['id' => 99]]);
    DB::connection($baseConn)->table('pg_rls_documents')->insert([
        ['id' => 101, 'tenant_id' => '42'],
        ['id' => 102, 'tenant_id' => '99'],
    ]);

    config()->set('azguard.storages.default', [
        'connection' => $baseConn,
        'connection_resolver' => null,
        'transaction_initializer' => null,
        'table_prefix' => 'azg_',
        'host_keys' => 'string',
    ]);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);
    app(StorageSchema::class)->create('default');

    $admin->statement("DO $$ BEGIN
        IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'azg_rls_app') THEN
            CREATE ROLE azg_rls_app LOGIN PASSWORD 'azg_rls_app' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
        ELSE
            ALTER ROLE azg_rls_app WITH LOGIN PASSWORD 'azg_rls_app' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
        END IF;
    END $$;");
    $admin->statement('GRANT USAGE ON SCHEMA public TO azg_rls_app');
    $admin->statement('GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO azg_rls_app');
    $admin->statement('GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO azg_rls_app');

    foreach (['azg_storage_state', 'azg_panel_state', 'azg_subject_revisions'] as $globalTable) {
        $admin->statement("ALTER TABLE {$globalTable} ENABLE ROW LEVEL SECURITY");
        $admin->statement("ALTER TABLE {$globalTable} FORCE ROW LEVEL SECURITY");
        $admin->statement("DROP POLICY IF EXISTS azg_rls_policy ON {$globalTable}");
        $admin->statement("CREATE POLICY azg_rls_policy ON {$globalTable} FOR ALL TO azg_rls_app USING (current_setting('app.rls_active', true) = '1') WITH CHECK (current_setting('app.rls_active', true) = '1')");
    }

    foreach (['azg_permissions', 'azg_role_grants', 'azg_permission_grants'] as $tenantTable) {
        $admin->statement("ALTER TABLE {$tenantTable} ENABLE ROW LEVEL SECURITY");
        $admin->statement("ALTER TABLE {$tenantTable} FORCE ROW LEVEL SECURITY");
        $admin->statement("DROP POLICY IF EXISTS azg_rls_policy ON {$tenantTable}");
        $admin->statement("CREATE POLICY azg_rls_policy ON {$tenantTable} FOR ALL TO azg_rls_app USING (current_setting('app.rls_active', true) = '1' AND (tenant_id IS NULL OR tenant_id = current_setting('app.tenant_id', true))) WITH CHECK (current_setting('app.rls_active', true) = '1' AND (tenant_id IS NULL OR tenant_id = current_setting('app.tenant_id', true)))");
    }

    config()->set('database.connections.pgsql_rls', array_merge(config("database.connections.{$baseConn}"), [
        'username' => 'azg_rls_app',
        'password' => 'azg_rls_app',
    ]));
    DB::purge('pgsql_rls');

    $roleRow = DB::connection('pgsql_rls')->selectOne('SELECT current_user AS name, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user');
    expect($roleRow->name)->toBe('azg_rls_app')
        ->and((bool) $roleRow->rolsuper)->toBeFalse()
        ->and((bool) $roleRow->rolbypassrls)->toBeFalse();

    PgRlsConnectionResolver::$connection = 'pgsql_rls';
    config()->set('azguard.storages.default', [
        'connection' => null,
        'connection_resolver' => PgRlsConnectionResolver::class,
        'transaction_initializer' => PgRlsTransactionInitializer::class,
        'table_prefix' => 'azg_',
        'host_keys' => 'string',
    ]);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);

    Relation::morphMap(['user' => User::class, 'org' => PgRlsOrg::class], false);
    [, , $registry] = PanelWorld::compile([
        AdminPanel::class => static fn (PanelBuilder $panel): PanelBuilder => $panel
            ->for(User::class)
            ->default()
            ->resourcePrefix(false)
            ->permissions([DatabasePermission::class, DatabaseSource::make()])
            ->policies([PolicyBinding::for(DatabasePermission::Policy, DatabasePolicy::class)])
            ->tenants(TenantPolicy::required(PgRlsOrg::class)->requireMembership(new PgRlsMembership(['1'])))
            ->assignmentScopes(new AssignmentScopeDeclaration(AssignmentScopeMode::Inherit, [new PgRlsProjectScope], evaluator: PgRlsScopeEvaluator::class))
            ->consistency(Reads::Primary),
    ]);
    app()->instance(PanelRegistry::class, $registry);

    $user = User::on('pgsql_rls')->findOrFail(1);
    $tenant = TenantRef::of('org', '42');
    $azguard = app(AzGuard::class);

    // Without GUCs set inside transaction, FORCE RLS must deny access to schema & tables cleanly.
    PgRlsTransactionInitializer::$applyGucs = false;
    expect(fn () => $azguard->actingAs('pg-rls-test', fn () => $azguard->panel('admin')->for($user)->inTenant($tenant)->grantPermission(DatabasePermission::View)))
        ->toThrow(StorageMismatchException::class);

    // With TransactionContextInitializer enabled, writes initialize GUCs inside root TX strictly before lockPanel().
    PgRlsTransactionInitializer::$applyGucs = true;
    PgRlsTransactionInitializer::$tenantId = '42';
    PgRlsTransactionInitializer::$invocations = [];

    expect(DB::connection('pgsql_rls')->transactionLevel())->toBe(0);
    $azguard->actingAs('pg-rls-test', fn () => $azguard->panel('admin')->for($user)->inTenant($tenant)->grantPermission(DatabasePermission::View));
    expect(PgRlsTransactionInitializer::$invocations)->toContain(['driver' => 'pgsql', 'panel' => 'admin']);

    // Reading from transactionLevel() === 0 runs initializer inside REPEATABLE READ READ ONLY snapshot before first statement.
    PgRlsTransactionInitializer::$invocations = [];
    app()->forgetScopedInstances();
    expect(DB::connection('pgsql_rls')->transactionLevel())->toBe(0)
        ->and($azguard->panel('admin')->for($user)->inTenant($tenant)->hasPermission(DatabasePermission::View))->toBeTrue()
        ->and(PgRlsTransactionInitializer::$invocations)->not->toBeEmpty()
        ->and(PgRlsTransactionInitializer::$invocations[0]['panel'])->toBeNull();

    // Another tenant sees denial under FORCE RLS.
    app()->forgetScopedInstances();
    PgRlsTransactionInitializer::$tenantId = '99';
    expect($azguard->panel('admin')->for($user)->inTenant(TenantRef::of('org', '99'))->hasPermission(DatabasePermission::View))->toBeFalse();

    // Exact visibility query works from transactionLevel() === 0 under FORCE RLS.
    PgRlsTransactionInitializer::$tenantId = '42';
    app()->forgetScopedInstances();
    $visible = app(Visibility::class)->visibleTo(
        app(PanelRegistry::class)->get('admin'),
        PgRlsDocument::on('pgsql_rls')->where('tenant_id', '42'),
        $user,
        DatabasePermission::View,
        AccessScope::in($tenant),
    )->pluck('id')->all();

    expect($visible)->toBe([101]);
})->group('pg');
