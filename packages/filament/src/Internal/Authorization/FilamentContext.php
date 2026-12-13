<?php

declare(strict_types=1);

namespace AzGuard\Filament\Internal\Authorization;

use AzGuard\Contracts\Panels\PanelAccess;
use AzGuard\Contracts\Subjects\AzGuardSubject;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Exceptions\Changes\UnknownPermissionException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\AzGuardPlugin;
use AzGuard\Filament\Concerns\AuthorizesResource;
use AzGuard\Filament\Internal\Reflection\ClassTraits;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Laravel\Gate\GateBridge;
use AzGuard\Panels\Reads;
use AzGuard\Support\ModelKey;
use BackedEnum;
use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel as FilamentPanel;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Packman\Filament\Contracts\FilamentPanelPlugin;
use ReflectionProperty;
use Throwable;
use UnitEnum;

/**
 * A Filament panel with the AzGuard plugin, as the authorization of its resources, pages and widgets sees it.
 *
 * @internal
 */
#[Internal]
final readonly class FilamentContext
{
    /**
     * @param  list<string>|null  $abilitiesOverride
     * @param  array{resources: list<string>, pages: list<string>, widgets: list<string>}|null  $excludeOverride
     */
    private function __construct(
        public FilamentPanel $panel,
        public FilamentPanelPlugin $plugin,
        private ?array $abilitiesOverride = null,
        private ?array $excludeOverride = null,
    ) {}

    /**
     * The current or serving Filament panel paired with an explicit `FilamentPanelPlugin` instance.
     */
    public static function forPlugin(FilamentPanelPlugin $plugin, bool $serving = false): ?self
    {
        if (! self::filament()) {
            return null;
        }

        $panel = $serving ? Filament::getCurrentPanel() : Filament::getCurrentOrDefaultPanel();

        return $panel instanceof FilamentPanel ? new self($panel, $plugin) : null;
    }

    /**
     * Resolves the AzGuard context for a Packman surface gate call, or null when the panel has no AzGuard binding
     * and must stay under Packman's own surface gate.
     *
     * Handles both Packman v0.1.2 (which prefers PackmanFilamentPlugin even when AzGuardPlugin is the enforced
     * plugin on the same panel) and newer Packman releases that pass AzGuardPlugin or a composite enforced plugin.
     */
    public static function forAzGuardSurface(FilamentPanelPlugin $plugin, bool $serving = false): ?self
    {
        if (! self::filament()) {
            return null;
        }

        $panel = $serving ? Filament::getCurrentPanel() : Filament::getCurrentOrDefaultPanel();

        if (! $panel instanceof FilamentPanel) {
            return null;
        }

        if ($plugin instanceof AzGuardPlugin) {
            return new self($panel, $plugin);
        }

        $azguard = $panel->hasPlugin(AzGuardPlugin::ID) ? $panel->getPlugin(AzGuardPlugin::ID) : null;

        if (! $azguard instanceof AzGuardPlugin) {
            return null;
        }

        $pluginEnforced = $plugin->isEnforced();
        $azguardEnforced = $azguard->isEnforced();

        if (! $pluginEnforced) {
            return new self($panel, $azguard);
        }

        if (! $azguardEnforced) {
            return null;
        }

        $pluginGuard = $plugin->getGuardPanel();

        if ($pluginGuard !== null) {
            try {
                $azguardGuard = $azguard->getGuardPanel();
            } catch (InvalidConfigurationException) {
                $azguardGuard = null;
            }

            if ($azguardGuard !== null && $pluginGuard !== $azguardGuard) {
                throw InvalidConfigurationException::failing(
                    'filament',
                    'The Filament panel "'.$panel->getId().'" has conflicting enforced guard panels: "'.$pluginGuard.'" and "'.$azguardGuard.'".',
                );
            }

            return new self($panel, $plugin);
        }

        $pluginExclude = $plugin->getExclude();
        $azguardExclude = $azguard->getExclude();

        return new self(
            $panel,
            $azguard,
            abilitiesOverride: array_values(array_unique([...$plugin->getAbilities(), ...$azguard->getAbilities()])),
            excludeOverride: [
                'resources' => array_values(array_intersect($pluginExclude['resources'], $azguardExclude['resources'])),
                'pages' => array_values(array_intersect($pluginExclude['pages'], $azguardExclude['pages'])),
                'widgets' => array_values(array_intersect($pluginExclude['widgets'], $azguardExclude['widgets'])),
            ],
        );
    }

    /**
     * The current Filament panel, or the default one outside a Filament request, when it has the plugin; null in an
     * application that has not booted Filament.
     */
    public static function current(): ?self
    {
        return self::filament() ? self::of(Filament::getCurrentOrDefaultPanel()) : null;
    }

    /**
     * The Filament panel that serves the request, when it has the plugin; never the default panel.
     */
    public static function serving(): ?self
    {
        return self::filament() ? self::of(Filament::getCurrentPanel()) : null;
    }

    public static function of(?FilamentPanel $panel): ?self
    {
        if (! $panel instanceof FilamentPanel || ! $panel->hasPlugin(AzGuardPlugin::ID)) {
            return null;
        }
        $plugin = $panel->getPlugin(AzGuardPlugin::ID);

        return $plugin instanceof AzGuardPlugin ? new self($panel, $plugin) : null;
    }

    public function enforced(): bool
    {
        return $this->plugin->isEnforced();
    }

    /**
     * @param  'resources'|'pages'|'widgets'  $surface
     */
    public function excludes(string $surface, string $class): bool
    {
        return in_array($class, ($this->excludeOverride ?? $this->plugin->getExclude())[$surface], true);
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public function before(?object $user, string $ability, array $arguments = []): ?bool
    {
        return self::beforeForAbilities($this->enforced(), $this->abilitiesOverride ?? $this->plugin->getAbilities(), $user, $ability, $arguments);
    }

    /**
     * @param  class-string<FilamentResource>  $resource
     *
     * @throws InvalidConfigurationException
     */
    public function resourceKey(string $resource, string|UnitEnum $action): string
    {
        return $this->keys()->resource($resource, self::ability($action), $resource::getConfiguration($this->panel));
    }

    /**
     * @param  class-string<Page>  $page
     *
     * @throws InvalidConfigurationException
     */
    public function pageKey(string $page): string
    {
        $configuration = $page::getConfiguration($this->panel);

        return $this->keys()->page($page, $configuration === null ? null : ($configuration->getSlug() ?? $configuration->getKey()));
    }

    /**
     * @param  class-string<Widget>  $widget
     *
     * @throws InvalidConfigurationException
     */
    public function widgetKey(string $widget): string
    {
        return $this->keys()->widget($widget);
    }

    public function guardPanel(): string
    {
        return $this->plugin->getGuardPanel()
            ?? throw InvalidConfigurationException::failing('filament', 'The Filament panel "'.$this->panel->getId().'" has no guard panel configured.');
    }

    /**
     * @param  class-string<FilamentResource>  $resource
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the slug of the resource is not a permission segment
     */
    public function authorizeResource(string $resource, string|UnitEnum $action, ?Model $record, Closure $otherwise): Response
    {
        if ($this->excludes('resources', $resource)) {
            return $otherwise();
        }

        try {
            if ($this->enforced() && ! in_array(self::ability($action), ['view', 'view_any'], true)
                && $this->access()->definition()->settings()->reads() !== Reads::Primary) {
                return self::refused('azguard.filament.primary');
            }
        } catch (Throwable $error) {
            Log::warning('AzGuard: Filament authorization failed.', ['exception' => $error::class]);

            return self::refused('gate_error');
        }

        if ($this->enforced() && $record !== null) {
            try {
                if (! is_a($record, $resource::getModel(), true) || $record->getKey() === null) {
                    return self::refused('azguard.filament.resource');
                }
                $query = $record->newQuery();
                $query->getQuery()->useWritePdo();

                if (ClassTraits::has($record, SoftDeletes::class)
                    && in_array(self::ability($action), ['restore', 'force_delete'], true)) {
                    $query->withoutGlobalScope(SoftDeletingScope::class);
                }
                $record = $query->find($record->getKey());

                if (! $record instanceof Model) {
                    return self::refused('azguard.filament.resource');
                }
            } catch (Throwable $error) {
                Log::warning('AzGuard: a Filament record could not be resolved.', ['exception' => $error::class]);

                return self::refused('gate_error');
            }
        }

        return $this->decide($this->resourceKey($resource, $action), $record, $otherwise);
    }

    /**
     * @param  class-string<Page>  $page
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the slug of the page is not a permission segment
     */
    public function authorizePage(string $page, Closure $otherwise): Response
    {
        if ($this->excludes('pages', $page)) {
            return $otherwise();
        }

        return $this->decide($this->pageKey($page), null, $otherwise);
    }

    /**
     * @param  class-string<Widget>  $widget
     * @param  Closure(): Response  $otherwise
     *
     * @throws InvalidConfigurationException when the key of the widget is not a permission segment
     */
    public function authorizeWidget(string $widget, Closure $otherwise): Response
    {
        if ($this->excludes('widgets', $widget)) {
            return $otherwise();
        }

        return $this->decide($this->widgetKey($widget), null, $otherwise);
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<FilamentResource>  $resource
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     *
     * @throws VisibilityNotSupportedException when the guard panel cannot filter this query exactly
     */
    public function scopeVisibleQuery(string $resource, Builder $query): Builder
    {
        if (! $this->enforced() || $this->excludes('resources', $resource)) {
            return $query;
        }
        $key = $this->resourceKey($resource, 'view');
        $access = $this->access();

        if (! $access->catalog()->has($key)) {
            Log::warning('AzGuard: a Filament resource is shown without its view permission.', ['panel' => $this->guardPanel(), 'permission' => $key]);

            return $query->whereKey([]);
        }

        return $access->visibility()->visibleTo($access->definition(), $query, $this->subject($access), $key);
    }

    /**
     * @param  array<mixed>  $arguments
     */
    public static function beforeForPlugin(FilamentPanelPlugin $plugin, ?object $user, string $ability, array $arguments = []): ?bool
    {
        return self::beforeForAbilities($plugin->isEnforced(), $plugin->getAbilities(), $user, $ability, $arguments);
    }

    /**
     * @param  list<string>  $abilities
     * @param  array<mixed>  $arguments
     */
    private static function beforeForAbilities(bool $enforced, array $abilities, ?object $user, string $ability, array $arguments = []): ?bool
    {
        if (! $enforced || ! in_array(self::ability($ability), $abilities, true)) {
            return null;
        }
        $model = $arguments[0] ?? null;
        $model = match (true) {
            $model instanceof Model => $model::class,
            is_string($model) && is_subclass_of($model, Model::class) => $model,
            default => null,
        };
        $gate = app(Gate::class);

        if ($model === null || $gate->has($ability)) {
            return null;
        }
        $policy = $gate->getPolicyFor($model);

        if (! is_object($policy)) {
            return false;
        }

        // A policy that does not define this ability must not fall through to Filament's allow.
        $method = str_contains($ability, '-') ? Str::camel($ability) : $ability;

        // Laravel only calls a policy's before hook when the ability itself is callable. Filament does not invoke
        // that hook either when it falls back here, so a before method alone cannot own a missing ability.
        return method_exists($policy, $method) ? null : false;
    }

    public static function refused(string $code): Response
    {
        return Response::deny(code: $code)->withStatus(403);
    }

    public function access(): PanelAccess
    {
        return AzGuard::panel($this->guardPanel());
    }

    /**
     * The user of the Filament panel as a subject of the guard panel; null when there is none, it holds no roles or the
     * guard panel does not accept it.
     */
    public function subject(PanelAccess $access): ?SubjectRef
    {
        $user = Filament::auth()->user();

        if (! $user instanceof Model || ! $user instanceof AzGuardSubject) {
            return null;
        }
        $subject = SubjectRef::of($user->getMorphClass(), ModelKey::of($user));

        return $access->definition()->accepts($subject) ? $subject : null;
    }

    /**
     * The snake_case ability of an action of Filament: `viewAny` is `view_any`.
     */
    public static function ability(string|UnitEnum $action): string
    {
        $name = match (true) {
            $action instanceof BackedEnum => (string) $action->value,
            $action instanceof UnitEnum => $action->name,
            default => $action,
        };

        return Str::snake($name);
    }

    /**
     * The resource that authorizes the records of a Livewire component: the resource of a resource page, or the resource
     * of a relation manager; null when it is not authorized by AzGuard.
     *
     * @return class-string<FilamentResource>|null
     */
    public static function resourceOf(mixed $component): ?string
    {
        $resource = match (true) {
            $component instanceof RelationManager => self::relationResource($component::class),
            $component instanceof ManageRelatedRecords => $component::getRelatedResource() ?? $component::getResource(),
            $component instanceof ResourcePage => $component::getResource(),
            default => null,
        };

        return $resource !== null && self::authorizes($resource) ? $resource : null;
    }

    /**
     * The resource whose permissions decide a relation manager: its related resource, or `$azguardResource`.
     *
     * @param  class-string<RelationManager>  $relationManager
     * @return class-string<FilamentResource>|null
     */
    public static function relationResource(string $relationManager): ?string
    {
        $resource = $relationManager::getRelatedResource();

        if ($resource === null && property_exists($relationManager, 'azguardResource')) {
            $resource = new ReflectionProperty($relationManager, 'azguardResource')->getValue();
        }

        return is_string($resource) && self::authorizes($resource) ? $resource : null;
    }

    /**
     * The resource and the record whose relation a relation manager or a related-records page changes; null when
     * the component is neither or the owner has no record to decide on.
     *
     * @return array{class-string<FilamentResource>, Model}|null
     */
    public static function ownerOf(mixed $component): ?array
    {
        if ($component instanceof RelationManager) {
            $page = $component->getPageClass();
            $record = $component->getOwnerRecord();
        } elseif ($component instanceof ManageRelatedRecords) {
            $page = $component::class;
            $record = $component->getRecord();
        } else {
            return null;
        }
        $resource = is_a($page, ResourcePage::class, true) ? $page::getResource() : null;

        return is_string($resource) && is_subclass_of($resource, FilamentResource::class) ? [$resource, $record] : null;
    }

    /**
     * The ability of the owner resource that changing the relation of a manager needs: the one the manager declares with
     * `protected static ?string $azguardRelationAbility`, otherwise `update`.
     *
     * @param  class-string  $manager
     *
     * @throws InvalidConfigurationException when the declared ability is not snake_case
     */
    public static function relationAbility(string $manager): string
    {
        return self::declaredRelationAbility($manager) ?? 'update';
    }

    /**
     * @param  class-string  $manager
     *
     * @throws InvalidConfigurationException
     */
    public static function declaredRelationAbility(string $manager): ?string
    {
        if (! property_exists($manager, 'azguardRelationAbility')) {
            return null;
        }
        $ability = new ReflectionProperty($manager, 'azguardRelationAbility')->getValue();

        if ($ability === null) {
            return null;
        }

        if (! is_string($ability) || preg_match('/\A[a-z][a-z0-9_]*\z/', $ability) !== 1) {
            throw InvalidConfigurationException::failing('filament_relation_ability', $manager.' declares the relation ability "'.(is_string($ability) ? $ability : get_debug_type($ability))
                .'", which is not snake_case (lowercase letters, digits and "_").');
        }

        return $ability;
    }

    /**
     * Whether a resource class decides through AzGuard.
     *
     * @phpstan-assert-if-true class-string<FilamentResource> $resource
     */
    public static function authorizes(string $resource): bool
    {
        return is_subclass_of($resource, FilamentResource::class) && ClassTraits::has($resource, AuthorizesResource::class);
    }

    private static function filament(): bool
    {
        return app()->bound('filament');
    }

    /**
     * @param  Closure(): Response  $otherwise
     */
    private function decide(string $key, ?Model $record, Closure $otherwise): Response
    {
        $enforced = $this->enforced();
        $guardPanel = null;

        try {
            $guardPanel = $this->plugin->getGuardPanel();

            if ($guardPanel === null) {
                return $enforced ? self::refused('gate_error') : $otherwise();
            }

            $access = AzGuard::panel($guardPanel);
            $subject = $this->subject($access);

            if ($subject === null) {
                return $enforced ? self::refused('azguard.filament.subject') : $otherwise();
            }

            $request = AccessRequest::for($subject, PermissionKey::of($guardPanel, $key))->on(null, $record);
            $user = Filament::auth()->user();

            return GateBridge::toGateResult($access->decide($user === null ? $request : $request->withSubjectModel($user)));
        } catch (UnknownPermissionException) {
            if (! $enforced) {
                return $otherwise();
            }
            Log::warning('AzGuard: a Filament permission has no definition.', ['panel' => $guardPanel, 'permission' => $key]);

            return self::refused('azguard.filament.definition');
        } catch (Throwable $error) {
            Log::warning('AzGuard: Filament authorization failed.', ['panel' => $guardPanel, 'permission' => $key, 'exception' => $error::class]);

            return self::refused('gate_error');
        }
    }

    private function keys(): FilamentKeys
    {
        return $this->abilitiesOverride === null && $this->excludeOverride === null && $this->plugin instanceof AzGuardPlugin
            ? $this->plugin->keys($this->panel)
            : new FilamentKeys($this->panel, $this->abilitiesOverride ?? $this->plugin->getAbilities(), $this->excludeOverride ?? $this->plugin->getExclude());
    }
}
