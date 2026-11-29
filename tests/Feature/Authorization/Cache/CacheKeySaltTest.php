<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\CacheKeySaltProvider;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Tests\Fixtures\Authorization\AuthorizationWorld;
use AzGuard\Tests\Fixtures\Authorization\Cache\FencedCacheSource;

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
