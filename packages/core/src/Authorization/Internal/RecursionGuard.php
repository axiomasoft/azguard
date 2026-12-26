<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Exceptions\Authorization\RecursionDetectedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use Closure;
use Fiber;
use Packman\Attributes\Internal;

/**
 * @internal Fiber-aware re-entrancy guard preventing recursive authorization and qualification loops on the same
 * panel, subject, operation, and scope.
 */
#[Internal]
final class RecursionGuard
{
    /** @var array<string, true> */
    private array $active = [];

    public function operationKey(Panel $panel, AccessRequest $request): string
    {
        return $this->composeKey(
            $panel,
            $request->subject(),
            $request->permission()->full(),
            ($request->tenant() ?? TenantRef::global())->key(),
            ($request->context() ?? AssignmentScopeRef::global())->key(),
        );
    }

    public function scopeKey(Panel $panel, SubjectRef $subject, string $operation, AccessScope $scope): string
    {
        return $this->composeKey($panel, $subject, $operation, $scope->tenant->key(), $scope->context->key());
    }

    public function assertNotActive(string $key, string $message): void
    {
        if (isset($this->active[$key])) {
            throw new RecursionDetectedException($message);
        }
    }

    public function enter(string $key, string $message): void
    {
        $this->assertNotActive($key, $message);
        $this->active[$key] = true;
    }

    public function leave(string $key): void
    {
        unset($this->active[$key]);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function guard(string $key, string $message, Closure $callback): mixed
    {
        $this->enter($key, $message);

        try {
            return $callback();
        } finally {
            $this->leave($key);
        }
    }

    private function composeKey(Panel $panel, SubjectRef $subject, string $operation, string $tenantKey, string $contextKey): string
    {
        return IdentityCodec::compose([
            $panel->id(),
            $subject->type(),
            $subject->id(),
            $operation,
            $tenantKey,
            $contextKey,
            (string) (Fiber::getCurrent() === null ? 0 : spl_object_id(Fiber::getCurrent())),
        ]);
    }
}
