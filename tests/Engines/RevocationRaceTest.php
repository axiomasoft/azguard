<?php

declare(strict_types=1);

use AzGuard\Facades\AzGuard;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Panels\StateRefresh;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tests\Engines\Support\AuthorityProcess;
use AzGuard\Tests\Engines\Support\CacheEngineWorld;
use AzGuard\Tests\Fixtures\Authorization\Cache\CacheWorld;
use AzGuard\Tests\Fixtures\Panels\User;
use AzGuard\Tests\Fixtures\Sources\Database\DatabasePermission;
use AzGuard\Tests\Fixtures\Sources\Database\DatabaseWorld;
use Illuminate\Database\Connection;

beforeEach(fn () => CacheEngineWorld::seed());
afterEach(fn () => CacheEngineWorld::clean());

it('observes independent root commit with Primary check and new request; records request window', function (StateRefresh $refresh): void {
    $worker = new AuthorityProcess;

    try {
        [$engine, $panel] = CacheWorld::database(DatabaseSource::make(), $refresh);
        $before = $engine->decide($panel, DatabaseWorld::request());
        expect($before->allowed())->toBeTrue();
        $commit = $worker->command(['mode' => 'revoke']);
        expect($commit['committed'])->toBeTrue();

        if ($refresh === StateRefresh::Request) {
            expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();
            app()->forgetScopedInstances();
        }
        $after = $engine->decide($panel, DatabaseWorld::request());
        expect($after->reason)->toBe(DecisionReason::NotGranted)
            ->and($after->state->version())->toBe($commit['version'])
            ->and($after->state->version())->toBeGreaterThan($before->state->version());
    } finally {
        $worker->close();
    }
})->with([StateRefresh::Request, StateRefresh::Check])->group('engines');

it('publishes the host record and the checked grant to other sessions together', function (bool $commit): void {
    CacheWorld::database(DatabaseSource::make()->withSharedTransactionReads());
    $other = app('db')->connection('secondary');
    $visible = static fn (): bool => $other->table('azg_permission_grants')->where('permission', DatabasePermission::Edit->value)->exists();
    $department = static fn (): mixed => $other->table('users')->where('id', 1)->value('department');
    $subject = AzGuard::panel('admin')->for(User::query()->findOrFail(1));
    expect($subject->hasPermission(DatabasePermission::Edit))->toBeFalse();

    $work = function (Connection $writer) use ($subject, $visible, $department, $commit): void {
        $subject->grantPermission(DatabasePermission::Edit);
        $writer->table('users')->where('id', 1)->update(['department' => 'legal']);
        expect($subject->hasPermission(DatabasePermission::Edit))->toBeTrue()
            ->and($visible())->toBeFalse()
            ->and($department())->toBeNull();

        if (! $commit) {
            throw new RuntimeException('abort provisioning');
        }
    };

    if ($commit) {
        AzGuard::withinAuthorityTransaction('admin', $work);
    } else {
        expect(fn () => AzGuard::withinAuthorityTransaction('admin', $work))->toThrow(RuntimeException::class, 'abort provisioning');
    }

    expect($visible())->toBe($commit)
        ->and($department())->toBe($commit ? 'legal' : null)
        ->and($subject->hasPermission(DatabasePermission::Edit))->toBe($commit);
})->with([true, false])->group('engines');

it('rolls back protected host work before a waiting independent revoke commits', function (): void {
    $worker = new AuthorityProcess;
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make(), StateRefresh::Check);
    $storage = DatabaseWorld::storage();
    $connection = $storage->connection();
    $original = $connection->table('users')->where('id', 1)->value('department');
    $version = $storage->state('admin')->version;

    try {
        try {
            AzGuard::withinAuthorityTransaction('admin', function (Connection $writer) use ($engine, $panel, $connection, $worker): void {
                expect($writer)->toBe($connection);
                $worker->send(['mode' => 'revoke']);
                CacheEngineWorld::waitForLock($worker->connectionId);
                expect($engine->decide($panel, DatabaseWorld::request())->allowed())->toBeTrue();
                $writer->table('users')->where('id', 1)->update(['department' => 'rolled-back']);

                throw new RuntimeException('abort host work');
            });
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toBe('abort host work');
        }
        $commit = $worker->receive();
        app()->forgetScopedInstances();
        expect($commit['committed'])->toBeTrue()
            ->and($commit['version'])->toBe($version + 1)
            ->and($connection->table('users')->where('id', 1)->value('department'))->toBe($original)
            ->and($engine->decide($panel, DatabaseWorld::request())->reason)->toBe(DecisionReason::NotGranted);
    } finally {
        $worker->close();
    }
})->group('engines');
