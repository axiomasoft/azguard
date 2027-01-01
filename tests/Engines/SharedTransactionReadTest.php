<?php

declare(strict_types=1);

use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use AzGuard\Panels\TransactionReads;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Internal\StorageMutation;
use AzGuard\Tests\Engines\Support\AuthorityProcess;
use AzGuard\Tests\Engines\Support\CacheEngineWorld;
use AzGuard\Tests\Fixtures\Authorization\Cache\CacheWorld;
use AzGuard\Tests\Fixtures\Sources\Database\DatabaseWorld;

beforeEach(fn () => CacheEngineWorld::seed());
afterEach(fn () => CacheEngineWorld::clean());

it('allows concurrent host readers and orders a competing revoke after the protected work', function (bool $commit): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads(), StateRefresh::Check);
    $worker = new AuthorityProcess;
    $connection = DatabaseWorld::storage()->connection();
    $other = app('db')->connection('secondary');
    $connection->beginTransaction();

    try {
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();
        $other->transaction(function () use ($other): void {
            expect($other->table('azg_panel_state')->where('panel', 'admin')->lock('for share nowait')->first())->not->toBeNull();
        });
        $worker->send(['mode' => 'revoke']);
        CacheEngineWorld::waitForLock($worker->connectionId);
        $connection->table('users')->where('id', 1)->update(['department' => 'sales']);
        $commit ? $connection->commit() : $connection->rollBack();
        expect($worker->receive()['committed'])->toBeTrue()
            ->and($connection->table('users')->where('id', 1)->value('department'))->toBe($commit ? 'sales' : null)
            ->and($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::NotGranted);
    } finally {
        $connection->rollBack(0);
        $worker->close();
    }
})->with([true, false])->group('pg');

it('ignores a warm request memo and leaves shared entries unchanged when a revoke already committed', function (): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads());
    $store = app('cache')->store('array')->getStore();
    $entries = static fn (): array => (new ReflectionProperty($store, 'storage'))->getValue($store);
    $worker = new AuthorityProcess;

    try {
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();
        $before = $entries();
        expect($before)->not->toBeEmpty();
        $worker->command(['mode' => 'revoke']);
        $connection = DatabaseWorld::storage()->connection();
        $connection->transaction(function () use ($engine, $panel): void {
            expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::NotGranted);
        });
        expect($entries())->toEqual($before);
        app()->forgetScopedInstances();
        expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::NotGranted);
    } finally {
        $worker->close();
    }
})->group('pg');

it('refuses stale snapshots and read-only hosts without aborting them', function (string $mode): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads());
    $connection = DatabaseWorld::storage()->connection();
    $connection->transaction(function () use ($connection, $engine, $panel, $mode): void {
        $connection->statement('SET TRANSACTION '.$mode);
        expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::SourceError)
            ->and($connection->scalar('select 1'))->toBe(1);
    });
})->with(['ISOLATION LEVEL REPEATABLE READ', 'ISOLATION LEVEL SERIALIZABLE', 'READ ONLY'])->group('pg');

it('rejects direct or nested authority writes and prevents a reader becoming a grant writer', function (): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads());
    $storage = DatabaseWorld::storage();
    $connection = $storage->connection();
    $connection->beginTransaction();

    try {
        $storage->mutate('admin', static function (StorageMutation $mutation): void {
            $mutation->table('permission_grants')->delete();
            $mutation->touch('admin');
        });
        expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::SourceError);
    } finally {
        $connection->rollBack();
    }
    $connection->transaction(function () use ($engine, $panel, $storage, $connection): void {
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue()
            ->and(fn () => $storage->mutate('admin', fn () => null))->toThrow(InvalidConfigurationException::class);
        $connection->table('azg_permission_grants')->delete();
        expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::SourceError);
    });
    DatabaseWorld::insert('permission', [DatabaseWorld::row('permission')]);
    expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();
})->group('pg');

it('binds the shared lock to the panel, primary PDO, fiber and exact Laravel savepoint', function (): void {
    $source = DatabaseSource::make()->withSharedTransactionReads();
    [, $frame] = DatabaseWorld::compile($source);
    $connection = DatabaseWorld::storage()->connection();
    $connection->beginTransaction();

    try {
        $root = $source->openReadSession($frame);
        expect(fn () => $root->state('other'))->toThrow(InvalidConfigurationException::class)
            ->and(fn () => DatabaseWorld::storage()->readSession(Reads::Default, 'admin', TransactionReads::Locked))->toThrow(InvalidConfigurationException::class)
            ->and(fn () => (new Fiber(fn () => $source->openReadSession($frame)))->start())->toThrow(InvalidConfigurationException::class)
            ->and(fn () => (new Fiber(fn () => $root->confirm()))->start())->toThrow(InvalidConfigurationException::class);
        $connection->beginTransaction();
        $child = $source->openReadSession($frame);
        $child->confirm();
        $connection->rollBack();
        $connection->beginTransaction();
        expect(fn () => $child->confirm())->toThrow(InvalidConfigurationException::class);
        $source->openReadSession($frame)->confirm();
        $connection->commit();
        $root->confirm();
        $connection->rollBack();
        $connection->beginTransaction();
        expect(fn () => $root->confirm())->toThrow(InvalidConfigurationException::class);
        $source->openReadSession($frame)->confirm();
    } finally {
        $connection->rollBack(0);
    }
})->group('pg');

it('rejects unregistered raw transactions and raw PDO transaction replacement', function (): void {
    $source = DatabaseSource::make()->withSharedTransactionReads();
    [, $frame] = DatabaseWorld::compile($source);
    $connection = DatabaseWorld::storage()->connection();
    $pdo = $connection->getPdo();
    $pdo->beginTransaction();

    try {
        expect(fn () => $source->openReadSession($frame))->toThrow(InvalidConfigurationException::class);
    } finally {
        $pdo->rollBack();
    }
    $connection->beginTransaction();

    try {
        $session = $source->openReadSession($frame);
        $pdo->rollBack();
        $pdo->beginTransaction();
        expect(fn () => $session->confirm())->toThrow(InvalidConfigurationException::class);
    } finally {
        $connection->rollBack(0);
    }
})->group('pg');

it('authorizes only the immutable snapshot and sees revocation at the next snapshot without publishing to cache', function (bool $commit): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads(TransactionReads::LockedOrSnapshot));
    $connection = DatabaseWorld::storage()->connection();
    $worker = new AuthorityProcess;
    $store = app('cache')->store('array')->getStore();
    $entries = static fn (): array => (new ReflectionProperty($store, 'storage'))->getValue($store);

    try {
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();
        $before = $entries();
        expect($before)->not->toBeEmpty();

        $connection->beginTransaction();
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();
        // A revocation does not wait behind readers that cannot change application data.
        expect($worker->command(['mode' => 'revoke'])['committed'])->toBeTrue();
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue()
            ->and($connection->scalar('select pg_current_xact_id_if_assigned()'))->toBeNull();
        $commit ? $connection->commit() : $connection->rollBack();

        $connection->transaction(function () use ($engine, $panel, $connection): void {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::NotGranted);
        });
        expect($entries())->toEqual($before);
        $connection->transaction(function () use ($engine, $panel): void {
            expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::NotGranted);
        });
        app()->forgetScopedInstances();
        expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::NotGranted);
    } finally {
        $connection->rollBack(0);
        $worker->close();
    }
})->with([true, false])->group('pg');

it('never silently changes the selected transaction contract', function (TransactionReads $allowed, string $mode): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads($allowed));
    $connection = DatabaseWorld::storage()->connection();
    $connection->transaction(function () use ($connection, $engine, $panel, $mode): void {
        $connection->statement('SET TRANSACTION ISOLATION LEVEL '.$mode);
        expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::SourceError)
            ->and($connection->scalar('select 1'))->toBe(1);
    });
})->with([
    [TransactionReads::Locked, 'REPEATABLE READ READ ONLY'],
    [TransactionReads::Snapshot, 'READ COMMITTED READ WRITE'],
    [TransactionReads::LockedOrSnapshot, 'READ COMMITTED READ ONLY'],
    [TransactionReads::LockedOrSnapshot, 'REPEATABLE READ READ WRITE'],
    [TransactionReads::LockedOrSnapshot, 'SERIALIZABLE READ ONLY'],
])->group('pg');

it('pins the read-only snapshot to one role, search path, savepoint and backend transaction', function (): void {
    $source = DatabaseSource::make()->withSharedTransactionReads(TransactionReads::Snapshot);
    [, $frame] = DatabaseWorld::compile($source);
    $connection = DatabaseWorld::storage()->connection();
    $pdo = $connection->getPdo();
    $connection->beginTransaction();

    try {
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $root = $source->openReadSession($frame);
        $connection->beginTransaction();
        $child = $source->openReadSession($frame);
        $child->confirm();
        $connection->statement('SET LOCAL search_path = pg_catalog');
        expect(fn () => $child->confirm())->toThrow(InvalidConfigurationException::class);
        $connection->rollBack();
        expect(fn () => $child->confirm())->toThrow(InvalidConfigurationException::class);
        $root->confirm();

        $pdo->rollBack();
        $pdo->beginTransaction();
        $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        expect(fn () => $root->confirm())->toThrow(InvalidConfigurationException::class)
            ->and(fn () => $source->openReadSession($frame))->toThrow(InvalidConfigurationException::class);
    } finally {
        $connection->rollBack(0);
    }
})->group('pg');
