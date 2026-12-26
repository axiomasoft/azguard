<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\RecursionGuard;
use AzGuard\Exceptions\Authorization\RecursionDetectedException;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelCompiler;
use AzGuard\Panels\Internal\PanelRecipe;

it('detects re-entrancy on the same key and releases keys on normal exit or exception', function (): void {
    $guard = new RecursionGuard;
    $panel = (new PanelCompiler)->compile(new PanelRecipe('alpha'));
    $subject = SubjectRef::of('user', '1');
    $scope = AccessScope::in(TenantRef::global());
    $key = $guard->scopeKey($panel, $subject, 'contributions.qualify', $scope);

    $result = $guard->guard($key, 'recursive', function () use ($guard, $key): string {
        expect(fn () => $guard->enter($key, 'recursive'))
            ->toThrow(RecursionDetectedException::class, 'recursive');

        return 'ok';
    });

    expect($result)->toBe('ok');

    // Released after normal exit.
    expect($guard->guard($key, 'recursive', static fn (): bool => true))->toBeTrue();

    // Released even when the guarded closure throws.
    expect(fn () => $guard->guard($key, 'recursive', static function (): never {
        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    expect($guard->guard($key, 'recursive', static fn (): string => 'recovered'))->toBe('recovered');
});

it('isolates recursion keys across concurrent Fibers', function (): void {
    $guard = new RecursionGuard;
    $panel = (new PanelCompiler)->compile(new PanelRecipe('alpha'));
    $subject = SubjectRef::of('user', '1');
    $scope = AccessScope::in(TenantRef::global());

    $first = new Fiber(static function () use ($guard, $panel, $subject, $scope): string {
        $key = $guard->scopeKey($panel, $subject, 'contributions.qualify', $scope);

        return $guard->guard($key, 'recursive', static function (): string {
            Fiber::suspend('inside-first');

            return 'done-first';
        });
    });

    $second = new Fiber(static function () use ($guard, $panel, $subject, $scope): string {
        $key = $guard->scopeKey($panel, $subject, 'contributions.qualify', $scope);

        return $guard->guard($key, 'recursive', static fn (): string => 'done-second');
    });

    expect($first->start())->toBe('inside-first')
        ->and($second->start())->toBeNull()
        ->and($second->getReturn())->toBe('done-second')
        ->and($first->resume())->toBeNull()
        ->and($first->getReturn())->toBe('done-first');
});
