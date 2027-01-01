<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\AzGuard;
use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Storage\TransactionContextInitializer;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\Reads;
use AzGuard\Policies\PolicyBinding;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Contracts\ConnectionResolverInterface;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Schema\StorageSchema;
use AzGuard\Tests\Fixtures\Panels\AdminPanel;
use AzGuard\Tests\Fixtures\Panels\BootsPanels;
use AzGuard\Tests\Fixtures\Panels\CabinetPanel;
use AzGuard\Tests\Fixtures\Panels\FixturePanel;
use AzGuard\Tests\Fixtures\Panels\PanelWorld;
use AzGuard\Tests\Fixtures\Panels\User;
use AzGuard\Tests\Fixtures\Sources\Database\DatabasePermission;
use AzGuard\Tests\Fixtures\Sources\Database\DatabasePolicy;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(BootsPanels::class);

final class TestDynamicConnectionResolver implements ConnectionResolverInterface
{
    public static string $activeConnection = 'tenant_a';

    public static int $calls = 0;

    public function connectionName(): string
    {
        self::$calls++;

        return self::$activeConnection;
    }
}

final class TestDynamicTransactionInitializer implements TransactionContextInitializer
{
    /** @var list<string> */
    public static array $events = [];

    public static int $calls = 0;

    public function initialize(ConnectionInterface $connection, ?string $panel = null): void
    {
        self::$calls++;
        $driver = method_exists($connection, 'getDriverName') ? $connection->getDriverName() : 'unknown';
        self::$events[] = sprintf('initialize:%s:%s', $driver, $panel ?? 'null');
    }
}

final readonly class TestOctaneStorageContext
{
    public function __construct(public string $connection, public string $tenantTag) {}
}

final readonly class TestOctaneConnectionResolver implements ConnectionResolverInterface
{
    public function __construct(private TestOctaneStorageContext $context) {}

    public function connectionName(): string
    {
        return $this->context->connection;
    }
}

final class TestOctaneTransactionInitializer implements TransactionContextInitializer
{
    /** @var list<string> */
    public static array $recorded = [];

    public function __construct(private readonly TestOctaneStorageContext $context) {}

    public function initialize(ConnectionInterface $connection, ?string $panel = null): void
    {
        self::$recorded[] = $this->context->tenantTag.':'.($panel ?? 'null');
    }
}

function seedDynamicSqliteConnections(): void
{
    config()->set('database.connections.tenant_a', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('database.connections.tenant_b', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::purge('tenant_a');
    DB::purge('tenant_b');

    Relation::morphMap(['user' => User::class], false);
    foreach ([(string) config('database.default'), 'tenant_a', 'tenant_b'] as $connName) {
        if (! Schema::connection($connName)->hasTable('users')) {
            Schema::connection($connName)->create('users', static function (Blueprint $table): void {
                $table->id();
            });
            DB::connection($connName)->table('users')->insert(['id' => 1]);
        }
    }
}

beforeEach(function (): void {
    FixturePanel::reset();
    TestDynamicConnectionResolver::$activeConnection = 'tenant_a';
    TestDynamicConnectionResolver::$calls = 0;
    TestDynamicTransactionInitializer::$events = [];
    TestDynamicTransactionInitializer::$calls = 0;
});

afterEach(function (): void {
    Relation::morphMap([], false);
    FixturePanel::reset();
    DB::purge('tenant_a');
    DB::purge('tenant_b');
});

it('defers dynamic connection resolution during boot and switches storages cleanly mid-process', function (): void {
    AdminPanel::describe(static fn (PanelBuilder $panel): PanelBuilder => $panel
        ->for(User::class)
        ->default()
        ->permissions([DatabasePermission::class, DatabaseSource::make()])
        ->policies([PolicyBinding::for(DatabasePermission::Policy, DatabasePolicy::class)]),
    );

    $this->bootPanels(
        ['providers' => [AdminPanel::class]],
        config: [
            'azguard.storages.default' => [
                'connection' => null,
                'connection_resolver' => TestDynamicConnectionResolver::class,
                'transaction_initializer' => TestDynamicTransactionInitializer::class,
                'table_prefix' => 'azg_',
                'host_keys' => 'string',
            ],
        ],
    );

    // Booting panels and registry must never eagerly resolve the dynamic connection.
    expect(TestDynamicConnectionResolver::$calls)->toBe(0);

    seedDynamicSqliteConnections();

    TestDynamicConnectionResolver::$activeConnection = 'tenant_a';
    app(StorageSchema::class)->create('default');
    TestDynamicConnectionResolver::$activeConnection = 'tenant_b';
    app(StorageSchema::class)->create('default');

    $user = User::on('tenant_a')->findOrFail(1);
    $azguard = app(AzGuard::class);

    // Grant in tenant_a and verify isolation from tenant_b.
    TestDynamicConnectionResolver::$activeConnection = 'tenant_a';
    $azguard->actingAs('dynamic-test', fn () => $azguard->panel('admin')->for($user)->grantPermission(DatabasePermission::View));
    expect($azguard->check($user, DatabasePermission::View))->toBeTrue();

    TestDynamicConnectionResolver::$activeConnection = 'tenant_b';
    app()->forgetScopedInstances();
    expect($azguard->check($user, DatabasePermission::View))->toBeFalse();

    foreach (['tenant_a' => true, 'tenant_b' => false] as $name => $allowed) {
        TestDynamicConnectionResolver::$activeConnection = $name;
        $calls = TestDynamicConnectionResolver::$calls;
        $azguard->withinAuthorityTransaction('admin', function (Connection $writer) use ($name, $azguard, $calls, $allowed): void {
            expect(TestDynamicConnectionResolver::$calls)->toBe($calls + 1)
                ->and($writer)->toBe(DB::connection($name))
                ->and($writer->transactionLevel())->toBe(1)
                ->and($azguard->check(User::on($name)->findOrFail(1), DatabasePermission::View))->toBe($allowed);
        });
    }

    // Switching back restores tenant_a decision without cross-tenant contamination.
    TestDynamicConnectionResolver::$activeConnection = 'tenant_a';
    app()->forgetScopedInstances();
    expect($azguard->check($user, DatabasePermission::View))->toBeTrue();
});

it('runs transaction initializer before lockPanel on every retry attempt and preserves fail-closed authority_transaction', function (): void {
    seedDynamicSqliteConnections();

    config()->set('azguard.storages.default', [
        'connection' => null,
        'connection_resolver' => TestDynamicConnectionResolver::class,
        'transaction_initializer' => TestDynamicTransactionInitializer::class,
        'table_prefix' => 'azg_',
        'host_keys' => 'string',
    ]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);

    [, , $registry] = PanelWorld::compile([
        AdminPanel::class => static fn (PanelBuilder $panel): PanelBuilder => $panel
            ->for(User::class)
            ->default()
            ->permissions([DatabasePermission::class, DatabaseSource::make()])
            ->policies([PolicyBinding::for(DatabasePermission::Policy, DatabasePolicy::class)]),
    ]);
    app()->instance(PanelRegistry::class, $registry);

    TestDynamicConnectionResolver::$activeConnection = 'tenant_a';
    app(StorageSchema::class)->create('default');

    $storage = app(StorageRegistry::class)->get('default');

    $attempts = 0;
    $storage->mutate('admin', function () use (&$attempts, $storage): void {
        $attempts++;
        TestDynamicTransactionInitializer::$events[] = 'work:attempt'.$attempts.':'.$storage->table('panel_state')->count();

        if ($attempts === 1) {
            throw new QueryException(
                'tenant_a',
                'UPDATE azg_panel_state',
                [],
                new PDOException('SQLSTATE[HY000]: General error: 5 database is locked'),
            );
        }
    });

    expect($attempts)->toBe(2)
        ->and(TestDynamicTransactionInitializer::$events)->toBe([
            'initialize:sqlite:admin',
            'work:attempt1:1',
            'initialize:sqlite:admin',
            'work:attempt2:1',
        ]);

    // Fail-closed authority_transaction: an already-open transaction on the dynamically resolved connection is rejected without secondary connections.
    $beforeTenant = TestDynamicConnectionResolver::$activeConnection;
    $conn = DB::connection('tenant_a');
    $conn->beginTransaction();

    try {
        $user = User::on('tenant_a')->findOrFail(1);
        $decision = app(AzGuard::class)->panel('admin')->for($user)->decide(DatabasePermission::View);
        expect($decision->allowed())->toBeFalse()
            ->and($decision->reason)->toBe(DecisionReason::SourceError);

        expect(fn () => $storage->readSession(Reads::Primary))
            ->toThrow(InvalidConfigurationException::class);

        expect(fn () => $storage->withinAuthorityTransaction('admin', static fn () => null))
            ->toThrow(InvalidConfigurationException::class);
    } finally {
        if ($conn->transactionLevel() > 0) {
            $conn->rollBack();
        }
    }

    expect(TestDynamicConnectionResolver::$activeConnection)->toBe($beforeTenant);
});

it('passes non-null panel on single-panel reads and runs distinct initializer contexts in sequential snapshots on a shared PDO', function (): void {
    seedDynamicSqliteConnections();

    config()->set('azguard.storages', [
        'default' => [
            'connection' => 'tenant_a',
            'connection_resolver' => null,
            'transaction_initializer' => TestDynamicTransactionInitializer::class,
            'table_prefix' => 'azg_',
            'host_keys' => 'string',
        ],
        'reporting' => [
            'connection' => 'tenant_a',
            'connection_resolver' => null,
            'transaction_initializer' => TestDynamicTransactionInitializer::class,
            'table_prefix' => 'rep_',
            'host_keys' => 'string',
        ],
    ]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);

    app(StorageSchema::class)->create('default');
    app(StorageSchema::class)->create('reporting');

    [, , $registry] = PanelWorld::compile([
        AdminPanel::class => static fn (PanelBuilder $panel): PanelBuilder => $panel
            ->for(User::class)
            ->default()
            ->resourcePrefix(false)
            ->permissions([DatabasePermission::class, DatabaseSource::make()])
            ->policies([PolicyBinding::for(DatabasePermission::Policy, DatabasePolicy::class)]),
        CabinetPanel::class => static fn (PanelBuilder $panel): PanelBuilder => $panel
            ->for(User::class)
            ->resourcePrefix(false)
            ->permissions([DatabasePermission::class, DatabaseSource::make()->storage('reporting')])
            ->policies([PolicyBinding::for(DatabasePermission::Policy, DatabasePolicy::class)]),
    ]);
    app()->instance(PanelRegistry::class, $registry);
    app()->forgetInstance(Authorizer::class);

    $user = User::on('tenant_a')->findOrFail(1);
    $azguard = app(AzGuard::class);

    // Single-panel read must pass the known panel id to TransactionContextInitializer.
    TestDynamicTransactionInitializer::$events = [];
    expect($azguard->panel('admin')->for($user)->hasPermission(DatabasePermission::View))->toBeFalse()
        ->and(TestDynamicTransactionInitializer::$events)->not->toBeEmpty()
        ->and(TestDynamicTransactionInitializer::$events[0])->toBe('initialize:sqlite:admin');

    // Grant in reporting storage only, then evaluate both panels in one decideMany() sharing the same PDO.
    $azguard->actingAs('batch-ctx-test', fn () => $azguard->panel('cabinet')->for($user)->grantPermission(DatabasePermission::View));

    TestDynamicTransactionInitializer::$events = [];
    app()->forgetScopedInstances();
    $subject = SubjectRef::of('user', '1');
    $set = app(Authorizer::class)->decideMany([
        AccessRequest::for($subject, PermissionKey::of('admin', DatabasePermission::View->value)),
        AccessRequest::for($subject, PermissionKey::of('cabinet', DatabasePermission::View->value)),
    ]);

    expect($set->get(0)->allowed())->toBeFalse()
        ->and($set->get(1)->allowed())->toBeTrue()
        ->and(TestDynamicTransactionInitializer::$events)->toContain('initialize:sqlite:admin', 'initialize:sqlite:cabinet');

    // Direct StorageReadSession::snapshot() refuses mixing distinct initializer contexts on one snapshot.
    $storageDefault = app(StorageRegistry::class)->get('default');
    $storageReporting = app(StorageRegistry::class)->get('reporting');
    $sessionA = $storageDefault->readSession(Reads::Primary, 'admin');
    $sessionB = $storageReporting->readSession(Reads::Primary, 'cabinet');

    expect(fn () => $sessionA->snapshot(static fn (): null => null, [$sessionB]))
        ->toThrow(InvalidConfigurationException::class);
});

it('reuses a checked schema without opening a snapshot and still rejects an unknown transaction', function (): void {
    seedDynamicSqliteConnections();
    config()->set('azguard.storages.default', [
        'connection' => 'tenant_a',
        'transaction_initializer' => TestDynamicTransactionInitializer::class,
    ]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);
    app(StorageSchema::class)->create('default');
    $storage = app(StorageRegistry::class)->get('default');
    $session = $storage->readSession(Reads::Primary, 'admin');

    $session->ensureSchema();
    $session->ensureSchema();

    expect(TestDynamicTransactionInitializer::$events)->toBe(['initialize:sqlite:admin']);

    $connection = $storage->connection();
    $connection->beginTransaction();

    try {
        expect($session->ensureSchema(...))->toThrow(InvalidConfigurationException::class, 'unrecognized transaction');
    } finally {
        $connection->rollBack();
    }
});

it('resolves dynamic connections, transaction initializers, and DatabaseManager from the active Octane request sandbox', function (): void {
    seedDynamicSqliteConnections();
    TestOctaneTransactionInitializer::$recorded = [];

    $root = app();
    $root->instance(TestOctaneStorageContext::class, new TestOctaneStorageContext('testbench', 'boot'));
    config()->set('azguard.storages.default', [
        'connection' => null,
        'connection_resolver' => TestOctaneConnectionResolver::class,
        'transaction_initializer' => TestOctaneTransactionInitializer::class,
        'table_prefix' => 'azg_',
        'host_keys' => 'string',
    ]);
    $root->forgetInstance(AzGuardOptions::class);
    $root->forgetInstance(AzGuardConfig::class);
    $root->forgetInstance(StorageRegistry::class);

    // Ensure PanelRegistry and StorageRegistry are shared singletons captured against the boot container.
    $panelRegistry = $root->make(PanelRegistry::class);
    $storageRegistry = $root->make(StorageRegistry::class);
    $storage = $storageRegistry->get('default');

    $sandboxA = clone $root;
    $sandboxA->instance(PanelRegistry::class, $panelRegistry);
    $sandboxA->instance(TestOctaneStorageContext::class, new TestOctaneStorageContext('tenant_a', 'req-a'));
    $dbA = new DatabaseManager($sandboxA, $root->make('db.factory'));
    $sandboxA->instance('db', $dbA);
    $sandboxA->instance(DatabaseManager::class, $dbA);

    $sandboxB = clone $root;
    $sandboxB->instance(PanelRegistry::class, $panelRegistry);
    $sandboxB->instance(TestOctaneStorageContext::class, new TestOctaneStorageContext('tenant_b', 'req-b'));
    $dbB = new DatabaseManager($sandboxB, $root->make('db.factory'));
    $sandboxB->instance('db', $dbB);
    $sandboxB->instance(DatabaseManager::class, $dbB);

    try {
        Container::setInstance($sandboxA);
        $connA = $storage->connection();
        $storage->initializeTransactionContext($connA, 'admin');

        expect($connA->getName())->toBe('tenant_a')
            ->and($connA)->toBe($dbA->connection('tenant_a'))
            ->and($connA)->not->toBe($root->make('db')->connection('tenant_a'));

        Container::setInstance($sandboxB);
        $connB = $storage->connection();
        $storage->initializeTransactionContext($connB, 'cabinet');

        expect($connB->getName())->toBe('tenant_b')
            ->and($connB)->toBe($dbB->connection('tenant_b'))
            ->and($connB)->not->toBe($root->make('db')->connection('tenant_b'));
    } finally {
        Container::setInstance($root);
    }

    expect(TestOctaneTransactionInitializer::$recorded)->toBe(['req-a:admin', 'req-b:cabinet'])
        ->and($storage->connection()->getName())->toBe('testbench');
});
