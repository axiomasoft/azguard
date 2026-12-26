<?php

declare(strict_types=1);

use AzGuard\AzGuardServiceProvider;
use AzGuard\Changes\Change;
use AzGuard\Changes\ChangeResult;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Changes\ChangeParticipant;
use AzGuard\Contracts\Changes\ChangePipe;
use AzGuard\Contracts\Changes\OwnedRowsWriter;
use AzGuard\Contracts\Diagnostics\DoctorCheck;
use AzGuard\Contracts\Scopes\AssignmentScopeResolver;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Contracts\Tenancy\TenantResolver;
use AzGuard\Diagnostics\DoctorContext;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Contracts\FilamentFormExtension;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Schema\FieldTarget;
use AzGuard\Schema\PanelSchema;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tests\Fixtures\Panels\OrderPermission;
use AzGuard\Tests\Fixtures\Panels\User;
use Illuminate\Http\Request;

it('auto-discovers tagged sources, change pipes, participants, doctor checks, and resolvers without breaking read-only panels', function (): void {
    $multiSource = new class implements ProvidesGrants, ProvidesRoleGrants
    {
        public function id(): string
        {
            return 'tagged-multi';
        }

        public function volatility(): Volatility
        {
            return Volatility::Volatile;
        }

        public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
        {
            return [];
        }

        public function roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
        {
            return [];
        }
    };

    $pipe = new class implements ChangePipe
    {
        public function handle(Change $change, Closure $next): ChangeResult
        {
            return $next($change);
        }
    };

    $participant = new class implements ChangeParticipant
    {
        public function tables(): array
        {
            return ['tagged_audit'];
        }

        public function record(array $records, OwnedRowsWriter $rows): void {}
    };

    $check = new class implements DoctorCheck
    {
        public function key(): string
        {
            return 'custom.tagged_check';
        }

        public function run(DoctorContext $context): iterable
        {
            return [];
        }
    };

    $tenantResolver = new class implements TenantResolver
    {
        public function resolve(Request $request): ?TenantRef
        {
            return null;
        }
    };

    $scopeResolver = new class implements AssignmentScopeResolver
    {
        public function resolve(Request $request): ?AssignmentScopeRef
        {
            return null;
        }
    };

    app()->instance('test.tagged.source', $multiSource);
    app()->tag(['test.tagged.source'], ProvidesGrants::class);
    app()->tag(['test.tagged.source'], ProvidesRoleGrants::class);

    app()->instance('test.tagged.pipe', $pipe);
    app()->tag(['test.tagged.pipe'], ChangePipe::class);

    app()->instance('test.tagged.participant', $participant);
    app()->tag(['test.tagged.participant'], ChangeParticipant::class);

    app()->instance('test.tagged.check', $check);
    app()->tag(['test.tagged.check'], DoctorCheck::class);

    app()->instance('test.tagged.tenant', $tenantResolver);
    app()->tag(['test.tagged.tenant'], TenantResolver::class);

    app()->instance('test.tagged.scope', $scopeResolver);
    app()->tag(['test.tagged.scope'], AssignmentScopeResolver::class);

    $writableProvider = new class(app()) extends PanelProvider
    {
        public static function getId(): string
        {
            return 'tagged-writable';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel->for(User::class)->permissions([OrderPermission::class, DatabaseSource::make()]);
        }
    };

    $readonlyProvider = new class(app()) extends PanelProvider
    {
        public static function getId(): string
        {
            return 'tagged-readonly';
        }

        public function panel(PanelBuilder $panel): PanelBuilder
        {
            return $panel->for(User::class)->permissions([OrderPermission::class]);
        }
    };

    $provider = new AzGuardServiceProvider(app());
    $provider->register();

    $registry = app(PanelRegistry::class);
    $registry->register($writableProvider::class);
    $registry->register($readonlyProvider::class);

    $provider->boot();
    $registry->freeze();

    $writable = $registry->get('tagged-writable');
    $readonly = $registry->get('tagged-readonly');

    // Multi-interface tagged source is attached once (deduplicated across ProvidesGrants + ProvidesRoleGrants)
    $writableSourceIds = array_map(static fn ($s): string => $s->id, $writable->sources());
    expect(array_values(array_filter($writableSourceIds, static fn (string $id): bool => $id === 'tagged-multi')))->toBe(['tagged-multi'])
        ->and($writable->changing())->toContain($pipe)
        ->and(array_column($writable->participants(), 'participant'))->toContain($participant)
        ->and(array_column($writable->doctorChecks(), 'check'))->toContain($check)
        ->and($writable->tenantResolvers())->toContain($tenantResolver)
        ->and($writable->scopeResolvers())->toContain($scopeResolver);

    // Read-only panel compiles cleanly without throwing on tagged ChangeParticipant, while still receiving other tagged SPIs
    expect($readonly->participants())->toBe([])
        ->and($readonly->changing())->toContain($pipe)
        ->and(array_column($readonly->doctorChecks(), 'check'))->toContain($check)
        ->and($readonly->tenantResolvers())->toContain($tenantResolver)
        ->and($readonly->scopeResolvers())->toContain($scopeResolver);
});

it('merges container-tagged FilamentFormExtension instances after explicit plugin extensions', function (): void {
    $explicit = new class implements FilamentFormExtension
    {
        public function appliesTo(PanelSchema $schema, FieldTarget $target): bool
        {
            return true;
        }

        public function components(PanelSchema $schema, FieldTarget $target): array
        {
            return [];
        }
    };

    $tagged = new class implements FilamentFormExtension
    {
        public function appliesTo(PanelSchema $schema, FieldTarget $target): bool
        {
            return true;
        }

        public function components(PanelSchema $schema, FieldTarget $target): array
        {
            return [];
        }
    };

    app()->instance('test.filament.form.explicit', $explicit);
    app()->instance('test.filament.form.tagged', $tagged);
    app()->tag(['test.filament.form.explicit', 'test.filament.form.tagged'], FilamentFormExtension::class);

    $plugin = AzGuardPlugin::make()->formExtensions($explicit);
    $resolved = $plugin->resolveFormExtensions();

    expect($resolved)->toBe([$explicit, $tagged]);
});
