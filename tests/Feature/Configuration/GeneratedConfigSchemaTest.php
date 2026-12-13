<?php

declare(strict_types=1);

use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Filament\Configuration\AzGuardFilamentOptions;
use Opis\JsonSchema\Validator;
use Packman\Config\Exceptions\InvalidConfiguration;

it('accepts optional scaffold runtime configuration in the generated core schema', function (array $scaffold): void {
    $config = ['scaffold' => $scaffold];
    expect(AzGuardOptions::fromArray($config, 'azguard'))->toBeInstanceOf(AzGuardOptions::class);
    $schema = json_decode(file_get_contents(__DIR__.'/../../../packages/core/resources/schemas/config.schema.json'));
    $data = (object) ['azguard' => (object) ['scaffold' => (object) $scaffold]];
    expect((new Validator)->validate($data, $schema)->isValid())->toBeTrue();
})->with([
    'empty' => [[]],
    'namespace only' => [['namespace' => 'App\\Access']],
    'path only' => [['path' => 'app/Access']],
    'both' => [['namespace' => 'App\\Access', 'path' => 'app/Access']],
]);

it('accepts nullable and nonempty manages runtime configuration in the generated Filament schema', function (?array $manages): void {
    $config = ['manages' => $manages];
    expect(AzGuardFilamentOptions::fromArray($config, 'azguard-filament')->manages)->toBe($manages);
    $schema = json_decode(file_get_contents(__DIR__.'/../../../packages/filament/resources/schemas/config.schema.json'));
    expect((new Validator)->validate((object) ['azguard-filament' => (object) $config], $schema)->isValid())->toBeTrue();
})->with(['all panels' => [null], 'no panels' => [[]], 'one panel' => [['admin']]]);

it('accepts multiple independently configured named storages through the runtime and generated schema', function (): void {
    $storages = [
        'a' => ['connection' => null],
        'tenant_shard-1' => ['table_prefix' => 'tenant_', 'host_keys' => 'uuid'],
        str_repeat('z', 64) => ['connection' => 'reporting'],
    ];
    $options = AzGuardOptions::fromArray(['storages' => $storages]);
    expect(array_keys($options->storages()))->toBe(array_keys($storages));

    $schema = json_decode((string) file_get_contents(__DIR__.'/../../../packages/core/resources/schemas/config.schema.json'));
    $data = (object) ['azguard' => (object) ['storages' => (object) array_map(static fn (array $storage): object => (object) $storage, $storages)]];
    expect((new Validator)->validate($data, $schema)->isValid())->toBeTrue();
});

it('rejects invalid storage names and malformed entries in the runtime and generated schema', function (string $name, array $entry): void {
    $storages = ['default' => ['connection' => null], $name => $entry];
    expect(fn () => AzGuardOptions::fromArray(['storages' => $storages]))->toThrow(InvalidConfiguration::class);

    $schema = json_decode((string) file_get_contents(__DIR__.'/../../../packages/core/resources/schemas/config.schema.json'));
    $data = (object) ['azguard' => (object) ['storages' => (object) array_map(static fn (array $storage): object => (object) $storage, $storages)]];
    expect((new Validator)->validate($data, $schema)->isValid())->toBeFalse();
})->with([
    'too long' => [str_repeat('z', 65), ['connection' => null]],
    'starts with a digit' => ['1shard', ['connection' => null]],
    'nested path' => ['a.b', ['connection' => null]],
    'unknown option' => ['shard', ['other' => 'value']],
    'invalid option type' => ['shard', ['table_prefix' => false]],
]);
