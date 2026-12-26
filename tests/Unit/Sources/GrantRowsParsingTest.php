<?php

declare(strict_types=1);

use AzGuard\Exceptions\Storage\UnsupportedDirectWriteException;
use AzGuard\Sources\Database\Internal\GrantRows;

it('parses valid prefixed grant identifiers and rejects malformed or out-of-range ones', function (): void {
    expect(GrantRows::parseGrantId('role:1'))->toBe(['role', 1])
        ->and(GrantRows::parseGrantId('permission:9007199254740991'))->toBe(['permission', 9007199254740991])
        ->and(GrantRows::parseGrantId('role:0'))->toBeNull()
        ->and(GrantRows::parseGrantId('role:-5'))->toBeNull()
        ->and(GrantRows::parseGrantId('role:01'))->toBeNull()
        ->and(GrantRows::parseGrantId('unknown:1'))->toBeNull()
        ->and(GrantRows::parseGrantId('role:99999999999999999999'))->toBeNull()
        ->and(GrantRows::parseGrantId('123'))->toBeNull();
});

it('parses row primary keys after the prefix and rejects invalid keys', function (): void {
    expect(GrantRows::parseRowId('role:42'))->toBe(42)
        ->and(GrantRows::parseRowId('permission:7', 'permission'))->toBe(7);

    expect(fn () => GrantRows::parseRowId('role:0'))
        ->toThrow(UnsupportedDirectWriteException::class, 'grant id is outside the integer key range');

    expect(fn () => GrantRows::parseRowId('permission:99999999999999999999', 'permission'))
        ->toThrow(UnsupportedDirectWriteException::class, 'permission id is outside the integer key range');

    expect(fn () => GrantRows::parseRowId('no-colon'))
        ->toThrow(UnsupportedDirectWriteException::class);
});
