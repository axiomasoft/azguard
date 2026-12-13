<?php

declare(strict_types=1);

namespace AzGuard\Sources\Database;

use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Catalog\PermissionDefinition;
use AzGuard\Changes\Change;
use AzGuard\Changes\ChangeEffect;
use AzGuard\Changes\ChangeResult;
use AzGuard\Changes\EffectKind;
use AzGuard\Changes\GrantFilter;
use AzGuard\Changes\GrantRecord;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\ChecksHealth;
use AzGuard\Contracts\Sources\DescribesSchema;
use AzGuard\Contracts\Sources\FencesReads;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\SourceDescription;
use AzGuard\Contracts\Sources\Volatility;
use AzGuard\Diagnostics\Internal\Checks\DecisionFieldsInMeta;
use AzGuard\Diagnostics\Internal\Checks\GrantsDead;
use AzGuard\Diagnostics\Internal\Checks\ModelColumns;
use AzGuard\Diagnostics\Internal\Checks\RolesOrphaned;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Changes\PanelNotWritableException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Storage\StorageMismatchException;
use AzGuard\Exceptions\Storage\UnsupportedDirectWriteException;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Kernel\Internal\Narrow;
use AzGuard\Kernel\Internal\PrimaryReadContext;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Panels\Panel;
use AzGuard\Panels\Reads;
use AzGuard\Schema\Field;
use AzGuard\Schema\FieldTarget;
use AzGuard\Sources\Database\Internal\ActionWriter;
use AzGuard\Sources\Database\Internal\GrantInspection;
use AzGuard\Sources\Database\Internal\GrantRows;
use AzGuard\Sources\Database\Internal\GrantWriter;
use AzGuard\Sources\Database\Internal\LockedReads;
use AzGuard\Sources\Database\Internal\StorageHealth;
use AzGuard\Storage\Internal\GrantFields;
use AzGuard\Storage\Internal\Schema\HostKeyColumns;
use AzGuard\Storage\Internal\Storage;
use AzGuard\Storage\Internal\StorageMutation;
use AzGuard\Storage\Internal\StorageReadSession;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Models\Permission;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Models\RoleGrant;
use AzGuard\Storage\StorageDescriptor;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use ReflectionClass;
use Throwable;

/**
 * Raw database assignments. Role expansion and qualification belong to the engine.
 */
#[Api(since: '1.0')]
final class DatabaseSource implements ChecksHealth, DescribesSchema, FencesReads, FiltersQueries, ProvidesGrants, ProvidesPermissions, ProvidesRoleGrants
{
    private bool $onlyRoles = false;

    private bool $dynamic = false;

    private string|Storage $selectedStorage = 'default';

    /** @var array<string, class-string<Permission|PermissionGrant|RoleGrant>> */
    private array $selectedModels = [];

    /** @var array<string, list<string>> */
    private array $fields = ['role_grant' => [], 'permission_grant' => []];

    private ?string $panelId = null;

    private ?Container $services = null;

    private bool $useActiveContainer = false;

    #[Internal('Bind the panel factory container without capturing scoped services.')]
    public function bindServices(Container $container): void
    {
        $this->services = $container;
        $this->useActiveContainer = false;
    }

    private function services(): Container
    {
        if ($this->services !== null) {
            return PanelRegistry::activeContainer($this->services);
        }

        if ($this->useActiveContainer) {
            return LaravelContainer::getInstance();
        }

        throw new DefinitionException('Attach DatabaseSource to a panel before resolving its services.');
    }

    private function bindContext(EvaluationContext $context): void
    {
        $this->bindPanelServices($context->panel());
    }

    private function bindPanelServices(Panel $panel): void
    {
        $this->bindPanel($panel->id());

        if ($this->services === null) {
            $owner = $panel->ownerContainer();

            if ($owner !== null) {
                $this->services = $owner;
            } else {
                $this->useActiveContainer = true;
            }
        }
    }

    public static function make(): static
    {
        return new self;
    }

    public function rolesOnly(): static
    {
        $copy = clone $this;
        $copy->onlyRoles = true;

        return $copy;
    }

    public function dynamicPermissions(): static
    {
        $copy = clone $this;
        $copy->dynamic = true;

        return $copy;
    }

    public function storage(string $storage): static
    {
        if ($storage === '') {
            throw new DefinitionException('DatabaseSource storage needs a name.');
        }
        $copy = clone $this;
        $copy->selectedStorage = $storage;

        return $copy;
    }

    #[Internal('A storage object that the registry does not hold, for tests and modules; hosts name a registered storage by id.')]
    public function usingStorage(object $storage): static
    {
        if (! $storage instanceof Storage) {
            throw new InvalidArgumentException('DatabaseSource::usingStorage requires an internal Storage instance.');
        }
        $copy = clone $this;
        $copy->selectedStorage = $storage;

        return $copy;
    }

    /** @param class-string<RoleGrant>|null $roleGrant
     * @param  class-string<PermissionGrant>|null  $permissionGrant
     * @param  class-string<Permission>|null  $permission
     */
    public function models(?string $roleGrant = null, ?string $permissionGrant = null, ?string $permission = null): static
    {
        $copy = clone $this;
        foreach (['role_grant' => [$roleGrant, RoleGrant::class], 'permission_grant' => [$permissionGrant, PermissionGrant::class], 'permission' => [$permission, Permission::class]] as $kind => [$class, $base]) {
            if ($class === null) {
                continue;
            }
            self::validateModel($class, $base);
            $copy->selectedModels[$kind] = $class;
        }

        return $copy;
    }

    /** @param list<string> $roleGrant
     * @param  list<string>  $permissionGrant
     */
    public function decisionFields(array $roleGrant = [], array $permissionGrant = []): static
    {
        $copy = clone $this;
        foreach (['role_grant' => $roleGrant, 'permission_grant' => $permissionGrant] as $kind => $names) {
            $names = self::validatedFieldNames($names);
            $copy->fields[$kind] = array_values(array_unique($names));
        }

        return $copy;
    }

    /** @param array<mixed> $names
     * @return list<string>
     */
    private static function validatedFieldNames(array $names): array
    {
        if (! array_is_list($names)) {
            throw new DefinitionException('Decision fields must be a list of field names.');
        }
        foreach ($names as $name) {
            if (! is_string($name) || $name === '') {
                throw new DefinitionException('Decision fields must be non-empty names.');
            }
        }

        return $names;
    }

    private static function validateModel(string $class, string $base): void
    {
        if (! is_a($class, $base, true) || ! new ReflectionClass($class)->isInstantiable()) {
            throw new StorageMismatchException("DatabaseSource model must be a concrete subclass of {$base}.");
        }
    }

    public function id(): string
    {
        return 'database';
    }

    public function isRolesOnly(): bool
    {
        return $this->onlyRoles;
    }

    public function isDynamic(): bool
    {
        return $this->dynamic;
    }

    public function volatility(): Volatility
    {
        return Volatility::Stable;
    }

    #[Internal('panel attachment binds the writer without reading authority.')]
    public function bindPanel(string $panel): void
    {
        if ($this->panelId !== null && $this->panelId !== $panel) {
            throw new DefinitionException('A DatabaseSource instance belongs to one panel.');
        }
        $this->panelId = $panel;
    }

    /**
     * Resolves the storage the source names and checks its models against it, so a misspelled storage or a model of
     * another table stops the boot instead of the first check.
     *
     * @throws InvalidConfigurationException when the storage is not registered
     * @throws StorageMismatchException when a model does not fit the storage
     */
    #[Internal]
    public function validateStorage(): void
    {
        $storage = $this->resolvedStorage();

        foreach (['role_grant', 'permission_grant', 'permission'] as $kind) {
            $storage->assertModel($kind, $this->selectedModels[$kind] ?? null);
        }
    }

    /** Stored grants the code no longer gives, decision fields kept in `meta` and columns the own models lack. */
    public function doctorChecks(): array
    {
        return [new RolesOrphaned($this), new GrantsDead($this), new DecisionFieldsInMeta($this), new ModelColumns($this)];
    }

    /** @return Storage */
    #[Internal('The storage the source reads and writes.')]
    public function boundStorage(): object
    {
        return $this->resolvedStorage();
    }

    /**
     * @return array<string, class-string>
     */
    #[Internal('The model class of each storage kind the source uses: its own one or the default of the configuration.')]
    public function storageModels(): array
    {
        return [...$this->services()->make(AzGuardConfig::class)->defaultModels(), ...$this->selectedModels];
    }

    #[Internal('Whether the connection of the storage has separate read hosts.')]
    public function hasReadHosts(): bool
    {
        return $this->resolvedStorage()->connection()->getRawReadPdo() !== null;
    }

    #[Internal('Whether a table of the storage exists, by its base name.')]
    public function hasTable(string $base): bool
    {
        return StorageHealth::missingTables($this->resolvedStorage(), [$base]) === [];
    }

    /**
     * @return list<TenantRef>
     */
    #[Internal('Tenants of the panel that hold permissions created at run time.')]
    public function dynamicTenants(Panel $panel): array
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel): array {
            $found = [];
            foreach ($session->table('permissions')->where('panel', $panel->id())
                ->select('tenant_key', 'tenant_type', 'tenant_id')->distinct()->orderBy('tenant_key')->get() as $row) {
                $found[] = self::tenantOf($row);
            }

            return $found;
        });
    }

    /**
     * @return PanelCatalog
     *
     * @throws DefinitionException when a stored permission collides with the catalog
     */
    #[Internal('The catalog of the panel with the permissions the tenant created at run time.')]
    public function inspectCatalog(Panel $panel, TenantRef $tenant): object
    {
        return $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): PanelCatalog => $inspection->catalog());
    }

    /**
     * @return list<array{kind: 'role'|'permission', name: string, tenant: string, origin: string, rows: int}>
     */
    #[Internal('Stored grants of the panel the current code no longer gives, counted by tenant, origin and name, as the inspection of grants classifies them.')]
    public function orphanedGrants(Panel $panel, DateTimeImmutable $now): array
    {
        $partitions = $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel): array {
            $found = [];
            foreach (['role_grants', 'permission_grants'] as $table) {
                foreach ($session->table($table)->where('panel', $panel->id())->select('tenant_key', 'tenant_type', 'tenant_id', 'origin')->distinct()->get() as $row) {
                    $found[Narrow::string($row->tenant_key, 'tenant_key')."\0".Narrow::string($row->origin, 'origin')] = [
                        self::tenantOf($row), Narrow::string($row->origin, 'origin'),
                    ];
                }
            }
            ksort($found, SORT_STRING);

            return array_values($found);
        });
        $found = [];

        foreach ($partitions as [$tenant, $origin]) {
            $orphans = $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): array => $inspection->orphans($tenant, $origin, $now));

            foreach ($orphans as $kind => $names) {
                foreach ($names as $name => $rows) {
                    $found[] = ['kind' => $kind, 'name' => $name, 'tenant' => $tenant->key(), 'origin' => $origin, 'rows' => $rows];
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{kind: 'role'|'permission', type: string, rows: int}>
     */
    #[Internal('Stored grants of the panel whose subject type is the morph class of no subject model of the panel.')]
    public function unacceptedSubjects(Panel $panel): array
    {
        $accepted = array_map(static fn (string $model): string => (new $model)->getMorphClass(), $panel->subjectModels());

        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $accepted): array {
            $found = [];

            foreach (['role', 'permission'] as $kind) {
                foreach ($session->table($kind.'_grants')->where('panel', $panel->id())->whereNotIn('subject_type', $accepted)
                    ->selectRaw('subject_type, count(*) as aggregate')->groupBy('subject_type')->orderBy('subject_type')->get() as $row) {
                    $found[] = ['kind' => $kind, 'type' => Narrow::string($row->subject_type, 'subject_type'), 'rows' => Narrow::int($row->aggregate, 'aggregate')];
                }
            }

            return $found;
        });
    }

    /**
     * @return list<array{kind: string, field: string}>
     */
    #[Internal('Decision fields the source reads that the grant model or the panel keeps in `meta`.')]
    public function decisionFieldsInMeta(Panel $panel): array
    {
        $this->bindPanelServices($panel);
        $found = [];

        foreach ($this->declaredFields($panel) as $kind => $fields) {
            foreach ($this->fields[$kind] as $name) {
                if (($fields[$name] ?? null)?->isInMeta() === true) {
                    $found[] = ['kind' => $kind, 'field' => $name];
                }
            }
        }

        return $found;
    }

    /**
     * @return list<array{table: string, model: class-string, columns: list<string>}>
     */
    #[Internal('Columns the grant models of the source declare outside `meta` that their tables lack.')]
    public function missingModelColumns(Panel $panel): array
    {
        $this->bindPanelServices($panel);
        $storage = $this->resolvedStorage();
        $models = $this->storageModels();
        $found = [];

        foreach ($this->declaredFields($panel) as $kind => $fields) {
            $columns = array_values(array_map(static fn (Field $field): string => $field->name(), array_filter($fields, static fn (Field $field): bool => ! $field->isInMeta())));

            if ($columns === []) {
                continue;
            }
            $missing = StorageHealth::missingColumns($storage, $kind.'s', $columns);

            if ($missing !== []) {
                $found[] = ['table' => $storage->prefix().$kind.'s', 'model' => $models[$kind], 'columns' => $missing];
            }
        }

        return $found;
    }

    /**
     * Fields of each grant kind the source writes: those of its model, then those of the panel, by name.
     *
     * @return array<'role_grant'|'permission_grant', array<string, Field>>
     */
    private function declaredFields(Panel $panel): array
    {
        $models = $this->storageModels();
        $declared = [];

        foreach (['role_grant' => FieldTarget::RoleGrant, 'permission_grant' => FieldTarget::PermissionGrant] as $kind => $target) {
            if ($kind === 'permission_grant' && $this->onlyRoles) {
                continue;
            }
            $class = $models[$kind];
            $fields = [];

            foreach ([...(is_a($class, RoleGrant::class, true) || is_a($class, PermissionGrant::class, true) ? $class::azguardFields() : []), ...$panel->fields($target)] as $field) {
                $fields[$field->name()] ??= $field;
            }
            $declared[$kind] = $fields;
        }

        return $declared;
    }

    public function describe(Panel $panel, ?TenantRef $tenant = null): SourceDescription
    {
        $this->bindPanelServices($panel);

        return new SourceDescription(
            $this->id(),
            self::class,
            [ProvidesGrants::class, ProvidesRoleGrants::class, ProvidesPermissions::class, FencesReads::class, FiltersQueries::class, DescribesSchema::class],
            $this->dynamic,
            label: 'Database',
            fields: [
                FieldTarget::RoleGrant->value => $this->modelFields('role_grant'),
                FieldTarget::PermissionGrant->value => $this->onlyRoles ? [] : $this->modelFields('permission_grant'),
            ],
        );
    }

    /**
     * Fields the grant model of a kind declares, marked with the model as `GrantFields` marks them; no database read.
     *
     * @return list<Field>
     */
    private function modelFields(string $kind): array
    {
        $class = $this->selectedModels[$kind] ?? $this->services()->make(AzGuardConfig::class)->defaultModels()[$kind];

        if (! is_a($class, RoleGrant::class, true) && ! is_a($class, PermissionGrant::class, true)) {
            throw new StorageMismatchException('Storage model '.$class.' must be a grant model.');
        }
        $fields = [];

        foreach ($class::azguardFields() as $field) {
            $fields[] = $field->withContribution('model:'.$class);
        }

        return $fields;
    }

    /** @return iterable<PermissionDefinition> */
    public function permissions(Panel $panel, ?TenantRef $tenant = null): iterable
    {
        if (! $this->dynamic) {
            return [];
        }

        if ($tenant === null) {
            throw new DefinitionException('Dynamic permissions require an explicit tenant.');
        }

        $this->bindPanelServices($panel);
        $session = $this->resolvedStorage()->readSession($panel->settings()->reads(), $panel->id());
        $fingerprint = $this->services()->make(PanelRegistry::class)->fingerprint($panel->id());
        [, $rows] = $this->consistently($session, $panel, $fingerprint, fn (): array => $this->permissionRows($session, $panel, $tenant));

        return $this->definitions($session, $panel, $tenant, $rows);
    }

    /** @return StorageReadSession */
    #[Internal('The engine retains this pinned handle for the complete Prepare/authority attempt.')]
    public function openReadSession(EvaluationContext $context): object
    {
        $this->bindContext($context);

        return $this->resolvedStorage()->readSession($this->reads($context), $context->panel()->id());
    }

    private function reads(EvaluationContext $context): Reads
    {
        return $context instanceof PrimaryReadContext && $context->requiresPrimary()
            ? Reads::Primary
            : $context->panel()->settings()->reads();
    }

    /** @param StorageReadSession $session */
    #[Internal('Read both edges on the same attempt handle.')]
    public function readState(object $session, EvaluationContext $context): StateToken
    {
        return $this->token(self::assertSession($session), $context->panel(), $context->state()->fingerprint());
    }

    /**
     * @param  StorageReadSession  $session
     * @return list<PermissionDefinition>
     */
    #[Internal('Unfenced capability; the engine owns the surrounding whole-attempt fence.')]
    public function readPermissions(object $session, Panel $panel, TenantRef $tenant): array
    {
        $session = self::assertSession($session);

        if (! $this->dynamic) {
            return [];
        }

        return $this->definitions($session, $panel, $tenant, $this->permissionRows($session, $panel, $tenant));
    }

    /**
     * @param  StorageReadSession  $session
     * @return array{StateToken, list<PermissionDefinition>}
     */
    #[Internal('The dynamic catalog of the tenant at one state of the panel: raw rows read consistently, definitions built after the read.')]
    public function materializePermissions(object $session, EvaluationContext $context, TenantRef $tenant, ?StateToken $before = null): array
    {
        $session = self::assertSession($session);

        if (! $this->dynamic) {
            return [$this->readState($session, $context), []];
        }
        [$state, $rows] = $this->readConsistently($session, $context, fn (): array => $this->permissionRows($session, $context->panel(), $tenant), $before);

        return [$state, $this->definitions($session, $context->panel(), $tenant, $rows)];
    }

    /** @return list<array<string, mixed>> */
    private function permissionRows(StorageReadSession $session, Panel $panel, TenantRef $tenant): array
    {
        $rows = [];
        foreach ($session->table('permissions')->where('panel', $panel->id())->where('tenant_key', $tenant->key())->get() as $row) {
            $rows[] = Narrow::row($row);
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<PermissionDefinition>
     */
    private function definitions(StorageReadSession $session, Panel $panel, TenantRef $tenant, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $model = $session->model('permission', $this->selectedModels['permission'] ?? null);
        $definitions = [];
        foreach ($rows as $row) {
            $permission = $model->newFromBuilder($row);

            if (! $permission instanceof Permission || $permission->panel() !== $panel->id() || ! $permission->tenantRef()->equals($tenant)) {
                throw new InvalidSourceContributionException('Dynamic permission identity differs from its query.');
            }
            $definitions[] = new PermissionDefinition(
                local: $permission->permissionKey()->local(), authority: PermissionAuthority::Grants,
                label: $permission->displayText('label'), group: $permission->displayText('group'),
                description: $permission->displayText('description'),
            );
        }

        return $definitions;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    #[Internal('Joint root helper; the public host facade is defined separately.')]
    public function withinAuthorityTransaction(Panel $panel, Closure $callback): mixed
    {
        $this->bindPanelServices($panel);

        return $this->resolvedStorage()->withinAuthorityTransaction($panel->id(), $callback);
    }

    /**
     * Applies one change the change pipeline validated, inside the active mutation of the bound panel.
     *
     * @throws UnsupportedDirectWriteException outside the pipeline or the mutation, or for a foreign panel
     * @throws PanelNotWritableException when a roles-only writer receives a permission grant or update, or a writer without
     *                                   `dynamicPermissions()` receives a change of a dynamic permission
     */
    public function apply(Change $change): ChangeResult
    {
        $panel = $this->panelId ?? throw new DefinitionException('Attach DatabaseSource to a panel before applying changes.');

        if (! $change->isFinal() || $change->panel !== $panel) {
            throw new UnsupportedDirectWriteException('DatabaseSource applies only changes the change pipeline validated for panel '.$panel.'.');
        }

        if ($change->type->isTouch()) {
            return $this->touch($change, $panel);
        }

        if ($change->isAction() && ! $this->dynamic) {
            throw new PanelNotWritableException('Panel '.$panel.' does not declare dynamic permissions.');
        }

        // A roles-only writer still removes a permission grant stored before it became roles-only: cleanup stays possible.
        if ($this->onlyRoles && ! $change->isAction() && ! $change->isRole() && ! $change->type->isRevocation()) {
            throw new PanelNotWritableException('Panel '.$panel.' stores role grants only.');
        }
        $storage = $this->resolvedStorage();
        $reads = $this->lockedReads($this->services()->make(PanelRegistry::class)->get($panel));

        return $change->isAction()
            ? new ActionWriter($storage->mutation($panel), $reads)->apply($change)
            : new GrantWriter($storage, $storage->mutation($panel), $reads)->apply($change);
    }

    /**
     * Raises the state version of the panel inside its active mutation: the only effect is an `Updated` one without a
     * record, which carries the version before the touch and the reason.
     */
    private function touch(Change $change, string $panel): ChangeResult
    {
        $reads = $this->lockedReads($this->services()->make(PanelRegistry::class)->get($panel));
        $previous = $reads->state()->version;
        $this->resolvedStorage()->mutation($panel)->touch($panel);
        $effect = new ChangeEffect(EffectKind::Updated, $change->type, null, null, strtolower((string) Str::ulid()), previousVersion: $previous, reason: $change->reason);

        return ChangeResult::written(null, [$effect], $reads->token(1),
            $change->correlationId() ?? throw new UnsupportedDirectWriteException('A change is applied by the change pipeline.'));
    }

    /**
     * @param  Closure(): void  $callback
     *
     * @throws UnsupportedDirectWriteException outside the active mutation of the panel
     */
    #[Internal('Runs `$callback` after the root commit that makes the active mutation of the panel durable; a rollback of that commit, a retry or a failed mutation drops it.')]
    public function afterCommit(Panel $panel, Closure $callback): void
    {
        $this->bindPanelServices($panel);
        $this->resolvedStorage()->mutation($panel->id())->afterCommit($callback);
    }

    /**
     * @param  Closure(): void  $callback
     */
    #[Internal('Runs `$callback` after the commit of the transaction the package itself holds open on the storage of the panel and returns true; returns false, running nothing, when no such transaction is active.')]
    public function afterAuthorityCommit(Closure $callback): bool
    {
        $storage = $this->resolvedStorage();

        if ($storage->authorityTransaction() === null) {
            return false;
        }
        $storage->connection()->afterCommit($callback);

        return true;
    }

    /**
     * @return StorageMutation
     *
     * @throws UnsupportedDirectWriteException outside the active mutation of the panel
     */
    #[Internal('The active mutation of the panel, for the participants of the change pipeline.')]
    public function mutation(Panel $panel): object
    {
        $this->bindPanelServices($panel);

        return $this->resolvedStorage()->mutation($panel->id());
    }

    #[Internal('What identifies the storage this source reads and writes.')]
    public function descriptor(): StorageDescriptor
    {
        if (! $this->selectedStorage instanceof Storage) {
            return $this->services()->make(StorageRegistry::class)->descriptor($this->selectedStorage);
        }
        $storage = $this->selectedStorage;

        return new StorageDescriptor($storage->id(), $storage->connectionName(), $storage->prefix(), $storage->hostKeys());
    }

    /**
     * @return list<TenantRef>
     */
    #[Internal('Tenants of the panel that still hold a grant whose expiry has passed; `$tenant` narrows to one.')]
    public function tenantsWithExpired(Panel $panel, ?TenantRef $tenant, DateTimeImmutable $now): array
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $tenant, $now): array {
            $found = [];
            foreach (['role_grants', 'permission_grants'] as $table) {
                $query = $session->table($table)->where('panel', $panel->id())->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));

                if ($tenant !== null) {
                    $query->where('tenant_key', $tenant->key());
                }
                foreach ($query->select('tenant_key', 'tenant_type', 'tenant_id')->distinct()->orderBy('tenant_key')->get() as $row) {
                    $found[Narrow::string($row->tenant_key, 'tenant_key')] = self::tenantOf($row);
                }
            }
            ksort($found, SORT_STRING);

            return array_values($found);
        });
    }

    /**
     * @return list<TenantRef>
     */
    #[Internal('Tenants of the panel that hold a stored grant of the role key `$role`, in every origin.')]
    public function tenantsHolding(Panel $panel, string $role): array
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $role): array {
            $found = [];
            foreach ($session->table('role_grants')->where('panel', $panel->id())->where('role', $role)
                ->select('tenant_key', 'tenant_type', 'tenant_id')->distinct()->orderBy('tenant_key')->get() as $row) {
                $found[Narrow::string($row->tenant_key, 'tenant_key')] = self::tenantOf($row);
            }

            return array_values($found);
        });
    }

    #[Internal('How many grants of the panel expired by `$now`, in every origin; `$tenant` narrows to one. Counted for a dry run of the prune, never for a decision.')]
    public function countExpired(Panel $panel, ?TenantRef $tenant, DateTimeImmutable $now): int
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $tenant, $now): int {
            $count = 0;
            foreach (['role_grants', 'permission_grants'] as $table) {
                $query = $session->table($table)->where('panel', $panel->id())->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));

                if ($tenant !== null) {
                    $query->where('tenant_key', $tenant->key());
                }
                $count += $query->count();
            }

            return $count;
        });
    }

    /**
     * @return array<string, int>
     */
    #[Internal('Distinct subjects with a stored role grant that has not expired by `$now`, by role key, in the tenant and every origin and context. Read for listings, never for a decision.')]
    public function holderCounts(Panel $panel, TenantRef $tenant, DateTimeImmutable $now): array
    {
        return $this->readPrimary($panel, static function (StorageReadSession $session) use ($panel, $tenant, $now): array {
            $holders = $session->table('role_grants')->where('panel', $panel->id())->where('tenant_key', $tenant->key())
                ->where(static fn (Builder $query): Builder => $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')))
                ->select('role', 'subject_type', 'subject_id')->distinct();
            $counts = [];
            foreach ($session->query()->fromSub($holders, 'holders')->select('role')->selectRaw('count(*) as holders')
                ->groupBy('role')->orderBy('role')->get() as $row) {
                $counts[Narrow::string($row->role, 'role')] = Narrow::int($row->holders, 'holders');
            }

            return $counts;
        });
    }

    /**
     * @return list<string>
     */
    #[Internal('Origins of the stored grants of the subject in the tenant, of both kinds, sorted.')]
    public function grantOrigins(Panel $panel, TenantRef $tenant, SubjectRef $subject): array
    {
        return $this->readPrimary($panel, function (StorageReadSession $session) use ($panel, $tenant, $subject): array {
            $hostKeys = $this->resolvedStorage()->hostKeys();
            $origins = [];
            foreach (['role_grants', 'permission_grants'] as $table) {
                foreach ($session->table($table)->where('panel', $panel->id())->where('tenant_key', $tenant->key())
                    ->where('subject_type', $subject->type())->where('subject_id', HostKeyColumns::bound($hostKeys, $subject->id()))
                    ->distinct()->pluck('origin') as $origin) {
                    if (is_string($origin)) {
                        $origins[$origin] = true;
                    }
                }
            }
            $origins = array_keys($origins);
            sort($origins, SORT_STRING);

            return $origins;
        });
    }

    /**
     * Runs a discovery or listing query on an initialized primary read snapshot when outside an active transaction.
     *
     * @template T
     *
     * @param  Closure(StorageReadSession): T  $read
     * @return T
     */
    private function readPrimary(Panel $panel, Closure $read): mixed
    {
        $this->bindPanelServices($panel);
        $session = $this->resolvedStorage()->readSession(Reads::Primary, $panel->id());

        return $session->canSnapshot()
            ? $session->snapshot(static fn (): mixed => $read($session))
            : $read($session);
    }

    #[Internal('One stored grant by id inside the panel, tenant and origin, whatever its state, read on the primary outside any mutation; a foreign or malformed id is null.')]
    public function inspectGrant(Panel $panel, TenantRef $tenant, string $origin, string $id): ?GrantRecord
    {
        return $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): ?GrantRecord => $inspection->find($tenant, $origin, $id));
    }

    /**
     * @param  array{'role'|'permission', int}|null  $after
     * @return list<GrantRecord>
     */
    #[Internal('At most `$limit` stored grants of the panel, tenant and origin that match the filter after `$after`, expired and orphaned grants included as the filter asks.')]
    public function inspectGrants(Panel $panel, TenantRef $tenant, string $origin, GrantFilter $filter, ?array $after, DateTimeImmutable $now, int $limit): array
    {
        return $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): array => $inspection->page($tenant, $origin, $filter, $after, $now, $limit));
    }

    /**
     * @param  'role'|'permission'  $kind
     * @return list<RoleGrant|PermissionGrant>
     */
    #[Internal('The stored grants of one kind of the subject inside the panel, tenant and origin as write-guarded models of the panel, in one context or in all contexts of the tenant, whatever their state.')]
    public function grantModels(Panel $panel, TenantRef $tenant, string $origin, string $kind, SubjectRef $subject, ?AssignmentScopeRef $context): array
    {
        return $this->inspecting($panel, $tenant, static fn (GrantInspection $inspection): array => $inspection->models($kind, $tenant, $origin, $subject, $context));
    }

    /**
     * One read of stored grants on a pinned primary session between two equal state reads, with the catalog of the
     * tenant read on the same session; up to three attempts.
     *
     * @template T
     *
     * @param  Closure(GrantInspection): T  $read
     * @return T
     */
    private function inspecting(Panel $panel, TenantRef $tenant, Closure $read): mixed
    {
        $this->bindPanelServices($panel);
        $storage = $this->resolvedStorage();
        $session = $storage->readSession(Reads::Primary, $panel->id());
        $registry = $this->services()->make(PanelRegistry::class);
        $fingerprint = $registry->fingerprint($panel->id());

        if ($session->canSnapshot() && $storage->hasTransactionInitializer()) {
            return $session->snapshot(function () use ($session, $storage, $panel, $tenant, $registry, $read): mixed {
                $catalog = $registry->catalog($panel->id())->withDynamic($this->readPermissions($session, $panel, $tenant));

                return $read(new GrantInspection($session, $storage->hostKeys(), $panel, $catalog, $this->onlyRoles,
                    new GrantRows($session, $panel, $registry, $this->selectedModels)));
            });
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $before = $this->token($session, $panel, $fingerprint);
            $catalog = $registry->catalog($panel->id())->withDynamic($this->readPermissions($session, $panel, $tenant));
            $result = $read(new GrantInspection($session, $storage->hostKeys(), $panel, $catalog, $this->onlyRoles,
                new GrantRows($session, $panel, $registry, $this->selectedModels)));

            if ($before->equals($this->token($session, $panel, $fingerprint))) {
                return $result;
            }
        }

        throw new ConsistencyException('Stored grants changed during all three inspection attempts.');
    }

    /**
     * @return LockedReads
     *
     * @throws UnsupportedDirectWriteException outside the active mutation of the panel
     */
    #[Internal('Reads of the change pipeline under the panel lock of the active mutation.')]
    public function lockedReads(Panel $panel): object
    {
        $this->bindPanelServices($panel);
        $storage = $this->resolvedStorage();

        return new LockedReads($storage, $storage->mutation($panel->id()), $panel, $this->services()->make(PanelRegistry::class), $this->selectedModels, $this->dynamic);
    }

    #[Internal('Whether a transaction is already open on the writer connection; its commit is then not ours.')]
    public function inTransaction(): bool
    {
        return $this->resolvedStorage()->connection()->transactionLevel() > 0;
    }

    /** @template T
     * @param  Closure(): T  $callback
     * @return T
     */
    public function transaction(Closure $callback): mixed
    {
        $panel = $this->panelId ?? throw new DefinitionException('Attach DatabaseSource to a panel before opening its transaction.');

        return $this->resolvedStorage()->mutate($panel, static fn (): mixed => $callback());
    }

    public function state(Panel $panel, TenantRef $tenant): StateToken
    {
        $this->bindPanelServices($panel);
        $session = $this->resolvedStorage()->readSession($panel->settings()->reads(), $panel->id());

        return $this->token($session, $panel, $this->services()->make(PanelRegistry::class)->fingerprint($panel->id()));
    }

    /** @param list<AccessScope> $scopes
     * @return iterable<Grant>
     */
    public function grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        if ($this->onlyRoles || $scopes === []) {
            return [];
        }

        return $this->readContributions($subject, $scopes, $context)['grants'];
    }

    /** @param list<AccessScope> $scopes
     * @return iterable<RoleContribution>
     */
    public function roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable
    {
        if ($scopes === []) {
            return [];
        }

        return $this->readContributions($subject, $scopes, $context)['roles'];
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @return array{state: StateToken, grants: list<Grant>, roles: list<RoleContribution>}
     */
    #[Internal('one whole-set fence for both capabilities.')]
    public function readContributions(SubjectRef $subject, array $scopes, EvaluationContext $context): array
    {
        $this->bindContext($context);
        [$state, $items] = $this->materializeAssignments($this->resolvedStorage()->readSession($this->reads($context), $context->panel()->id()), $context, $subject, $scopes);

        return ['state' => $state, ...$items];
    }

    /**
     * @param  StorageReadSession  $session
     * @param  list<AccessScope>  $scopes
     * @return array{StateToken, array{grants: list<Grant>, roles: list<RoleContribution>}}
     */
    #[Internal('Both capabilities at one state of the panel: raw rows read consistently, contributions hydrated once after the read.')]
    public function materializeAssignments(object $session, EvaluationContext $context, SubjectRef $subject, array $scopes, ?StateToken $before = null): array
    {
        $session = self::assertSession($session);
        $this->prepareAssignments($session, $context);
        [$state, $rows] = $this->readConsistently($session, $context, fn (): array => $this->assignmentRows($session, $context, $subject, $scopes), $before, $subject);

        return [$state, $this->hydrateAssignments($session, $context, $subject, $rows)];
    }

    /** @param StorageReadSession $session */
    #[Internal('Checks the models and fields of both assignment kinds before any read.')]
    public function prepareAssignments(object $session, EvaluationContext $context): void
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        if (! $this->onlyRoles) {
            $this->hydrator($session, 'permission_grant', $context);
        }
        $this->hydrator($session, 'role_grant', $context);
    }

    /**
     * @param  StorageReadSession  $session
     * @param  list<AccessScope>  $scopes
     * @return array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}
     */
    #[Internal('Raw assignment rows of one subject on the session, inside the caller\'s consistent read: scopes in chunks of 100 pairs, plain arrays, no model or host code.')]
    public function assignmentRows(object $session, EvaluationContext $context, SubjectRef $subject, array $scopes): array
    {
        $session = self::assertSession($session);
        $this->bindContext($context);
        $rows = ['permission_grant' => [], 'role_grant' => []];
        foreach (['permission_grant', 'role_grant'] as $kind) {
            if ($kind === 'permission_grant' && $this->onlyRoles) {
                continue;
            }
            foreach (array_chunk($scopes, 100) as $chunk) {
                $rows[$kind] = [...$rows[$kind], ...$this->rows($session, $kind, $subject, $chunk, $context)];
            }
        }

        return $rows;
    }

    /**
     * Subjects per IN list of {@see assignmentRowsMany()}, with up to 100 scope pairs (two bindings each) beside it:
     * below the bound-parameter limit of every supported driver (SQLite before 3.32 allows 999).
     */
    public const int ASSIGNMENT_SUBJECT_CHUNK = 500;

    /**
     * @param  StorageReadSession  $session
     * @param  array<int|string, SubjectRef>  $subjects
     * @param  list<AccessScope>  $scopes
     * @return array<int|string, array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}|Throwable>
     */
    #[Internal('The raw assignment rows of many subjects of one panel under the same scopes, as {@see assignmentRows()} returns them for each, in one statement per kind, subject type and chunk instead of one per subject and kind. A subject whose id is not a host key of the storage gets its error instead of rows; the others are unaffected.')]
    public function assignmentRowsMany(object $session, EvaluationContext $context, array $subjects, array $scopes): array
    {
        $session = self::assertSession($session);
        $this->bindContext($context);
        $scopes = self::validatedScopes($scopes);
        $hostKeys = $this->resolvedStorage()->hostKeys();
        [$result, $byType] = [[], []];
        foreach ($subjects as $member => $subject) {
            try {
                $byType[$subject->type()][HostKeyColumns::canonical($hostKeys, $subject->id())][] = $member;
                $result[$member] = ['permission_grant' => [], 'role_grant' => []];
            } catch (Throwable $error) {
                $result[$member] = $error;
            }
        }

        if ($scopes === []) {
            return $result;
        }
        foreach (['permission_grant', 'role_grant'] as $kind) {
            if ($kind === 'permission_grant' && $this->onlyRoles) {
                continue;
            }
            foreach ($byType as $type => $members) {
                foreach (array_chunk(array_keys($members), self::ASSIGNMENT_SUBJECT_CHUNK) as $ids) {
                    foreach (array_chunk($scopes, 100) as $chunk) {
                        $query = $session->table($kind === 'role_grant' ? 'role_grants' : 'permission_grants')
                            ->where('panel', $context->panel()->id())->where('subject_type', $type)
                            ->whereIn('subject_id', array_map(static fn (int|string $id): int|string => HostKeyColumns::bound($hostKeys, $id), $ids))
                            ->where(function (Builder $query) use ($chunk): void {
                                foreach ($chunk as $scope) {
                                    $query->orWhere(fn (Builder $pair): Builder => $pair->where('tenant_key', $scope->tenant->key())->where('context_key', $scope->context->key()));
                                }
                            });
                        // The same stable order as the per-subject read: contributions keep the order of their grants.
                        foreach ($query->orderBy('id')->get() as $row) {
                            $row = Narrow::row($row);
                            $id = $row['subject_id'] ?? null;

                            foreach ((is_int($id) || is_string($id)) ? $members[(string) $id] ?? [] : [] as $member) {
                                $rows = $result[$member];

                                if (is_array($rows)) {
                                    $rows[$kind][] = $row;
                                    $result[$member] = $rows;
                                }
                            }
                        }
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param  StorageReadSession  $session
     * @param  array{permission_grant: list<array<string, mixed>>, role_grant: list<array<string, mixed>>}  $rows
     * @return array{grants: list<Grant>, roles: list<RoleContribution>}
     */
    #[Internal('Grants and role contributions of raw rows, built after the read committed.')]
    public function hydrateAssignments(object $session, EvaluationContext $context, SubjectRef $subject, array $rows): array
    {
        $session = self::assertSession($session);

        return [
            'grants' => $this->hydrate($session, 'permission_grant', $rows['permission_grant'], $subject, $context),
            'roles' => $this->hydrate($session, 'role_grant', $rows['role_grant'], $subject, $context),
        ];
    }

    public function contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): AssignmentScopeSelection
    {
        IdentityCodec::assertTypeAlias($contextType);

        if ($key->panel() !== $context->panel()->id()) {
            throw new InvalidSourceContributionException('Selection permission belongs to another panel.');
        }

        $this->bindContext($context);

        return $this->materializeSelection($this->resolvedStorage()->readSession($this->reads($context), $context->panel()->id()), $subject, $key, $contextType, $context)[1];
    }

    /**
     * @param  StorageReadSession  $session
     * @return array{StateToken, AssignmentScopeSelection}
     */
    #[Internal('The selection at one state of the panel: raw witnesses read consistently, hydrated after the read.')]
    public function materializeSelection(object $session, SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context, ?StateToken $before = null): array
    {
        $session = self::assertSession($session);
        IdentityCodec::assertTypeAlias($contextType);

        if ($key->panel() !== $context->panel()->id()) {
            throw new InvalidSourceContributionException('Selection permission belongs to another panel.');
        }
        [$state, $rows] = $this->readConsistently($session, $context, function () use ($session, $subject, $contextType, $context): array {
            $roles = $this->rows($session, 'role_grant', $subject, [], $context, $contextType);
            $grants = $this->onlyRoles ? [] : $this->rows($session, 'permission_grant', $subject, [], $context, $contextType);

            if (count($roles) + count($grants) > 10000) {
                throw new InvalidSourceContributionException('Database selection exceeds the 10000 assignment witness budget.');
            }

            return ['role_grant' => $roles, 'permission_grant' => $grants];
        }, $before, $subject);

        return [$state, (function () use ($session, $subject, $context, $rows): AssignmentScopeSelection {
            $contributions = [...$this->hydrate($session, 'role_grant', $rows['role_grant'], $subject, $context),
                ...$this->hydrate($session, 'permission_grant', $rows['permission_grant'], $subject, $context)];

            if (count($contributions) > 10000) {
                throw new InvalidSourceContributionException('Database selection exceeds the 10000 assignment witness budget.');
            }
            $refs = [];
            $everywhere = false;
            foreach ($contributions as $item) {
                $ref = $item->scope->context;

                if ($ref->isGlobal()) {
                    $everywhere = true;

                    continue;
                }
                $refs[$ref->key()] = $ref;
            }

            if ($contributions === []) {
                return AssignmentScopeSelection::nowhere();
            }

            return $everywhere ? AssignmentScopeSelection::everywhere($contributions) : AssignmentScopeSelection::in(array_values($refs), $contributions);
        })()];
    }

    /** @param array<mixed> $scopes
     * @return list<AccessScope>
     */
    private static function validatedScopes(array $scopes): array
    {
        if (! array_is_list($scopes)) {
            throw new InvalidSourceContributionException('Assignment scopes must be a list.');
        }
        foreach ($scopes as $scope) {
            if (! $scope instanceof AccessScope) {
                throw new InvalidSourceContributionException('Assignment scope must be AccessScope.');
            }
        }

        return $scopes;
    }

    private function resolvedStorage(): Storage
    {
        return $this->selectedStorage instanceof Storage ? $this->selectedStorage : $this->services()->make(StorageRegistry::class)->get($this->selectedStorage);
    }

    /**
     * @template T
     *
     * @param  StorageReadSession  $session
     * @param  Closure(): T  $rows
     * @param  ?StateToken  $before  a state read on this session earlier, the start of the first attempt's fence
     * @return array{StateToken, T}
     */
    #[Internal('Raw rows read at one state of the panel, with that state. `$rows` reads plain rows on the session and nothing else (no model, event or host code). Without an open transaction the state and the rows are read in one snapshot transaction and never retried; inside tentative authority or a test baseline a bounded fence repeats the raw reads up to three times, then ConsistencyException (audits/2026-10-09-consistency-design.md, steps 1-2).')]
    public function readConsistently(object $session, EvaluationContext $context, Closure $rows, ?StateToken $before = null, ?SubjectRef $subject = null): array
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        return $this->consistently($session, $context->panel(), $context->state()->fingerprint(), $rows, $before, $subject);
    }

    /** @param StorageReadSession $session */
    #[Internal('The observed state of one subject\'s grants: panel version, epoch, incarnation and the subject\'s revision, read in one statement.')]
    public function readObserved(object $session, EvaluationContext $context, SubjectRef $subject): StateToken
    {
        $session = self::assertSession($session);
        $this->bindContext($context);

        return $this->token($session, $context->panel(), $context->state()->fingerprint(), $subject);
    }

    /**
     * @param  StorageReadSession  $session
     * @param  array<array-key, array{EvaluationContext, SubjectRef}>  $entries
     * @return array<array-key, StateToken> by the keys of $entries
     */
    #[Internal('The observed states of many subjects of this source\'s panel: {@see readObserved()} for a DecisionSet, one statement per subject type and {@see StorageReadSession::OBSERVED_CHUNK} subjects instead of one per subject.')]
    public function readObservedMany(object $session, array $entries): array
    {
        $session = self::assertSession($session);
        $ids = [];
        foreach ($entries as $n => [$context, $subject]) {
            $this->bindContext($context);
            $ids[$subject->type()][$n] = HostKeyColumns::canonical($this->resolvedStorage()->hostKeys(), $subject->id());
        }
        $tokens = [];
        foreach ($ids as $type => $byEntry) {
            [$state, $revisions] = $session->observedMany($this->panelId ?? '', $type, array_values($byEntry));
            foreach ($byEntry as $n => $id) {
                $panel = $entries[$n][0]->panel();
                $tokens[$n] = StateToken::of($this->resolvedStorage()->id(), $panel->id(), $state->incarnation ?? 'uninitialized', $state->version ?? 0,
                    $panel->settings()->cacheGeneration(), $entries[$n][0]->state()->fingerprint(), $state->epoch ?? 0, $revisions[$id] ?? 0);
            }
        }

        return $tokens;
    }

    private static function assertSession(object $session): StorageReadSession
    {
        return $session instanceof StorageReadSession
            ? $session
            : throw new InvalidArgumentException('DatabaseSource requires an internal StorageReadSession instance.');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $rows
     * @return array{StateToken, T}
     */
    private function consistently(StorageReadSession $session, Panel $panel, string $fingerprint, Closure $rows, ?StateToken $earlier = null, ?SubjectRef $subject = null): array
    {
        if ($session->canSnapshot()) {
            // One snapshot: the state is read inside it, never taken from an earlier autocommit read.
            return $session->snapshot(fn (): array => [$this->token($session, $panel, $fingerprint, $subject), $rows()]);
        }
        $earlier = $earlier !== null && ($subject === null) === ($earlier->subjectRevision() === null) ? $earlier : null;

        // Tentative authority (the panel is locked by this root) and a test baseline read inside an open transaction
        // of their own; they keep the bounded fence.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $before = $attempt === 0 && $earlier !== null ? $earlier : $this->token($session, $panel, $fingerprint, $subject);
            $result = $rows();

            if ($before->equals($this->token($session, $panel, $fingerprint, $subject))) {
                return [$before, $result];
            }
        }

        throw new ConsistencyException('DatabaseSource authority changed during all three read attempts.');
    }

    /** The tenant of a grant row: global without a tenant type. */
    private static function tenantOf(object $row): TenantRef
    {
        $type = property_exists($row, 'tenant_type') ? $row->tenant_type : null;

        return $type === null ? TenantRef::global()
            : TenantRef::of(Narrow::string($type, 'tenant_type'), Narrow::string(property_exists($row, 'tenant_id') ? $row->tenant_id : null, 'tenant_id'));
    }

    private function token(StorageReadSession $session, Panel $panel, string $fingerprint, ?SubjectRef $subject = null): StateToken
    {
        if ($subject === null) {
            [$state, $revision] = [$session->state($panel->id()), null];
        } else {
            [$state, $revision] = $session->observed($panel->id(), $subject->type(), HostKeyColumns::canonical($this->resolvedStorage()->hostKeys(), $subject->id()));
        }

        return StateToken::of($this->resolvedStorage()->id(), $panel->id(), $state->incarnation ?? 'uninitialized', $state->version ?? 0,
            $panel->settings()->cacheGeneration(), $fingerprint, $state->epoch ?? 0, $revision);
    }

    /**
     * Raw rows of one kind of assignment: plain arrays, no model, cast, event or host code. A consistent read repeats
     * or snapshots only this part (audits/2026-10-09-consistency-design.md, step 1).
     *
     * @param  list<AccessScope>  $scopes
     * @return list<array<string, mixed>>
     */
    private function rows(StorageReadSession $session, string $kind, SubjectRef $subject, array $scopes, EvaluationContext $context, ?string $contextType = null): array
    {
        $scopes = self::validatedScopes($scopes);
        $storage = $this->resolvedStorage();
        $query = $session->table($kind === 'role_grant' ? 'role_grants' : 'permission_grants')
            ->where('panel', $context->panel()->id())->where('subject_type', $subject->type())
            ->where('subject_id', HostKeyColumns::bound($storage->hostKeys(), $subject->id()));

        if ($contextType !== null) {
            $tenants = [$context->scope()->tenant->key()];

            if ($context->panel()->tenants()->globalRoles() !== []) {
                $tenants[] = TenantRef::global()->key();
            }
            $query->whereIn('tenant_key', array_unique($tenants))->where(function (Builder $query) use ($contextType): void {
                $query->whereNull('context_type')->orWhere('context_type', $contextType);
            });
        } else {
            if ($scopes === []) {
                return [];
            }
            $query->where(function (Builder $query) use ($scopes): void {
                foreach ($scopes as $scope) {
                    $query->orWhere(fn (Builder $pair): Builder => $pair->where('tenant_key', $scope->tenant->key())->where('context_key', $scope->context->key()));
                }
            });
        }
        $rows = [];

        if ($contextType === null) {
            // A stable order on every engine: contributions keep the order of their grants.
            foreach ($query->orderBy('id')->get() as $row) {
                $rows[] = Narrow::row($row);
            }

            return $rows;
        }
        // Visibility enumeration has an explicit budget; every raw witness survives ref deduplication.
        $selected = $query->orderBy('id')->limit(10001)->get();

        if ($selected->count() > 10000) {
            throw new InvalidSourceContributionException('Database selection exceeds the 10000 assignment witness budget.');
        }
        foreach ($selected as $row) {
            $rows[] = Narrow::row($row);
        }

        return $rows;
    }

    /**
     * The model and the decision fields of a kind, resolved (and validated) before any row is read.
     *
     * @return array{Model, GrantFields}
     */
    private function hydrator(StorageReadSession $session, string $kind, EvaluationContext $context): array
    {
        $model = $session->model($kind, $this->selectedModels[$kind] ?? null);
        $target = $kind === 'role_grant' ? FieldTarget::RoleGrant : FieldTarget::PermissionGrant;

        return [$model, GrantFields::for($session, $target, $model::class, $context->panel()->fields($target), $this->fields[$kind])];
    }

    /**
     * Contributions of raw rows, after the consistent read: models, casts and `retrieved` listeners run here once and
     * never cause a re-read; an exception here is a source error, not a consistency error.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return ($kind is 'role_grant' ? list<RoleContribution> : list<Grant>)
     */
    private function hydrate(StorageReadSession $session, string $kind, array $rows, SubjectRef $subject, EvaluationContext $context): array
    {
        if ($rows === []) {
            return [];
        }
        [$model, $fields] = $this->hydrator($session, $kind, $context);
        $items = [];
        foreach ($rows as $row) {
            $assignment = $model->newFromBuilder($row);

            if (! $assignment instanceof RoleGrant && ! $assignment instanceof PermissionGrant) {
                throw new InvalidSourceContributionException('Invalid assignment model.');
            }

            if (! $assignment->subjectRef()->equals($subject) || $assignment->panel() !== $context->panel()->id()) {
                throw new InvalidSourceContributionException('Assignment identity differs from its query.');
            }
            $scope = AccessScope::in($assignment->tenantRef(), $assignment->assignmentScopeRef());
            $items[] = $assignment instanceof RoleGrant
                ? RoleContribution::of($assignment->roleKey(), $scope, $this->id(), $assignment->origin(), $assignment->expiresAt(), $fields->decisionValues($assignment))
                : Grant::of(PermissionPattern::of($assignment->panel(), $assignment->permissionKey()->local()), $this->id(), $scope, origin: $assignment->origin(), expiresAt: $assignment->expiresAt(), fields: $fields->decisionValues($assignment));
        }

        return $items;
    }
}
