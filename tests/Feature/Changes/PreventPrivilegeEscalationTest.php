<?php

declare(strict_types=1);

use AzGuard\Changes\Change;
use AzGuard\Changes\ChangeResult;
use AzGuard\Changes\ChangeStatus;
use AzGuard\Changes\GrantDetails;
use AzGuard\Changes\Internal\ActingActor;
use AzGuard\Changes\PreventPrivilegeEscalation;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Exceptions\Changes\ChangeCancelledException;
use AzGuard\Facades\AzGuard;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\RoleKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Roles\BaseRole;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tests\Fixtures\Changes\ChangeWorld as W;
use AzGuard\Tests\Fixtures\Changes\FixedGuard;
use AzGuard\Tests\Fixtures\Changes\Roles\RootRole;
use AzGuard\Tests\Fixtures\Crm\CrmWorld;
use AzGuard\Tests\Fixtures\Crm\Guards\Crm\Scopes\ProjectScope;
use AzGuard\Tests\Fixtures\Crm\Models\Organization;
use AzGuard\Tests\Fixtures\Crm\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

beforeEach(function (): void {
    CrmWorld::seed();
});

afterEach(function (): void {
    CrmWorld::resetRuntime();
});

it('blocks non-super-admin actors from granting a super-admin role', function (): void {
    $panel = W::panel([PreventPrivilegeEscalation::class]);
    $version = W::version();

    // User 1 holds seller on project 1 (non-super-admin) and tries to grant super-admin role tenant-admin.
    expect(fn () => W::grant($panel, 'tenant-admin', 3, 1, actor: ActorRef::of('crm.user', 1)))
        ->toThrow(ChangeCancelledException::class, 'super-admin role')
        ->and(W::version())->toBe($version);
});

it('blocks non-super-admin actors from granting a role or permission they do not hold in that scope', function (): void {
    $panel = W::panel([PreventPrivilegeEscalation::class]);
    $version = W::version();

    // User 1 holds analyst (clients.view, clients.view_any) on project 2, NOT clients.update, and holds nothing on project 5.
    expect(fn () => W::grant($panel, 'seller', 2, 2, actor: ActorRef::of('crm.user', 1)))
        ->toThrow(ChangeCancelledException::class, 'does not hold permission')
        ->and(fn () => W::grant($panel, 'seller', 1, 5, actor: ActorRef::of('crm.user', 1)))
        ->toThrow(ChangeCancelledException::class, 'does not hold permission')
        ->and(fn () => W::pipeline()->grant($panel, W::tenant(1), W::user(2), W::permission('clients.update'), W::project(2), actor: ActorRef::of('crm.user', 1)))
        ->toThrow(ChangeCancelledException::class, 'does not hold permission')
        ->and(fn () => W::pipeline()->grant($panel, W::tenant(1), W::user(2), W::permission('clients.*'), W::project(2), actor: ActorRef::of('crm.user', 1)))
        ->toThrow(ChangeCancelledException::class, 'does not hold permission')
        ->and(W::version())->toBe($version);
});

it('blocks non-super-admin actors from granting wildcard permissions in a dynamic panel', function (): void {
    $panel = W::dynamicPanel([PreventPrivilegeEscalation::class]);
    $version = W::version();

    // Even though user 1 holds all current static clients.* permissions on project 1 via seller,
    // wildcard permission grants on a dynamic panel would confer future dynamic permissions.
    expect(fn () => W::pipeline()->grant($panel, W::tenant(1), W::user(2), W::permission('clients.*'), W::project(1), actor: ActorRef::of('crm.user', 1)))
        ->toThrow(ChangeCancelledException::class, 'dynamic panel')
        ->and(W::version())->toBe($version);
});

it('blocks non-super-admin actors from granting a role with wildcard patterns in a dynamic panel', function (): void {
    $dynamicPanel = CrmWorld::compile(static function (PanelBuilder $panel): void {
        $panel->roles([RootRole::class, DynamicWildcardRole::class])
            ->changing([PreventPrivilegeEscalation::class]);
    }, [CrmWorld::database()->dynamicPermissions()]);
    $version = W::version();

    // User 1 holds seller (all current static clients.* permissions) on project 1, not super-admin.
    expect(fn () => W::grant($dynamicPanel, 'clients-wildcard', 2, 1, actor: ActorRef::of('crm.user', 1)))
        ->toThrow(ChangeCancelledException::class, 'dynamic panel')
        ->and(W::version())->toBe($version);

    // Super-admin (user 3) can grant the wildcard role on a dynamic panel.
    expect(W::grant($dynamicPanel, 'clients-wildcard', 2, 1, actor: ActorRef::of('crm.user', 3))->status)
        ->toBe(ChangeStatus::Applied);

    // Non-super-admin can still grant a wildcard role on a static panel when holding all matching permissions.
    $staticPanel = CrmWorld::compile(static function (PanelBuilder $panel): void {
        $panel->roles([RootRole::class, DynamicWildcardRole::class])
            ->changing([PreventPrivilegeEscalation::class]);
    });
    expect(W::grant($staticPanel, 'clients-wildcard', 1, 1, actor: ActorRef::of('crm.user', 3))->status)->toBe(ChangeStatus::Applied);
    expect(W::grant($staticPanel, 'clients-wildcard', 2, 1, actor: ActorRef::of('crm.user', 1))->status)->toBe(ChangeStatus::Unchanged);
});

it('allows non-super-admin actors to grant roles and permissions they already hold in the same scope', function (): void {
    $panel = W::panel([PreventPrivilegeEscalation::class]);

    // User 1 holds seller (clients.view, clients.update, clients.view_any) in org 1 / project 1.
    $roleResult = W::grant($panel, 'analyst', 2, 1, actor: ActorRef::of('crm.user', 1));
    $permissionResult = W::pipeline()->grant($panel, W::tenant(1), W::user(2), W::permission('clients.view'), W::project(1), actor: ActorRef::of('crm.user', 1));

    expect($roleResult->status)->toBe(ChangeStatus::Applied)
        ->and($permissionResult->status)->toBe(ChangeStatus::Applied);
});

it('allows super-admin actors to grant super-admin roles and arbitrary permissions', function (): void {
    $panel = W::panel([PreventPrivilegeEscalation::class]);

    // User 3 holds tenant-admin (super-admin) in org 1 / project 1.
    $superAdminResult = W::grant($panel, 'tenant-admin', 1, 1, actor: ActorRef::of('crm.user', 3));
    $wildcardResult = W::pipeline()->grant($panel, W::tenant(1), W::user(2), W::permission('clients.*'), W::project(1), actor: ActorRef::of('crm.user', 3));

    expect($superAdminResult->status)->toBe(ChangeStatus::Applied)
        ->and($wildcardResult->status)->toBe(ChangeStatus::Applied);
});

it('allows system and console operations without blocking', function (): void {
    $panel = W::panel([PreventPrivilegeEscalation::class]);

    $systemResult = W::grant($panel, 'tenant-admin', 1, 1, actor: ActorRef::system('seeder'));
    $consoleResult = W::pipeline()->grant($panel, W::tenant(1), W::user(2), W::permission('clients.update'), W::project(1), actor: null);

    expect($systemResult->status)->toBe(ChangeStatus::Applied)
        ->and($consoleResult->status)->toBe(ChangeStatus::Applied);
});

it('blocks actors who are not members of the target tenant and allows revocations', function (): void {
    $panel = W::panel([PreventPrivilegeEscalation::class]);

    // User 4 is an outsider not belonging to org 1.
    expect(fn () => W::pipeline()->grant($panel, W::tenant(1), W::user(2), W::permission('clients.view'), W::project(1), actor: ActorRef::of('crm.user', 4)))
        ->toThrow(ChangeCancelledException::class, 'not a member of tenant');

    // Revocations are not privilege escalations and remain permitted by this pipe.
    $revoked = W::pipeline()->revoke($panel, W::tenant(1), W::user(1), W::role('seller'), W::project(1), actor: ActorRef::of('crm.user', 2));

    expect($revoked->status)->toBe(ChangeStatus::Applied);
});

it('checks an update that extends a grant like a new grant and lets one that shortens it proceed', function (): void {
    $panel = W::panel([PreventPrivilegeEscalation::class]);
    $until = CarbonImmutable::now('UTC')->addDay()->startOfSecond();
    $granted = W::grant($panel, 'tenant-admin', 1, 1, until: $until->toDateTimeImmutable(), actor: ActorRef::system('seeder'));
    $id = $granted->record?->id ?? '';
    $update = static fn (?CarbonImmutable $to) => W::pipeline()->update($panel, W::tenant(1), 'manual', $id,
        new GrantDetails(until: $to?->toDateTimeImmutable()), actor: ActorRef::of('crm.user', 2));

    expect(fn () => $update(null))->toThrow(ChangeCancelledException::class, 'super-admin role')
        ->and(fn () => $update($until->addDay()))->toThrow(ChangeCancelledException::class, 'super-admin role')
        ->and($update($until->subHour())->status)->toBe(ChangeStatus::Applied);
});

it('checks the acting user under the identity the subject resolver of the panel gives', function (): void {
    // User 3 holds the super-admin role tenant-admin; the panel says that the model of user 3 is the subject 1.
    $panel = W::panel([PreventPrivilegeEscalation::class], static function (PanelBuilder $panel): void {
        $panel->subjectResolver(new class implements SubjectResolver
        {
            public function resolve(mixed $value): SubjectRef
            {
                return $value instanceof SubjectRef ? $value : SubjectRef::of('crm.user', 1);
            }

            public function model(SubjectRef $reference): ?Model
            {
                return User::query()->find($reference->id());
            }
        });
    });
    $user = User::query()->findOrFail(3);

    expect(fn () => AzGuard::actingAs($user, static fn () => W::grant($panel, 'tenant-admin', 2, 1)))
        ->toThrow(ChangeCancelledException::class, 'super-admin role');

    AzGuard::actingAs($user, static fn () => W::grant($panel, 'analyst', 2, 1));
    expect(array_column(W::rows(), 'actor_id'))->toContain('1')->not->toContain('3');
});

it('resolves the guard-authenticated actor model through the panel subject resolver', function (): void {
    FixedGuard::$user = null;
    Auth::extend('crm-fixed-escalation', static fn (): FixedGuard => new FixedGuard);
    config(['auth.guards.web' => ['driver' => 'crm-fixed-escalation']]);
    Auth::forgetGuards();

    $observedActorModel = null;
    $panel = W::panel([
        static function (Change $change, Closure $next) use (&$observedActorModel): ChangeResult {
            $observedActorModel = $change->context()->actorModel;

            return $next($change);
        },
        PreventPrivilegeEscalation::class,
    ], static function (PanelBuilder $panel): void {
        $panel->subjectResolver(new class implements SubjectResolver
        {
            public function resolve(mixed $value): SubjectRef
            {
                return $value instanceof SubjectRef ? $value : SubjectRef::of('crm.user', 1);
            }

            public function model(SubjectRef $reference): ?Model
            {
                return User::query()->find($reference->id());
            }
        });
    });

    try {
        FixedGuard::$user = User::query()->findOrFail(3);

        expect(fn () => W::grant($panel, 'tenant-admin', 2, 1))
            ->toThrow(ChangeCancelledException::class, 'super-admin role')
            ->and($observedActorModel?->getKey())->toBe(1);
    } finally {
        FixedGuard::$user = null;
    }
});

/**
 * Runs a callback with `app()->runningInConsole()` forced to the given value.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function withRunningInConsole(bool $running, Closure $callback): mixed
{
    $app = app();
    $property = new ReflectionProperty($app, 'isRunningInConsole');
    $previous = $property->getValue($app);
    $property->setValue($app, $running);

    try {
        return $callback();
    } finally {
        $property->setValue($app, $previous);
    }
}

it('blocks an authenticated user not accepted by the panel from bypassing escalation checks', function (bool $inConsole): void {
    FixedGuard::$user = null;
    Auth::extend('crm-fixed-unaccepted', static fn (): FixedGuard => new FixedGuard);
    config(['auth.guards.web' => ['driver' => 'crm-fixed-unaccepted']]);
    Auth::forgetGuards();

    $panel = W::panel([PreventPrivilegeEscalation::class]);
    $until = CarbonImmutable::now('UTC')->addDay()->startOfSecond();
    $existing = W::grant($panel, 'tenant-admin', 1, 1, until: $until->toDateTimeImmutable(), actor: ActorRef::system('seeder'));
    $grantId = $existing->record?->id ?? '';
    $version = W::version();

    try {
        FixedGuard::$user = Organization::query()->findOrFail(1);

        withRunningInConsole($inConsole, function () use ($panel, $grantId, $until, $version): void {
            expect(fn () => W::grant($panel, 'tenant-admin', 1, 1))
                ->toThrow(ChangeCancelledException::class, 'not an accepted subject')
                ->and(fn () => W::pipeline()->update($panel, W::tenant(1), 'manual', $grantId,
                    new GrantDetails(until: $until->addDay()->toDateTimeImmutable())))
                ->toThrow(ChangeCancelledException::class, 'not an accepted subject')
                ->and(W::version())->toBe($version);
        });
    } finally {
        FixedGuard::$user = null;
    }
})->with(['web request' => false, 'console flag set' => true]);

it('blocks a non-Model authenticatable or a user rejected by subjectResolver', function (string $case): void {
    $guard = new class implements Guard
    {
        public static Model|Authenticatable|null $user = null;

        public function check(): bool
        {
            return self::$user !== null;
        }

        public function guest(): bool
        {
            return self::$user === null;
        }

        /** @return mixed */
        public function user()
        {
            return self::$user;
        }

        public function id(): mixed
        {
            return self::$user?->getAuthIdentifier();
        }

        /** @param array<string, mixed> $credentials */
        public function validate(array $credentials = []): bool
        {
            return false;
        }

        public function hasUser(): bool
        {
            return self::$user !== null;
        }

        public function setUser(Authenticatable $user): static
        {
            return $this;
        }
    };
    $guard::$user = null;
    Auth::extend('crm-any-auth', static fn (): Guard => $guard);
    config(['auth.guards.web' => ['driver' => 'crm-any-auth']]);
    Auth::forgetGuards();

    $panel = W::panel([PreventPrivilegeEscalation::class], $case === 'rejected-resolver'
        ? static function (PanelBuilder $panel): void {
            $panel->subjectResolver(new class implements SubjectResolver
            {
                public function resolve(mixed $value): SubjectRef
                {
                    if ($value instanceof SubjectRef) {
                        return $value;
                    }

                    throw new RuntimeException('Rejected by resolver.');
                }

                public function model(SubjectRef $reference): ?Model
                {
                    return User::query()->find($reference->id());
                }
            });
        }
        : null);

    $nonModel = new class implements Authenticatable
    {
        public function getAuthIdentifierName(): string
        {
            return 'id';
        }

        public function getAuthIdentifier(): int
        {
            return 99;
        }

        public function getAuthPasswordName(): string
        {
            return 'password';
        }

        public function getAuthPassword(): string
        {
            return '';
        }

        public function getRememberToken(): ?string
        {
            return null;
        }

        public function setRememberToken($value): void {}

        public function getRememberTokenName(): string
        {
            return '';
        }
    };

    try {
        $guard::$user = $case === 'non-model' ? $nonModel : User::query()->findOrFail(1);

        withRunningInConsole(false, function () use ($panel): void {
            expect(fn () => W::grant($panel, 'tenant-admin', 1, 1))
                ->toThrow(ChangeCancelledException::class, 'not an accepted subject');
        });
    } finally {
        $guard::$user = null;
    }
})->with(['non-model', 'rejected-resolver']);

it('blocks an unaccepted authenticated user on the default guard when the panel declares no guard', function (): void {
    FixedGuard::$user = null;
    Auth::extend('crm-fixed-default', static fn (): FixedGuard => new FixedGuard);
    config(['auth.guards.web' => ['driver' => 'crm-fixed-default'], 'auth.defaults.guard' => 'web']);
    Auth::forgetGuards();

    $registry = new PanelRegistry(app());
    $registry->register(GuardlessEscalationPanel::class);
    $registry->freeze();
    app()->instance(PanelRegistry::class, $registry);
    app()->forgetScopedInstances();
    $panel = $registry->get('guardless');

    try {
        FixedGuard::$user = Organization::query()->findOrFail(1);

        withRunningInConsole(false, function () use ($panel): void {
            expect(fn () => W::pipeline()->grant($panel, TenantRef::global(), W::user(1), RoleKey::of('guardless', 'guardless-admin'), AssignmentScopeRef::global()))
                ->toThrow(ChangeCancelledException::class, 'not an accepted subject');
        });
    } finally {
        FixedGuard::$user = null;
    }
});

it('keeps console, queue, explicit system actor, and explicit null actor working when no user is authenticated', function (): void {
    FixedGuard::$user = null;
    Auth::extend('crm-fixed-guest', static fn (): FixedGuard => new FixedGuard);
    config(['auth.guards.web' => ['driver' => 'crm-fixed-guest']]);
    Auth::forgetGuards();

    $panel = W::panel([PreventPrivilegeEscalation::class]);

    expect(W::grant($panel, 'tenant-admin', 1, 1)->status)->toBe(ChangeStatus::Applied)
        ->and(withRunningInConsole(false, static fn () => W::grant($panel, 'tenant-admin', 1, 1))->status)->toBe(ChangeStatus::Unchanged)
        ->and(AzGuard::actingAs('seeder', static fn () => W::grant($panel, 'tenant-admin', 3, 1))->status)->toBe(ChangeStatus::Unchanged)
        ->and(app(ActingActor::class)->run(null, static fn () => W::grant($panel, 'tenant-admin', 2, 2))->status)->toBe(ChangeStatus::Applied);
});

final class DynamicWildcardRole extends BaseRole
{
    public function key(): string
    {
        return 'clients-wildcard';
    }

    public function permissions(): array
    {
        return ['clients.*'];
    }

    public function scopes(): array
    {
        return [ProjectScope::make()];
    }
}

final class GuardlessAdminRole extends BaseRole
{
    public function key(): string
    {
        return 'guardless-admin';
    }

    public function superAdmin(): bool
    {
        return true;
    }

    public function permissions(): array
    {
        return [];
    }
}

final class GuardlessEscalationPanel extends PanelProvider
{
    public static function getId(): string
    {
        return 'guardless';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel->for(User::class)
            ->roles([GuardlessAdminRole::class])
            ->permissions([DatabaseSource::make()])
            ->changing([PreventPrivilegeEscalation::class]);
    }
}
