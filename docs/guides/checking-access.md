# Checking access

All of these reach the same [decision pipeline](/concepts/decisions). Pick the one that fits the call site.

## On the model

```php
$user->hasPermission(PostPermission::Update, $post);   // resource or scope as the second argument
$user->hasAnyPermission([PostPermission::Update, PostPermission::Delete], $post);
$user->hasAllPermissions([PostPermission::View, PostPermission::Update]);

$user->hasRole('editor');                              // a key, a role class, or an array (any of them)
$user->hasAnyRole(['editor', 'author']);              // a key the panel does not define throws UnknownRoleException
$user->hasAllRoles(['editor', 'author']);
$user->isSuperAdmin();

$user->permissionNames();   // Collection of granted names, for example 'admin.posts.view'
$user->roleNames();         // Collection of role keys
```

- **The panel.** Every method takes `guard:` (a panel id) as its last argument. `$user->guard('admin')`
  returns a `SubjectAccess` bound to one panel. It has the same methods plus `decide()`, `abilities()`,
  `roleGrants()` and `permissionGrants()`.
- **The second argument (`on:`)** is a resource model, which is passed to policies and resolved to its scope.
  It can also be an assignment scope (a model or `AssignmentScopeRef`). See
  [Tenants and scopes](/guides/tenants-and-scopes). A scope **model** such as `$team` also reaches the policy
  as `$resource`. A policy that expects a `Post` should check the type (`$resource instanceof Post`). Pass
  `AssignmentScopeRef::of('team', $id)` when you mean the scope only.
- **Introspection, not authorization.** `permissionNames()` and `permissionSet()` list the grants the subject
  holds. They do not run policies or restrictions, so `hasPermission()` stays the answer to "may they?".

## Facade

```php
use AzGuard\Facades\AzGuard;

AzGuard::check($user, PostPermission::Update, $post);       // bool
AzGuard::authorize($user, PostPermission::Update, $post);   // throws AuthorizationException on deny
AzGuard::panel('admin')->for($user)->decide(PostPermission::Update, $post); // Decision
```

`$subject` may be a model, an `Authenticatable` or a `SubjectRef::of('user', 1)`.
`AzGuard::authorize()` throws an `AuthorizationException` for a denied decision, which Laravel normally renders
as HTTP 403.

To load the model of a reference id that came from a request or a form, use `AzGuard\Support\ModelKey`. It finds
only the row whose key is the id as written, as AzGuard does, where a plain `whereKey()` lets the database match
`01` to row 1 and lets PostgreSQL fail on `a/b`:

```php
use AzGuard\Support\ModelKey;

$user = ModelKey::find(User::query(), $ref->id()); // null for '01', 'a/b' or a missing row
```

### 503 and 500 for failed decisions (opt-in)

Use `DecisionResponder::authorize()` to map a decision to HTTP 403 for an ordinary denial, 503 (with `Retry-After`)
for a transient failure, or 500 for a host-code contract violation.

```php
use AzGuard\Laravel\Http\DecisionResponder;

DecisionResponder::authorize(AzGuard::panel('admin')->for($user)->decide(PostPermission::Update, $post));
```

See [Consistency](../advanced/consistency.md#failures) for the failure kinds and HTTP behavior of each entry point.

### Many subjects at once

`decideMany()` answers a list of requests. Participating database assignment reads share one snapshot per physical
PDO connection and transaction initializer context (`contextIdentity()`). Separate connections, distinct transaction
initializer contexts on a shared PDO, and separate calls use separate snapshots. Policies and hooks run outside
the assignment snapshot.

```php
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;

$decisions = AzGuard::panel('admin')->decideMany(array_map(
    static fn (int $id): AccessRequest => AccessRequest::for(SubjectRef::of('user', $id), PermissionKey::of('admin', 'posts.update')),
    $userIds,
));

$decisions->failures(); // the decisions that could not be computed
```

One call takes at most `decision_sets.max_subjects` distinct subjects (500 by default). See
[DecisionSet consistency](../advanced/consistency.md#decisionset) for snapshot exceptions and how to split larger sets.

## Laravel Gate

AzGuard registers a `Gate::before` callback, so `can()`, `@can`, `Gate::allows()`, `$this->authorize()` and
`authorize` in form requests all see panel permissions:

```php
$user->can('admin.posts.update', $post);   // prefixed name
$user->can('admin:posts.update', $post);   // full name
$user->can('update', $post);               // a word plus a model of #[Resource(model:)]
$user->can('viewAny', Post::class);        // a word plus a model class
Gate::inspect('admin.posts.delete', $post)->message();
```

```blade
@can('update', $post)
    <a href="{{ route('posts.edit', $post) }}">Edit</a>
@endcan
```

The rules:

- **Owned abilities.** A name of a registered panel, or a word that matches exactly one `#[Resource(model:)]`
  permission, belongs to AzGuard. Its answer is final: a denied permission is
  not rescued by a Laravel policy.
- **Denial status.** Gate authorization uses 403 by default and preserves a status returned by the policy, such
  as 404 from `Response::denyAsNotFound()`.
- **Foreign abilities.** Any other ability returns `null` from AzGuard. Laravel continues with your own
  `Gate::define()` and policies as usual.
- **Callbacks registered earlier.** A `Gate::before` registered before AzGuard that returns `true` wins.
  Register such callbacks with care.
- **Turning the bridge off.** Set `azguard.gate.enabled = false`. The facade and the middleware keep working.

## Routes

```php
Route::middleware(['auth', 'azguard.panel:admin'])->prefix('admin')->group(function () {
    Route::get('/posts', [PostController::class, 'index'])->middleware('azguard.can:posts.view_any');
    Route::put('/posts/{post}', [PostController::class, 'update'])->middleware('azguard.can:posts.update,post');
});
```

### `azguard.panel:{id}`

This middleware enters the panel for the rest of the request:

- It runs the panel's `middleware([...])` that the route does not already run.
- It makes the panel current, so short names such as `posts.view` resolve in it, and sets the tenant and
  scope chosen by the panel's resolvers.
- It **admits** only accepted subjects that hold at least one role of the panel. The role can be stored,
  automatic, from a relation, or super admin. Direct permissions alone do not admit. If the panel has an
  `entry($permission)`, that permission is required as well.
- A guest gets the normal authentication response. A denied user gets the panel's `onDenied()` response, or
  403 by default.
- Queued jobs dispatched meanwhile carry the panel id as a hint.

### `azguard.can:{permission}[,{parameter}]`

This middleware checks one permission. The optional second argument names the route parameter that holds the
resource or scope. A guest is denied. The middleware throws an `AuthorizationException` with HTTP status 403
by default. A matching `#[CheckPermission]` can set the status and message.

### Controller attributes

```php
use AzGuard\Attributes\CheckPermission;
use AzGuard\Attributes\SkipPermissionCheck;

#[CheckPermission(PostPermission::ViewAny, only: ['index'])]
final class PostController
{
    public function index() { /* ... */ }

    #[CheckPermission(PostPermission::Update, on: 'post', message: 'You cannot edit this post.')]
    public function update(Post $post) { /* ... */ }

    #[SkipPermissionCheck]
    public function preview() { /* ... */ }
}
```

`#[CheckPermission]` adds `azguard.can`. Laravel 13 applies it as controller middleware. On 13.0–13.4 a parent
controller can still leave the attribute unread, and `azguard.panel` applies it in that case. With `->requireRouteChecks()` on the panel, an action with neither attribute throws
`MissingPermissionCheckException` in `local` and `testing` and answers 403 elsewhere.

Laravel's explicit `withoutMiddleware()` exclusions also apply to these attributes. Without strict mode, removing a
check deliberately leaves that route unchecked. Enable `requireRouteChecks()` when every panel action must retain a
check; use `#[SkipPermissionCheck]` for an intentional exception to that rule.

## Frontend abilities

```php
$user->guard('admin')->abilities([PostPermission::View, PostPermission::Delete], $post);
// ['admin.posts.view' => true, 'admin.posts.delete' => false]
```

`azguard:make:permission ... --abilities` generates a typed DTO per group:

```php
PostAbilities::for($user->guard('admin'), $post);
// PostAbilities { viewAny: false, view: true, create: false, update: true, delete: false }
```

Share it with Inertia or return it from an API resource. Every flag is a full decision, policies included.

## Filtering lists

Checking records one by one does not scale to lists or pagination. Ask for the query of visible records
instead. The result is the same as `hasPermission()` for each row, compiled to SQL:

```php
$admin = AzGuard::panel('admin');

$posts = $admin->visibility()
    ->visibleTo($admin->definition(), Post::query(), $user, PostPermission::View)
    ->latest()
    ->paginate();
```

This is a fixed number of queries (4 in the example app), whatever the number of rows. The panel must be able
to express **every** rule that decides the permission in SQL. Otherwise the call throws
`VisibilityNotSupportedException` with the reason, instead of returning a wrong list:

| Rule | Needs |
|---|---|
| Assignment scopes | The model implements `ProvidesAssignmentScope` with the `ContextAware` trait. `resourceScopes()` resolvers cannot filter queries |
| Policies deciding the permission | `FiltersAccessQueries` on the policy ([example](/guides/filament#_4-lists-need-query-capable-rules)) |
| Restrictions | `FiltersAccessQueries` on the restriction |
| Before hooks | An invokable class with `FiltersAccessQueries`; a closure cannot be compiled |
| Custom sources | `FiltersQueries` on the source (`DatabaseSource` and `RelationSource` have it) |
| `GrantedAutomatically` roles | `SelectsAutomaticRoleScopes` with the complete list of matching scopes for the query |

In `exactAutomaticScopes()`, return `[]` when no scopes match and `null` when exact selection is unavailable. See
[Custom source capabilities](custom-sources.md#conditional-visibility-is-checked-at-runtime).

`azguard:make:permission --policy` generates a method for every case, and a method that only returns `true` still
decides its permission. Remove such methods, for example `view` and `viewAny`, before you filter lists by those
permissions.

Filament resources with `AuthorizesResource` use this query automatically.

## Queues and the console

- **Panel.** A queued job does not inherit the request's tenant or scope. Pass them explicitly and use
  `$user->inTenant($tenant)` or `on:`. The panel id travels as a hint only.
- **Actor.** In the console, changes have the system actor unless you wrap them in `AzGuard::actingAs()`.
