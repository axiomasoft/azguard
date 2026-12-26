<?php

declare(strict_types=1);

use AzGuard\AzGuardServiceProvider;
use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Schema\StorageSchema;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Laravel\PackmanMigration;

it('uses the same template for default and host migrations', function (): void {
    $root = dirname(__DIR__, 3).'/packages/core/';
    expect(str_replace('{{ storage }}', 'default', file_get_contents($root.'stubs/storage-migration.stub')))
        ->toBe(file_get_contents($root.'database/migrations/2026_10_01_000000_create_azguard_storage.php'));
});

it('generates a configured migration once and refuses default and unknown names', function (): void {
    $scratch = sys_get_temp_dir().'/azguard-migration-'.bin2hex(random_bytes(8));
    app()->useDatabasePath($scratch);
    config()->set('azguard.storages.own', ['connection' => null, 'table_prefix' => 'own_', 'host_keys' => null]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);

    try {
        $this->artisan('azguard:storage:migration', ['name' => 'own'])->assertExitCode(0);
        $files = glob($scratch.'/migrations/*_create_azguard_own_storage.php');
        expect($files)->toHaveCount(1);
        $content = file_get_contents($files[0]);
        expect($content)->toContain("create('own')", "drop('own')", 'Add host columns');
        $this->artisan('azguard:storage:migration', ['name' => 'own'])->assertExitCode(1);
        expect(file_get_contents($files[0]))->toBe($content);
        $this->artisan('azguard:storage:migration', ['name' => 'default'])->assertExitCode(2);
        $this->artisan('azguard:storage:migration', ['name' => '../unknown'])->assertExitCode(2);
        $migration = require $files[0];
        $migration->up();
        expect(app(StorageRegistry::class)->get('own')->connection()->getSchemaBuilder()->hasTable('own_storage_state'))->toBeTrue();
        $migration->down();
    } finally {
        foreach (glob($scratch.'/migrations/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($scratch.'/migrations')) {
            rmdir($scratch.'/migrations');
        }

        if (is_dir($scratch)) {
            rmdir($scratch);
        }
    }
});

it('loads the default migration and publishes azguard-migrations', function (): void {
    $storage = app(StorageRegistry::class)->get('default');
    $schema = app(StorageSchema::class);
    $schema->drop('default');
    $migration = require dirname(__DIR__, 3).'/packages/core/database/migrations/2026_10_01_000000_create_azguard_storage.php';

    try {
        $migration->up();
        expect($migration)->toBeInstanceOf(PackmanMigration::class)
            ->and($storage->state('admin'))->toBeNull();
        expect(ServiceProvider::pathsToPublish(AzGuardServiceProvider::class, 'azguard-migrations'))->toHaveCount(1);
        $registeredPaths = array_map(static fn (string $path): string => realpath($path) ?: $path, app('migrator')->paths());
        expect($registeredPaths)->toContain(realpath(dirname(__DIR__, 3).'/packages/core/database/migrations'))
            ->and(app(SchemaSets::class)->get('axiomasoft/azguard:azguard-storage')->path)
            ->toBe(realpath(dirname(__DIR__, 3).'/packages/core/database/migrations'));
    } finally {
        $migration->down();
    }
});

it('governs automatic migration loading via packman.schema.auto_load_migrations while keeping SchemaSets registered', function (): void {
    $case = new class('governed-migrations') extends OrchestraTestCase
    {
        protected function getPackageProviders($app): array
        {
            return [AzGuardServiceProvider::class];
        }

        protected function getEnvironmentSetUp($app): void
        {
            $app['config']->set('packman.schema.auto_load_migrations', false);
        }
    };

    $app = $case->createApplication();
    $coreMigrationDir = realpath(dirname(__DIR__, 3).'/packages/core/database/migrations');
    $registeredPaths = array_map(
        static fn (string $path): string => realpath($path) ?: $path,
        $app->make('migrator')->paths(),
    );

    expect($coreMigrationDir)->not->toBeFalse()
        ->and($registeredPaths)->not->toContain($coreMigrationDir)
        ->and($app->make(SchemaSets::class)->get('axiomasoft/azguard:azguard-storage')->path)->toBe($coreMigrationDir);
});
