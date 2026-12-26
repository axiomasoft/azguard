<?php

declare(strict_types=1);

use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Policies\Decides;
use AzGuard\Policies\Internal\PolicyAttributeReader;
use AzGuard\Policies\PolicyFor;

enum TestStringPermissionEnum: string
{
    case View = 'orders.view';
    case Edit = 'orders.edit';
}

enum TestIntBackedEnum: int
{
    case One = 1;
}

enum TestPureUnitEnum
{
    case Marker;
}

#[PolicyFor(TestStringPermissionEnum::class)]
class TestValidParentPolicy
{
    #[Decides(TestStringPermissionEnum::View)]
    public function view(): bool
    {
        return true;
    }

    #[Decides(TestStringPermissionEnum::Edit)]
    public static function staticIgnored(): bool
    {
        return true;
    }
}

final class TestInheritedChildPolicy extends TestValidParentPolicy
{
    #[Decides(TestStringPermissionEnum::Edit)]
    public function edit(): bool
    {
        return true;
    }
}

#[PolicyFor(TestIntBackedEnum::class)]
final class TestIntEnumPolicy {}

#[PolicyFor(TestPureUnitEnum::class)]
final class TestPureEnumPolicy {}

it('validates #[PolicyFor] strictly as a string-backed enum', function (): void {
    expect(PolicyAttributeReader::policyFor(TestValidParentPolicy::class, 'admin'))
        ->toBe(TestStringPermissionEnum::class)
        ->and(PolicyAttributeReader::policyFor(TestInheritedChildPolicy::class, 'admin'))
        ->toBeNull();

    expect(fn () => PolicyAttributeReader::policyFor(TestIntEnumPolicy::class, 'admin'))
        ->toThrow(DefinitionException::class, 'string-backed permission enum');

    expect(fn () => PolicyAttributeReader::policyFor(TestPureEnumPolicy::class, 'admin'))
        ->toThrow(DefinitionException::class, 'string-backed permission enum');
});

it('scans #[Decides] methods with ownOnly filtering and ignores static methods', function (): void {
    expect(PolicyAttributeReader::decides(TestInheritedChildPolicy::class, ownOnly: true))
        ->toBe([['method' => 'edit', 'permission' => TestStringPermissionEnum::Edit]]);

    expect(PolicyAttributeReader::decides(TestInheritedChildPolicy::class, ownOnly: false))
        ->toBe([
            ['method' => 'edit', 'permission' => TestStringPermissionEnum::Edit],
            ['method' => 'view', 'permission' => TestStringPermissionEnum::View],
        ]);
});

it('resolves enum case names by backing value', function (): void {
    expect(PolicyAttributeReader::enumCaseName(TestStringPermissionEnum::class, 'orders.view'))->toBe('View')
        ->and(PolicyAttributeReader::enumCaseName(TestStringPermissionEnum::class, 'orders.missing'))->toBeNull();
});
