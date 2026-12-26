<?php

declare(strict_types=1);

use AzGuard\AzGuardServiceProvider;
use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\CacheKeySaltProvider;
use AzGuard\Contracts\Catalog\PermissionCatalog;
use AzGuard\Contracts\NullCacheKeySaltProvider;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Storage\TransactionContextInitializer;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\NullTransactionContextInitializer;
use Illuminate\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Opis\JsonSchema\Validator;
use Packman\Config\Exceptions\InvalidConfiguration;

it('accepts valid cache salt provider and storage SPI classes and defaults to null objects', function (): void {
    $defaults = AzGuardOptions::fromArray([]);

    expect($defaults->cacheSaltProvider())->toBeNull()
        ->and($defaults->storageConnectionResolvers())->toBe([])
        ->and($defaults->storageTransactionInitializers())->toBe([])
        ->and(app(CacheKeySaltProvider::class))->toBeInstanceOf(NullCacheKeySaltProvider::class);

    $nullInitializer = new NullTransactionContextInitializer;
    expect($nullInitializer)->toBeInstanceOf(TransactionContextInitializer::class);

    $configured = AzGuardOptions::fromArray([
        'cache' => ['salt_provider' => NullCacheKeySaltProvider::class],
        'storages' => [
            'default' => [
                'connection' => null,
                'connection_resolver' => stdClass::class,
                'transaction_initializer' => NullTransactionContextInitializer::class,
                'table_prefix' => 'azg_',
                'host_keys' => null,
            ],
        ],
    ]);

    expect($configured->cacheSaltProvider())->toBe(NullCacheKeySaltProvider::class)
        ->and($configured->storageConnectionResolvers())->toBe(['default' => stdClass::class])
        ->and($configured->storageTransactionInitializers())->toBe(['default' => NullTransactionContextInitializer::class]);
});

it('fails closed on unknown cache or storage configuration keys under schema and repository parsing', function (): void {
    expect(fn () => AzGuardOptions::fromArray([
        'cache' => ['unknown_salt_key' => 'nope'],
    ]))->toThrow(InvalidConfiguration::class);

    expect(fn () => AzGuardOptions::fromArray([
        'storages' => ['default' => ['unknown_resolver_key' => 'nope']],
    ]))->toThrow(InvalidConfiguration::class);

    expect(fn () => AzGuardConfig::fromRepository(new Repository([
        'azguard' => ['cache' => ['unknown_key' => true]],
    ])))->toThrow(InvalidConfigurationException::class);

    expect(fn () => AzGuardConfig::fromRepository(new Repository([
        'azguard' => ['storages' => ['default' => ['unknown_key' => true]]],
    ])))->toThrow(InvalidConfigurationException::class);
});

it('rejects non-existent class names and wrong interface implementations at runtime resolution', function (): void {
    expect(fn () => AzGuardOptions::fromArray([
        'cache' => ['salt_provider' => 'AzGuard\\DoesNot\\ExistProvider'],
    ]))->toThrow(InvalidConfiguration::class);

    expect(fn () => AzGuardOptions::fromArray([
        'storages' => ['default' => ['connection_resolver' => 'AzGuard\\DoesNot\\ExistResolver']],
    ]))->toThrow(InvalidConfiguration::class);

    expect(fn () => AzGuardOptions::fromArray([
        'storages' => ['default' => ['transaction_initializer' => 'AzGuard\\DoesNot\\ExistInitializer']],
    ]))->toThrow(InvalidConfiguration::class);

    config()->set('azguard.cache.salt_provider', stdClass::class);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetScopedInstances();
    expect(fn () => app(CacheKeySaltProvider::class))->toThrow(InvalidConfigurationException::class);

    $badResolverConfig = AzGuardConfig::fromRepository(new Repository([
        'azguard' => [
            'storages' => [
                'default' => ['connection_resolver' => stdClass::class],
            ],
        ],
    ]));
    $registry = new StorageRegistry($badResolverConfig, app('db'), app());
    expect(fn () => $registry->get('default')->connection())->toThrow(InvalidConfigurationException::class);

    $badInitializerConfig = AzGuardConfig::fromRepository(new Repository([
        'azguard' => [
            'storages' => [
                'default' => ['transaction_initializer' => stdClass::class],
            ],
        ],
    ]));
    $badRegistry = new StorageRegistry($badInitializerConfig, app('db'), app());
    expect(fn () => $badRegistry->get('default')->initializeTransactionContext(app('db')->connection()))
        ->toThrow(InvalidConfigurationException::class);
});

it('validates arbitrary valid storage names and rejects invalid storage names or unknown storage keys in config.schema.json', function (): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/packages/core/resources/schemas/config.schema.json'));
    $validator = new Validator;

    foreach (['default', 'reporting', 'tenant_shard-1'] as $storageName) {
        $valid = (object) [
            'azguard' => (object) [
                'cache' => (object) ['salt_provider' => NullCacheKeySaltProvider::class],
                'storages' => (object) [
                    $storageName => (object) [
                        'connection' => null,
                        'connection_resolver' => stdClass::class,
                        'transaction_initializer' => NullTransactionContextInitializer::class,
                        'table_prefix' => 'azg_',
                        'host_keys' => 'uuid',
                    ],
                ],
            ],
        ];
        expect($validator->validate($valid, $schema)->isValid())->toBeTrue();
    }

    $unknownStorageKey = (object) [
        'azguard' => (object) [
            'storages' => (object) [
                'reporting' => (object) ['unknown_key' => true],
            ],
        ],
    ];
    expect($validator->validate($unknownStorageKey, $schema)->isValid())->toBeFalse();

    $invalidStorageName = (object) [
        'azguard' => (object) [
            'storages' => (object) [
                'Upper' => (object) [],
            ],
        ],
    ];
    expect($validator->validate($invalidStorageName, $schema)->isValid())->toBeFalse();
});

final class SpiMultiSourceTestPanelProvider extends PanelProvider
{
    public static function getId(): string
    {
        return 'spi-multi-source';
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        return $panel->default();
    }
}

it('aggregates multiple tagged ProvidesPermissions sources into PermissionCatalog and preserves transient host CacheKeySaltProvider lifetimes', function (): void {
    $firstSource = new class implements ProvidesPermissions
    {
        public function id(): string
        {
            return 'host_alpha';
        }

        public function isDynamic(): bool
        {
            return false;
        }

        public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
        {
            return [new PermissionDefinition('alpha.read', PermissionAuthority::Grants)];
        }
    };
    $secondSource = new class implements ProvidesPermissions
    {
        public function id(): string
        {
            return 'host_beta';
        }

        public function isDynamic(): bool
        {
            return false;
        }

        public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
        {
            return [new PermissionDefinition('beta.write', PermissionAuthority::Grants)];
        }
    };

    // Pre-bind a transient CacheKeySaltProvider and resolve it once before AzGuardServiceProvider registers.
    app()->bind(CacheKeySaltProvider::class, static fn (): CacheKeySaltProvider => new class implements CacheKeySaltProvider
    {
        public function saltDimensions(EvaluationContext $context): array
        {
            return ['epoch' => '42'];
        }
    });
    $firstResolvedSalt = app(CacheKeySaltProvider::class);

    $customInitializer = new class implements TransactionContextInitializer
    {
        public function initialize(ConnectionInterface $connection, ?string $panel = null): void {}
    };
    app()->instance(TransactionContextInitializer::class, $customInitializer);

    app()->instance('test.azguard.permissions.alpha', $firstSource);
    app()->instance('test.azguard.permissions.beta', $secondSource);
    app()->tag(['test.azguard.permissions.alpha', 'test.azguard.permissions.beta'], ProvidesPermissions::class);

    $provider = new AzGuardServiceProvider(app());
    $provider->register();

    $activeRegistry = app(PanelRegistry::class);
    $activeRegistry->register(SpiMultiSourceTestPanelProvider::class);

    $provider->boot();
    $activeRegistry->freeze();

    $catalog = app(PermissionCatalog::class);
    expect($catalog->panel())->toBe('spi-multi-source')
        ->and($catalog->has('alpha.read'))->toBeTrue()
        ->and($catalog->has('beta.write'))->toBeTrue()
        ->and($catalog->get('alpha.read')->local)->toBe('alpha.read')
        ->and($catalog->get('beta.write')->local)->toBe('beta.write')
        ->and(app()->isShared(CacheKeySaltProvider::class))->toBeFalse()
        ->and(app(CacheKeySaltProvider::class))->not->toBe($firstResolvedSalt)
        ->and(app(CacheKeySaltProvider::class))->not->toBe(app(CacheKeySaltProvider::class))
        ->and(app(TransactionContextInitializer::class))->toBe($customInitializer);
});
