<?php

declare(strict_types=1);

use AzGuard\Contracts\Tenancy\TenantDirectory;
use AzGuard\Directories\Internal\DirectoryResolver;
use AzGuard\Directories\Internal\ModelTenantDirectory;
use AzGuard\Directories\LookupContext;
use AzGuard\Directories\TenantOption;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelFingerprint;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Schema\Internal\SchemaBuilder;
use AzGuard\Tenancy\TenantPolicy;
use AzGuard\Tests\Feature\Directories\Support\Lookups;
use AzGuard\Tests\Fixtures\Crm\CrmWorld as World;
use AzGuard\Tests\Fixtures\Crm\Guards\Crm\OrganizationMembership;
use AzGuard\Tests\Fixtures\Crm\Models\Organization;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;

beforeEach(fn () => World::seed());

afterEach(function (): void {
    World::resetRuntime();
    Carbon::setTestNow();
    Relation::morphMap([], false);
});

it('validates TenantPolicy::directory() and keeps policies clone-immutable', function (): void {
    $base = TenantPolicy::required(Organization::class);
    $withDirectory = $base->directory(TenantDirectory::class);

    expect($base->directoryClass())->toBeNull()
        ->and($withDirectory->directoryClass())->toBe(TenantDirectory::class)
        ->and($withDirectory)->not->toBe($base);

    expect(static fn (): TenantPolicy => $base->directory(stdClass::class))
        ->toThrow(DefinitionException::class, TenantDirectory::class);
});

it('resolves a custom TenantDirectory from the container and falls back to ModelTenantDirectory when unset', function (): void {
    $calls = [];
    $custom = new class($calls) implements TenantDirectory
    {
        /** @param array<int, string> $calls */
        public function __construct(private array &$calls) {}

        public function search(string $query, LookupContext $ctx, int $max): array
        {
            $this->calls[] = 'search:'.$query.':'.$max;

            return [new TenantOption(TenantRef::of('crm.organization', 77), 'Custom Org 77')];
        }

        public function describe(TenantRef $ref, LookupContext $ctx): ?TenantOption
        {
            $this->calls[] = 'describe:'.$ref->key();

            return $ref->id() === '77' ? new TenantOption($ref, 'Custom Org 77') : null;
        }
    };
    app()->instance(TenantDirectory::class, $custom);

    $panel = World::compile(static function (PanelBuilder $builder): void {
        $builder->tenants(
            TenantPolicy::required(Organization::class)
                ->requireMembership(new OrganizationMembership)
                ->directory(TenantDirectory::class),
        );
    });

    $directory = DirectoryResolver::for($panel, app())->tenants();
    $lookup = Lookups::make($panel, target: null);

    expect($directory)->toBe($custom)
        ->and($directory->search('acme', $lookup, 5))->toHaveCount(1)
        ->and($directory->search('acme', $lookup, 5)[0]->label)->toBe('Custom Org 77')
        ->and($directory->describe(TenantRef::of('crm.organization', 77), $lookup)?->label)->toBe('Custom Org 77')
        ->and($directory->describe(TenantRef::of('crm.organization', 99), $lookup))->toBeNull()
        ->and($calls)->toContain('search:acme:5', 'describe:crm.organization:77', 'describe:crm.organization:99');
});

it('throws DefinitionException when a bound TenantDirectory resolves to an invalid type', function (): void {
    app()->bind(TenantDirectory::class, static fn (): stdClass => new stdClass);

    $panel = World::compile(static function (PanelBuilder $builder): void {
        $builder->tenants(
            TenantPolicy::required(Organization::class)
                ->requireMembership(new OrganizationMembership)
                ->directory(TenantDirectory::class),
        );
    });

    expect(static fn (): TenantDirectory => DirectoryResolver::for($panel, app())->tenants())
        ->toThrow(DefinitionException::class, TenantDirectory::class);
});

it('reports the configured TenantDirectory in SchemaBuilder and only adds directory to PanelFingerprint when set', function (): void {
    $defaultPanel = World::compile();
    $registry = app(PanelRegistry::class);
    $defaultMetadata = PanelFingerprint::metadata($defaultPanel, $registry->recipe('crm'));
    $defaultFingerprint = $registry->fingerprint('crm');
    $defaultSchema = (new SchemaBuilder($registry, app()))->for($defaultPanel, TenantRef::global());

    expect($defaultMetadata['tenants'])->not->toHaveKey('directory')
        ->and($defaultSchema->tenants()[0]->directory)->toBe(ModelTenantDirectory::class);

    $customPanel = World::compile(static function (PanelBuilder $builder): void {
        $builder->tenants(
            TenantPolicy::required(Organization::class)
                ->requireMembership(new OrganizationMembership)
                ->directory(TenantDirectory::class),
        );
    });
    $registry = app(PanelRegistry::class);
    $customMetadata = PanelFingerprint::metadata($customPanel, $registry->recipe('crm'));
    $customFingerprint = $registry->fingerprint('crm');
    $customSchema = (new SchemaBuilder($registry, app()))->for($customPanel, TenantRef::global());

    expect($customMetadata['tenants'])->toHaveKey('directory', TenantDirectory::class)
        ->and($customFingerprint)->not->toBe($defaultFingerprint)
        ->and($customSchema->tenants()[0]->directory)->toBe(TenantDirectory::class);
});
