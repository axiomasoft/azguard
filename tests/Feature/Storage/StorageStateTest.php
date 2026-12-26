<?php

declare(strict_types=1);

use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Exceptions\Storage\StorageMismatchException;
use AzGuard\Panels\Reads;
use AzGuard\Storage\Internal\Storage;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Schema\StorageSchema;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;

it('rejects absent or incompatible storage state before work starts', function (string $changed): void {
    $storage = app(StorageRegistry::class)->get('default');
    $schema = app(StorageSchema::class);
    $schema->drop('default');
    $schema->create('default');
    $called = false;

    try {
        if ($changed === 'table') {
            $storage->connection()->getSchemaBuilder()->drop('azg_storage_state');
        } elseif ($changed === 'row') {
            $storage->table('storage_state')->delete();
        } elseif ($changed === 'malformed') {
            $storage->table('storage_state')->update(['schema' => '[]']);
        } elseif ($changed === 'host_keys') {
            config()->set('azguard.storages.default.host_keys', 'uuid');
            app()->forgetInstance(AzGuardOptions::class);
            app()->forgetInstance(AzGuardConfig::class);
            app()->forgetInstance(StorageRegistry::class);
            $storage = app(StorageRegistry::class)->get('default');
        } else {
            $found = $storage->schema();
            $found[$changed] = match ($changed) {
                'version' => 99, 'identity_codec' => 2, default => 'other',
            };
            $storage->table('storage_state')->update(['schema' => json_encode($found)]);
        }
        $work = function () use (&$called): void {
            $called = true;
        };
        expect(fn () => $storage->mutate('admin', $work))->toThrow(StorageMismatchException::class);
        expect(fn () => $storage->state('admin'))->toThrow(StorageMismatchException::class);
        expect($called)->toBeFalse();
    } finally {
        $schema->drop('default');
    }
})->with(['table', 'row', 'malformed', 'host_keys', 'storage_id', 'prefix', 'identity_codec', 'version']);

it('checks schema once per object and accepts reordered JSON keys', function (): void {
    $storage = app(StorageRegistry::class)->get('default');
    $schema = app(StorageSchema::class);
    $schema->drop('default');
    $schema->create('default');

    try {
        $storage->table('storage_state')->update(['schema' => json_encode(array_reverse($storage->schema(), true))]);
        expect($storage->state('admin'))->toBeNull();
        $storage->table('storage_state')->delete();
        $storage->mutate('admin', fn () => null);
        expect($storage->state('admin')->version)->toBe(0);
    } finally {
        $schema->drop('default');
    }
});

it('differentiates StorageReadSession authorityIdentity across search_path, schema, and prefix configs', function (): void {
    $makeIdentity = static function (array $extra): string {
        $pdo = new PDO('sqlite::memory:');
        $connection = new SQLiteConnection($pdo, ':memory:', $extra['prefix'] ?? '', [
            'name' => 'tenant_shared',
            'driver' => 'sqlite',
            'database' => ':memory:',
            'host' => 'db.internal',
            'port' => 5432,
            ...$extra,
        ]);
        $storage = new Storage('default', $connection);

        return $storage->readSession(Reads::Primary)->authorityIdentity();
    };

    $schemaA = $makeIdentity(['search_path' => 'tenant_a']);
    $schemaB = $makeIdentity(['search_path' => 'tenant_b']);
    $legacySchemaA = $makeIdentity(['schema' => 'tenant_a']);
    $legacySchemaB = $makeIdentity(['schema' => 'tenant_b']);
    $prefixA = $makeIdentity(['prefix' => 'ta_']);
    $prefixB = $makeIdentity(['prefix' => 'tb_']);

    expect($schemaA)->not->toBe($schemaB)
        ->and($legacySchemaA)->not->toBe($legacySchemaB)
        ->and($prefixA)->not->toBe($prefixB)
        ->and($schemaA)->toBe($makeIdentity(['search_path' => 'tenant_a']));
});

it('re-verifies storage_state when a named dynamic connection is reconfigured to another database', function (): void {
    $fileA = sys_get_temp_dir().'/azguard-reconfig-a-'.bin2hex(random_bytes(6)).'.sqlite';
    $fileB = sys_get_temp_dir().'/azguard-reconfig-b-'.bin2hex(random_bytes(6)).'.sqlite';
    touch($fileA);
    touch($fileB);

    try {
        config()->set('database.connections.tenant_reconfig', ['driver' => 'sqlite', 'database' => $fileA, 'prefix' => '']);
        DB::purge('tenant_reconfig');

        $storage = new Storage(
            'tenant_reconfig_storage',
            null,
            'azg_',
            'string',
            static fn () => DB::connection('tenant_reconfig'),
        );
        app(StorageRegistry::class)->register($storage);
        app(StorageSchema::class)->create('tenant_reconfig_storage');

        // First mutation on fileA validates and caches fileA's connection fingerprint.
        $storage->mutate('admin', static fn (): null => null);
        expect($storage->state('admin')?->version)->toBe(0);

        // Reconfigure the same named connection to fileB with a mismatched storage_state.
        DB::purge('tenant_reconfig');
        config()->set('database.connections.tenant_reconfig', ['driver' => 'sqlite', 'database' => $fileB, 'prefix' => '']);
        app(StorageSchema::class)->create('tenant_reconfig_storage');
        $mismatched = $storage->schema();
        $mismatched['storage_id'] = 'different_storage';
        DB::connection('tenant_reconfig')->table('azg_storage_state')->where('id', 1)->update([
            'schema' => json_encode($mismatched, JSON_THROW_ON_ERROR),
        ]);

        expect(fn () => $storage->mutate('admin', static fn (): null => null))
            ->toThrow(StorageMismatchException::class);
    } finally {
        DB::purge('tenant_reconfig');
        @unlink($fileA);
        @unlink($fileB);
    }
});
