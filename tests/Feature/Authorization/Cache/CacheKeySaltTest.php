<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\CacheKeySaltProvider;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\StateRefresh;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Schema\StorageSchema;
use AzGuard\Tests\Fixtures\Authorization\AuthorizationWorld;
use AzGuard\Tests\Fixtures\Authorization\Cache\CacheWorld;
use AzGuard\Tests\Fixtures\Authorization\Cache\FencedCacheSource;
use AzGuard\Tests\Fixtures\Sources\Database\DatabaseWorld;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

final class TestMutableSaltProvider implements CacheKeySaltProvider
{
    /** @var array<string, string> */
    public static array $dimensions = ['role' => 'viewer', 'epoch' => '1'];

    public static int $calls = 0;

    public function saltDimensions(EvaluationContext $context): array
    {
        self::$calls++;

        return self::$dimensions;
    }
}

beforeEach(function (): void {
    TestMutableSaltProvider::$dimensions = ['role' => 'viewer', 'epoch' => '1'];
    TestMutableSaltProvider::$calls = 0;
    config([
        'azguard.cache.namespace' => 'salt-test',
        'azguard.cache.signing_key' => str_repeat('s', 32),
    ]);
});

it('canonicalizes salt dimensions with length-prefixed framing and prevents delimiter collisions', function (): void {
    $tenant = TenantRef::global();
    $tuple = [
        StateToken::of('default', 'admin', 'inc-1', 1, 1, 'fp-1'),
        SubjectRef::of('user', '1'),
        $tenant,
        [AccessScope::in($tenant)],
        'source',
        'primary',
        'authority',
        1,
        null,
    ];

    $ordered = PermissionSetCache::key(...[...$tuple, ['a' => '1', 'b' => '2']]);
    $reversed = PermissionSetCache::key(...[...$tuple, ['b' => '2', 'a' => '1']]);
    expect($reversed)->toBe($ordered);

    $colonLeft = PermissionSetCache::key(...[...$tuple, ['a:b' => 'c']]);
    $colonRight = PermissionSetCache::key(...[...$tuple, ['a' => 'b:c']]);
    expect($colonLeft)->not->toBe($colonRight);

    $pairOne = PermissionSetCache::key(...[...$tuple, ['r' => '1:2', 'e' => '3']]);
    $pairTwo = PermissionSetCache::key(...[...$tuple, ['r' => '1', 'e' => '2:3']]);
    expect($pairOne)->not->toBe($pairTwo);

    $emptyMap = PermissionSetCache::key(...[...$tuple, []]);
    $emptyKeyVal = PermissionSetCache::key(...[...$tuple, ['' => '']]);
    expect($emptyMap)->not->toBe($emptyKeyVal);
});

it('invalidates cached permission sets on salt change while remaining compatible with serializable_classes false', function (): void {
    config()->set('cache.serializable_classes', false);
    config()->set('azguard.cache.salt_provider', TestMutableSaltProvider::class);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetScopedInstances();

    $source = new FencedCacheSource;
    $source->reuse = Volatility::Stable;
    $source->direct = [AuthorizationWorld::grant()];
    [$engine, $panel, $request] = AuthorizationWorld::compile($source, static fn (PanelBuilder $builder): PanelBuilder => $builder->cache('array'));

    expect($engine->decide($panel, $request)->allowed())->toBeTrue()
        ->and($source->grantReads)->toBe(1)
        ->and(TestMutableSaltProvider::$calls)->toBeGreaterThanOrEqual(1);

    // Same salt dimensions in a new request scope hit the signed shared cache entry under serializable_classes = false.
    app()->forgetScopedInstances();
    expect($engine->decide($panel, $request)->allowed())->toBeTrue()
        ->and($source->grantReads)->toBe(1);

    // Changing the salt dimension immediately misses the stale entry even before any grant revocation occurs.
    $source->direct = [];
    TestMutableSaltProvider::$dimensions = ['role' => 'restricted', 'epoch' => '2'];
    app()->forgetScopedInstances();

    expect($engine->decide($panel, $request)->allowed())->toBeFalse()
        ->and($source->grantReads)->toBe(2);
});

it('skips cache publication when a host salt changes during source materialization', function (): void {
    app()->instance(CacheKeySaltProvider::class, new TestMutableSaltProvider);
    $source = new FencedCacheSource;
    $source->reuse = Volatility::Stable;
    $source->read = static function () use ($source): iterable {
        yield AuthorizationWorld::grant();
        TestMutableSaltProvider::$dimensions['epoch'] = '2';
        $source->read = null;
    };
    [$engine, $panel, $request] = AuthorizationWorld::compile($source, static fn (PanelBuilder $builder): PanelBuilder => $builder->cache('array'));

    expect($engine->decide($panel, $request)->allowed())->toBeTrue()
        ->and($engine->decide($panel, $request)->allowed())->toBeFalse()
        ->and($source->grantReads)->toBe(2);
});

it('skips database cache publication when a host salt changes during the assignment read', function (bool $batch): void {
    app()->instance(CacheKeySaltProvider::class, new TestMutableSaltProvider);
    app(StorageSchema::class)->create('default');
    DatabaseWorld::insert('permission', [DatabaseWorld::row('permission')]);
    [$engine, $panel] = CacheWorld::database(DatabaseSource::make(), StateRefresh::Check);
    $request = DatabaseWorld::request();
    $reads = 0;
    DB::listen(static function (QueryExecuted $query) use (&$reads): void {
        if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'azg_role_grants') && ++$reads === 1) {
            TestMutableSaltProvider::$dimensions['epoch'] = '2';
        }
    });

    $decision = $batch ? $engine->decideMany([$request])->get(0) : $engine->decide($panel, $request);

    expect($decision->allowed())->toBeTrue()
        ->and($reads)->toBe(1)
        ->and($engine->decide($panel, $request)->allowed())->toBeTrue()
        ->and($reads)->toBe(2);
})->with([false, true]);
