<?php

declare(strict_types=1);

use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\EvaluatesAutomaticRoles;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\ProvidesRoles;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Roles\Attributes\NotGrantable;
use AzGuard\Roles\Attributes\Role;
use AzGuard\Roles\BaseRole;
use AzGuard\Roles\GrantedAutomatically;
use AzGuard\Tests\Fixtures\Authorization\AuthorizationWorld;
use AzGuard\Tests\Fixtures\Authorization\GeneratedSource;
use Illuminate\Database\Eloquent\Model;

#[Role('live-auto')]
#[NotGrantable]
final class TestLiveAutomaticRole extends BaseRole implements GrantedAutomatically
{
    public function permissions(): array
    {
        return ['orders.view'];
    }

    public function appliesTo(Model $subject, AccessScope $scope): bool
    {
        return false;
    }
}

final class TestCustomAutomaticRoleSource implements EvaluatesAutomaticRoles, ProvidesPermissions, ProvidesRoleGrants, ProvidesRoles
{
    public bool $active = true;

    public int $reads = 0;

    public function id(): string
    {
        return 'custom-automatic';
    }

    public function isDynamic(): bool
    {
        return false;
    }

    public function volatility(): Volatility
    {
        return Volatility::Request;
    }

    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        return [new PermissionDefinition('orders.view', PermissionAuthority::Grants)];
    }

    public function roles(Panel $panel): iterable
    {
        return [new TestLiveAutomaticRole];
    }

    public function roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        $this->reads++;

        if (! $this->active) {
            return [];
        }

        return [RoleContribution::of(RoleKey::of($context->panel()->id(), 'live-auto'), $scopes[0], $this->id(), origin: 'automatic')];
    }
}

it('bypasses the permission-set cache for custom EvaluatesAutomaticRoles sources when live automatic roles exist', function (): void {
    config([
        'azguard.cache.namespace' => 'auto-role-test',
        'azguard.cache.signing_key' => str_repeat('a', 32),
    ]);

    $source = new TestCustomAutomaticRoleSource;
    [$engine, $panel, $request] = AuthorizationWorld::compile(
        new GeneratedSource,
        static fn (PanelBuilder $builder): PanelBuilder => $builder->cache('array'),
        extra: [$source],
    );

    expect($engine->decide($panel, $request)->allowed())->toBeTrue()
        ->and($source->reads)->toBe(1);

    // Toggling the live condition must be observed immediately within the same request without serving cached contributions.
    $source->active = false;

    expect($engine->decide($panel, $request)->allowed())->toBeFalse()
        ->and($source->reads)->toBe(2);
});
