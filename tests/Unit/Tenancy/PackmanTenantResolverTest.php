<?php

declare(strict_types=1);

use AzGuard\Exceptions\Identity\InvalidIdentityException;
use AzGuard\Tenancy\PackmanTenantResolver;
use Illuminate\Http\Request;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;

it('uses only the current host scope and the configured tenant alias', function (): void {
    $host = new class implements ContextResolverInterface
    {
        public ?ScopeRef $scope = null;

        public function current(): ?ScopeRef
        {
            return $this->scope;
        }
    };
    $resolver = new PackmanTenantResolver($host, 'org');
    $request = Request::create('/?tenant=ignored');
    expect(fn () => $resolver->resolve($request))->toThrow(ScopeUnavailableException::class);

    foreach (['007', '0', 'acct:42'] as $id) {
        $host->scope = new ScopeRef($id);
        expect($resolver->resolve($request)->key())->toBe('org:'.$id);
    }
    foreach (['global', 'system'] as $id) {
        $host->scope = new ScopeRef($id);
        expect($resolver->resolve($request)->isGlobal())->toBeTrue();
    }
    $host->scope = new ScopeRef(str_repeat('x', 65));
    expect(fn () => $resolver->resolve($request))->toThrow(InvalidIdentityException::class);
});
