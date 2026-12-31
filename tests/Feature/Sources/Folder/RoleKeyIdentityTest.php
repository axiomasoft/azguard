<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Tests\Fixtures\Authorization\AuthorizationWorld;
use AzGuard\Tests\Fixtures\Authorization\Cache\CacheSource;
use AzGuard\Tests\Fixtures\Authorization\GeneratedSource;
use AzGuard\Tests\Fixtures\Guards\Shop\ShopWorld;
use AzGuard\Tests\Fixtures\Guards\Shop\Store;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Log;

beforeEach(fn () => ShopWorld::seed());
afterEach(fn () => Relation::morphMap([], false));

it('ignores removed former and third party NotGrantable keys with actionable notices', function (string $key, string $reason, ?string $current): void {
    Store::query()->delete();
    $contribution = RoleContribution::of(RoleKey::of('shop', $key), AccessScope::in(TenantRef::global()), 'folder', origin: 'automatic');
    $registry = ShopWorld::compile([new GeneratedSource(roles: [$contribution])]);
    Log::spy();
    expect(app(Authorizer::class)->decide($registry->get('shop'), ShopWorld::request()->traced())->reason)->toBe(DecisionReason::NotGranted);
    Log::shouldHaveReceived('notice')->once()->with('AzGuard ignored role contribution.', Mockery::on(fn (array $context): bool => $context['reason'] === $reason && $context['current_key'] === $current));
})->with([['removed', 'unknown_role', null], ['old-seller', 'former_role_key', 'seller'], ['root', 'not_grantable_role', 'root']]);

it('deduplicates ignored role notices per request', function (): void {
    Store::query()->delete();
    $contribution = RoleContribution::of(RoleKey::of('shop', 'old-seller'), AccessScope::in(TenantRef::global()), 'folder', origin: 'automatic');
    $registry = ShopWorld::compile([new GeneratedSource(roles: [$contribution])]);
    $panel = $registry->get('shop');
    $authorizer = app(Authorizer::class);
    $request = ShopWorld::request();
    Log::spy();

    expect($authorizer->decide($panel, $request)->reason)->toBe(DecisionReason::NotGranted)
        ->and($authorizer->decide($panel, $request)->reason)->toBe(DecisionReason::NotGranted);
    Log::shouldHaveReceived('notice')->once();

    app()->forgetScopedInstances();
    expect($authorizer->decide($panel, $request)->reason)->toBe(DecisionReason::NotGranted);
    Log::shouldHaveReceived('notice')->twice();
});

it('caches compiled index even when a non-automatic panel has a stale role contribution', function (): void {
    $staleRole = RoleContribution::of(RoleKey::of('admin', 'missing'), AccessScope::in(TenantRef::global()), 'cache');
    $cacheSource = new CacheSource(roles: [$staleRole]);
    [$engine, $cachePanel, $cacheRequest] = AuthorizationWorld::compile($cacheSource);
    Log::spy();

    expect($engine->decide($cachePanel, $cacheRequest)->reason)->toBe(DecisionReason::NotGranted)
        ->and($engine->decide($cachePanel, $cacheRequest)->reason)->toBe(DecisionReason::NotGranted)
        ->and(app(PermissionSetCache::class)->hasCompiledIndexes($cachePanel->id()))->toBeTrue();
    Log::shouldHaveReceived('notice')->once();
});
