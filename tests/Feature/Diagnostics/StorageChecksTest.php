<?php

declare(strict_types=1);

use AzGuard\Audit\AuditPlugin;
use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Schema\StorageSchema;
use AzGuard\Tests\Fixtures\Diagnostics\ColumnRoleGrant;
use AzGuard\Tests\Fixtures\Diagnostics\DoctorWorld;
use AzGuard\Tests\Fixtures\Panels\OrderPermission;
use AzGuard\Tests\Fixtures\Panels\TestPanel;
use AzGuard\Tests\Fixtures\Panels\User;
use AzGuard\Tests\Support\AuditTable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Checks of each storage: its tables, its state row and host key columns, the columns of the own models of a database
 * source and the journal table of the audit plugin. An unreachable or unreadable storage is an error, never a skip.
 */

/** @param Closure(PanelBuilder): mixed|null $more */
function storagePanel(?DatabaseSource $source = null, ?Closure $more = null): void
{
    DoctorWorld::panels([TestPanel::class => static function (PanelBuilder $panel) use ($source, $more): void {
        $panel->for(User::class)->permissions([OrderPermission::class, $source ?? DatabaseSource::make()]);

        if ($more !== null) {
            $more($panel);
        }
    }]);
}

/** @return list<string> */
function storageFindings(string $key): array
{
    return array_map(static fn ($finding): string => $finding->scope.' '.$finding->severity->value.' '.$finding->message, DoctorWorld::only(DoctorWorld::run(), $key));
}

it('storage.migrated passes a migrated storage and fails one without its tables', function (): void {
    storagePanel();
    expect(storageFindings('storage.migrated'))->toBe(['storage:default error Storage default lacks the tables permissions, role_grants, permission_grants, panel_state, subject_revisions, storage_state (prefix "azg_"): publish and run the AzGuard migrations.']);

    DoctorWorld::migrate();
    expect(storageFindings('storage.migrated'))->toBe([])
        ->and(Schema::hasTable('azg_audit_log'))->toBeFalse();

    Schema::drop('azg_subject_revisions');
    expect(storageFindings('storage.migrated'))->toBe(['storage:default error Storage default lacks the tables subject_revisions (prefix "azg_"): publish and run the AzGuard migrations.']);
});

it('storage.schema passes a matching state row and fails a different or unreadable one, also after an earlier successful read', function (): void {
    DoctorWorld::migrate();
    storagePanel();
    $storage = app(StorageRegistry::class)->get('default');
    $storage->state('test');
    expect(storageFindings('storage.schema'))->toBe([]);

    $storage->table('storage_state')->where('id', 1)->update(['schema' => json_encode([...$storage->schema(), 'prefix' => 'old_'], JSON_THROW_ON_ERROR)]);
    expect(storageFindings('storage.schema'))->toHaveCount(1)
        ->and(storageFindings('storage.schema')[0])->toContain('storage:default error Storage default expected')->toContain('"prefix":"old_"');

    Schema::drop('azg_storage_state');
    expect(storageFindings('storage.schema'))->toBe(['storage:default error Storage default cannot read storage_state (Illuminate\Database\QueryException); the schema cannot be verified.']);
});

it('storage.schema fails host key columns that cannot hold the host keys of the storage', function (): void {
    DoctorWorld::migrate();
    config(['azguard.ids.host_keys' => 'bigint']);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);
    $storage = app(StorageRegistry::class)->get('default');
    $storage->table('storage_state')->where('id', 1)->update(['schema' => json_encode($storage->schema(), JSON_THROW_ON_ERROR)]);
    storagePanel();

    $finding = DoctorWorld::only(DoctorWorld::run(), 'storage.schema');
    expect($finding)->toHaveCount(1)
        ->and($finding[0]->details['host_keys'])->toBe('bigint')
        ->and($finding[0]->details['columns'])->toContain('role_grants.subject_id', 'permission_grants.actor_id')
        ->and(implode(' ', $finding[0]->details['columns']))->not->toContain('audit_log');
});

it('storage.schema of a database source fails a column field its model declares that the table lacks', function (): void {
    DoctorWorld::migrate();
    storagePanel(DatabaseSource::make()->models(roleGrant: ColumnRoleGrant::class));
    expect(storageFindings('storage.schema'))->toBe(['panel:test error Table azg_role_grants lacks the columns region of the fields of '.ColumnRoleGrant::class.': add them in a migration of the application.']);

    Schema::table('azg_role_grants', static fn (Blueprint $table) => $table->string('region')->nullable());
    expect(storageFindings('storage.schema'))->toBe([]);
});

it('audit.table passes a migrated journal and fails a missing journal; a panel without a database writer does not compile', function (): void {
    DoctorWorld::withoutPasswordInMessages();
    DoctorWorld::migrate();
    storagePanel(more: static fn (PanelBuilder $panel) => $panel->plugins([AuditPlugin::make()]));
    expect(storageFindings('audit.table'))->toBe(['plugin:azguard/audit error The storage default of panel test has no audit_log table: run php artisan vendor:publish --tag=azguard-audit-migrations and php artisan migrate.']);

    AuditTable::create();
    expect(storageFindings('audit.table'))->toBe([]);

    Schema::drop('azg_audit_log');
    $finding = DoctorWorld::only(DoctorWorld::run(), 'audit.table');
    expect(DoctorWorld::summary($finding))->toBe(['plugin:azguard/audit audit.table error'])
        ->and($finding[0]->details)->toBe(['panel' => 'test', 'storage' => 'default']);

    // The journal participant needs the database writer, so such a panel is a definition error before any check runs.
    expect(fn () => DoctorWorld::panels([TestPanel::class => static fn (PanelBuilder $panel) => $panel->for(User::class)->permissions([OrderPermission::class])
        ->plugins([AuditPlugin::make()])]))->toThrow(DefinitionException::class, 'participants need the database writer');
});

it('audit.table names the generator of a named storage and lists how a journal table differs from the audit schema', function (): void {
    DoctorWorld::withoutPasswordInMessages();
    config()->set('azguard.storages.ledger', ['connection' => null, 'table_prefix' => 'lgr_', 'host_keys' => null]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);
    app(StorageSchema::class)->create('ledger');
    storagePanel(DatabaseSource::make()->storage('ledger'), static fn (PanelBuilder $panel) => $panel->plugins([AuditPlugin::make()]));
    expect(storageFindings('audit.table'))->toBe(['plugin:azguard/audit error The storage ledger of panel test has no audit_log table: run php artisan azguard:audit:migration ledger and php artisan migrate.']);

    AuditTable::create('ledger');
    Schema::table('lgr_audit_log', static function (Blueprint $table): void {
        $table->dropIndex('lgr_al_corr');
    });
    Schema::table('lgr_audit_log', static function (Blueprint $table): void {
        $table->dropColumn('actor_reason');
    });
    Schema::table('lgr_audit_log', static function (Blueprint $table): void {
        $table->string('note')->nullable();
    });
    $finding = DoctorWorld::only(DoctorWorld::run(), 'audit.table');

    expect(DoctorWorld::summary($finding))->toBe(['plugin:azguard/audit audit.table error'])
        ->and($finding[0]->details['differences'])->toBe(['missing column actor_reason', 'extra column note', 'missing index lgr_al_corr']);
});

it('storage.sqlite warns about an SQLite file outside WAL or without a busy timeout and never changes it', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'azg-sqlite-');
    config([
        'database.connections.sqlfile' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true, 'busy_timeout' => null, 'journal_mode' => null],
        'azguard.storages' => ['default' => [], 'file' => ['connection' => 'sqlfile']],
    ]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);
    storagePanel();

    try {
        $findings = DoctorWorld::only(DoctorWorld::run(), 'storage.sqlite');
        expect(DoctorWorld::summary($findings))->toBe(['storage:file storage.sqlite warning'])
            ->and($findings[0]->message)->toContain('journal_mode is delete')->not->toContain('busy_timeout is')
            ->and(DB::connection('sqlfile')->selectOne('PRAGMA journal_mode')->journal_mode)->toBe('delete');

        DB::connection('sqlfile')->statement('PRAGMA journal_mode = wal');
        DB::connection('sqlfile')->statement('PRAGMA busy_timeout = 0');
        expect(storageFindings('storage.sqlite'))->toBe(['storage:file warning Storage file uses SQLite: busy_timeout is 0: a check that meets a write fails with SQLITE_BUSY at once. Supported, but enable WAL (journal_mode=wal) and set busy_timeout for concurrent use.']);

        DB::connection('sqlfile')->statement('PRAGMA busy_timeout = 5000');
        expect(storageFindings('storage.sqlite'))->toBe([]);
    } finally {
        DB::purge('sqlfile');
        @unlink($file);
        @unlink($file.'-wal');
        @unlink($file.'-shm');
    }
});
