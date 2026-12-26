<?php

declare(strict_types=1);

use AzGuard\Audit\AuditPlugin;
use AzGuard\Audit\Internal\AuditSchema;
use AzGuard\AzGuard;
use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Policies\PolicyBinding;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Contracts\ConnectionResolverInterface;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Schema\StorageSchema;
use AzGuard\Tests\Fixtures\Panels\AdminPanel;
use AzGuard\Tests\Fixtures\Panels\FixturePanel;
use AzGuard\Tests\Fixtures\Panels\PanelWorld;
use AzGuard\Tests\Fixtures\Panels\User;
use AzGuard\Tests\Fixtures\Sources\Database\DatabasePermission;
use AzGuard\Tests\Fixtures\Sources\Database\DatabasePolicy;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class TestAuditDynamicConnectionResolver implements ConnectionResolverInterface
{
    public static string $active = 'audit_a';

    public function connectionName(): string
    {
        return self::$active;
    }
}

beforeEach(function (): void {
    FixturePanel::reset();
    TestAuditDynamicConnectionResolver::$active = 'audit_a';
    config()->set('database.connections.audit_a', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('database.connections.audit_b', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    DB::purge('audit_a');
    DB::purge('audit_b');
    Relation::morphMap(['user' => User::class], false);

    foreach ([(string) config('database.default'), 'audit_a', 'audit_b'] as $connName) {
        if (! Schema::connection($connName)->hasTable('users')) {
            Schema::connection($connName)->create('users', static function (Blueprint $table): void {
                $table->id();
            });
            DB::connection($connName)->table('users')->insert(['id' => 1]);
        }
    }
});

afterEach(function (): void {
    Relation::morphMap([], false);
    FixturePanel::reset();
    DB::purge('audit_a');
    DB::purge('audit_b');
});

it('writes azg_audit_log rows strictly to the dynamically resolved storage connection', function (): void {
    config()->set('azguard.storages.default', [
        'connection' => null,
        'connection_resolver' => TestAuditDynamicConnectionResolver::class,
        'transaction_initializer' => null,
        'table_prefix' => 'azg_',
        'host_keys' => 'string',
    ]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->forgetInstance(StorageRegistry::class);

    $registry = app(StorageRegistry::class);
    foreach (['audit_a', 'audit_b'] as $connName) {
        TestAuditDynamicConnectionResolver::$active = $connName;
        app(StorageSchema::class)->create('default');
        AuditSchema::create($registry->descriptor('default'));
    }

    [, , $registry] = PanelWorld::compile([
        AdminPanel::class => static fn (PanelBuilder $panel): PanelBuilder => $panel
            ->for(User::class)
            ->default()
            ->permissions([DatabasePermission::class, DatabaseSource::make()])
            ->policies([PolicyBinding::for(DatabasePermission::Policy, DatabasePolicy::class)])
            ->plugins([AuditPlugin::make()]),
    ]);
    app()->instance(PanelRegistry::class, $registry);

    $azguard = app(AzGuard::class);
    $user = User::on('audit_a')->findOrFail(1);

    TestAuditDynamicConnectionResolver::$active = 'audit_a';
    $azguard->actingAs('audit-test', fn () => $azguard->panel('admin')->for($user)->grantPermission(DatabasePermission::View));

    expect(DB::connection('audit_a')->table('azg_audit_log')->count())->toBe(1)
        ->and(DB::connection('audit_b')->table('azg_audit_log')->count())->toBe(0);

    TestAuditDynamicConnectionResolver::$active = 'audit_b';
    $azguard->actingAs('audit-test', fn () => $azguard->panel('admin')->for($user)->grantPermission(DatabasePermission::Edit));

    expect(DB::connection('audit_a')->table('azg_audit_log')->count())->toBe(1)
        ->and(DB::connection('audit_b')->table('azg_audit_log')->count())->toBe(1);
});
