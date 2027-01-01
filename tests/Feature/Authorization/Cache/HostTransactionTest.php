<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\Authorization\Internal\EvaluationFrame;
use AzGuard\AzGuard;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\GrantCondition;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\UnknownPanelException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\BeforeResult;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Schema\StorageSchema;
use AzGuard\Tests\Fixtures\Authorization\Cache\CacheWorld;
use AzGuard\Tests\Fixtures\Panels\ArraySource;
use AzGuard\Tests\Fixtures\Panels\User;
use AzGuard\Tests\Fixtures\Sources\Database\DatabasePermission;
use AzGuard\Tests\Fixtures\Sources\Database\DatabaseWorld;
use Illuminate\Database\Connection;

beforeEach(function (): void {
    app(StorageSchema::class)->create('default');
    DatabaseWorld::insert('permission', [DatabaseWorld::row('permission')]);
});

it('keeps application data and grants atomic through the public entry point and never caches tentative reads', function (bool $commit): void {
    config(['azguard.cache.namespace' => 'host-grant', 'azguard.cache.signing_key' => str_repeat('g', 32)]);
    CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads());
    $azguard = app(AzGuard::class);
    $connection = DatabaseWorld::storage()->connection();
    $connection->table('users')->insert(['id' => 2]);
    $panel = $azguard->panel('admin');
    $subject = $panel->for(User::query()->findOrFail(1));
    $other = $panel->for(User::query()->findOrFail(2));
    $store = app('cache')->store('array')->getStore();
    $entries = static fn (): mixed => (new ReflectionProperty($store, 'storage'))->getValue($store);
    expect($subject->hasPermission(DatabasePermission::Edit))->toBeFalse();
    $before = $entries();
    expect($before)->not->toBeEmpty();

    $work = function (Connection $writer) use ($connection, $subject, $other, $commit, $entries, $before): string {
        expect($writer)->toBe($connection)->and($writer->transactionLevel())->toBe(1);
        $writer->table('users')->where('id', 1)->update(['department' => 'legal']);
        $subject->grantPermission(DatabasePermission::Edit);
        expect($subject->hasPermission(DatabasePermission::Edit))->toBeTrue()
            ->and($other->hasPermission(DatabasePermission::Edit))->toBeFalse()
            ->and($entries())->toEqual($before);

        if (! $commit) {
            throw new RuntimeException('abort provisioning');
        }

        return 'provisioned';
    };

    if ($commit) {
        expect($azguard->withinAuthorityTransaction('admin', $work))->toBe('provisioned');
    } else {
        expect(fn () => $azguard->withinAuthorityTransaction('admin', $work))->toThrow(RuntimeException::class, 'abort provisioning');
        expect($entries())->toEqual($before);
    }

    expect($connection->transactionLevel())->toBe(0)
        ->and($connection->table('users')->where('id', 1)->value('department'))->toBe($commit ? 'legal' : 'sales')
        ->and($subject->hasPermission(DatabasePermission::Edit))->toBe($commit);
    app()->forgetScopedInstances();
    expect($subject->hasPermission(DatabasePermission::Edit))->toBe($commit);
})->with([true, false]);

it('leaves retries of the application callback to the caller', function (): void {
    CacheWorld::database(DatabaseSource::make());
    $calls = 0;
    $work = static function () use (&$calls): never {
        $calls++;

        throw new PDOException('SQLSTATE[HY000]: General error: 5 database is locked');
    };
    expect(fn () => app(AzGuard::class)->withinAuthorityTransaction('admin', $work))->toThrow(PDOException::class);
    expect($calls)->toBe(1);
});

it('rejects unknown panels and open roots before running application code', function (): void {
    CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads());
    $azguard = app(AzGuard::class);
    $work = static fn () => throw new LogicException('must not run');
    $enter = static fn () => $azguard->withinAuthorityTransaction('admin', $work);
    expect(fn () => $azguard->withinAuthorityTransaction('missing', $work))->toThrow(UnknownPanelException::class);
    $assertRejected = static fn () => expect($enter)->toThrow(InvalidConfigurationException::class);
    $connection = DatabaseWorld::storage()->connection();
    $connection->transaction($assertRejected);
    $azguard->withinAuthorityTransaction('admin', $assertRejected);

    $pdo = $connection->getPdo();
    $pdo->beginTransaction();

    try {
        $assertRejected();
    } finally {
        $pdo->rollBack();
    }

    CacheWorld::database(new ArraySource);
    $assertRejected();
});

it('locks panel state before host work and refreshes live subject policies on the joint write handle', function (): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make(), configure: fn (PanelBuilder $p) => $p->grantConditions([new class implements GrantCondition
    {
        public function allows(Grant|RoleContribution $grant, AccessRequest $request, EvaluationContext $context): bool
        {
            expect($context)->toBeInstanceOf(EvaluationFrame::class);
            expect($context->authorityTransaction)->not->toBeNull();

            return $context->subjectModel()?->getAttribute('department') === 'sales';
        }
    }]));
    $storage = DatabaseWorld::storage();
    $before = $storage->state('admin')->version;
    $result = $engine->withinAuthorityTransaction($panel, function () use ($storage, $engine, $panel): string {
        expect($storage->authorityTransaction('admin'))->not->toBeNull();
        $source = DatabaseSource::make();
        [, $frame] = DatabaseWorld::compile($source);
        expect($source->openReadSession($frame)->transaction())->toBe($storage->authorityTransaction('admin'));
        $storage->connection()->table('users')->where('id', 1)->update(['department' => 'legal']);
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeFalse();
        $storage->connection()->table('users')->where('id', 1)->update(['department' => 'sales']);
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();

        return 'host result';
    });
    expect($result)->toBe('host result')->and($storage->state('admin')->version)->toBe($before)
        ->and($storage->authorityTransaction())->toBeNull();
});

it('refuses joint helper entry inside an unknown or recognized open transaction', function (bool $recognized): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make());
    $storage = DatabaseWorld::storage();
    $entry = fn () => $engine->withinAuthorityTransaction($panel, static fn (): string => 'unreachable');

    if ($recognized) {
        $storage->mutate('admin', function () use ($entry): void {
            expect($entry)->toThrow(InvalidConfigurationException::class);
        });
    } else {
        $storage->connection()->transaction(function () use ($entry, $storage, $engine, $panel): void {
            expect($entry)->toThrow(InvalidConfigurationException::class);
            $storage->mutate('admin', function () use ($engine, $panel): void {
                expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::SourceError);
            });
        });
    }
})->with([false, true]);

it('rejects a marker in another Fiber or for an unlocked panel without adopting that transaction', function (): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make());
    $storage = DatabaseWorld::storage();
    $storage->mutate('admin', function () use ($storage, $engine, $panel): void {
        expect(fn () => $storage->authorityTransaction('other'))->toThrow(InvalidConfigurationException::class);
        $fiber = new Fiber(fn () => $engine->decide($panel, DatabaseWorld::request()));
        $fiber->start();
        expect($fiber->getReturn()->reason)->toBe(DecisionReason::SourceError);
        expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();
    });
});

it('cannot reuse a capability after root rollback and replacement at the same transaction depth', function (): void {
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make());
    $storage = DatabaseWorld::storage();
    expect(function () use ($storage, $engine, $panel): void {
        $storage->mutate('admin', function () use ($storage, $engine, $panel): void {
            $connection = $storage->connection();
            $connection->rollBack();
            $connection->beginTransaction();
            expect($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::SourceError);
        });
    })->toThrow(InvalidConfigurationException::class);
    expect($storage->authorityTransaction())->toBeNull()->and($storage->connection()->transactionLevel())->toBe(0);
});

it('retains an early before veto without inspecting DB authority in another execution context', function (): void {
    $source = DatabaseSource::make();
    [$panel] = DatabaseWorld::compile($source, before: fn (AccessRequest $request, EvaluationContext $context): BeforeResult => BeforeResult::Deny);
    $engine = app(Authorizer::class);
    DatabaseWorld::storage()->mutate('admin', function () use ($engine, $panel): void {
        $fiber = new Fiber(fn () => $engine->decide($panel, DatabaseWorld::request()));
        $fiber->start();
        expect($fiber->getReturn()->reason)->toBe(DecisionReason::Hook);
    });
});
