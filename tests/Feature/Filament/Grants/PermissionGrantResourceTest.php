<?php

declare(strict_types=1);

use AzGuard\Changes\GrantFilter;
use AzGuard\Exceptions\Changes\PermissionNotGrantableException;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\Internal\Actions\ExplainAction;
use AzGuard\Filament\Internal\Editors\GrantEditor;
use AzGuard\Filament\Internal\Editors\TargetSelector;
use AzGuard\Filament\Resources\PermissionGrantResource\Pages\ListPermissionGrants;
use AzGuard\Filament\Resources\RoleGrantResource\Pages\ListRoleGrants;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Decision;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Decision\Explanation;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Tests\Fixtures\Filament\GrantWorld;
use AzGuard\Tests\Fixtures\Filament\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Infolists\Components\TextEntry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
 * The permission grant editor offers only the permissions decided by grants, refuses a policy-only permission in a
 * forged payload through the writer, and «Why?» shows what `explain()` of the target panel answers.
 */

beforeEach(function (): void {
    GrantWorld::prepare();
    $this->bootFilament();
    GrantWorld::seed();
});

it('offers the permissions decided by grants and never one a policy decides', function (): void {
    GrantWorld::editor();
    $editor = GrantEditor::of(TargetSelector::current()->access('seller'), 'permission');

    expect($editor->grantable())->toHaveKey('entry.enter')
        ->not->toHaveKey('archived-orders.view')
        ->not->toHaveKey('archived-orders.view_any')
        ->and($editor->permissions())->toHaveKeys(['entry.enter', 'archived-orders.view']);
});

it('grants a permission to a subject as the user who edits and lists it', function (): void {
    GrantWorld::editor();

    $component = Livewire::test(ListPermissionGrants::class)
        ->filterTable('grants', ['panel' => 'seller'])
        ->callAction(TestAction::make('create')->table(), ['panel' => 'seller', 'subject' => 'user:2', 'key' => 'entry.enter', 'context_type' => '-'])
        ->assertHasNoActionErrors()
        ->assertNotified('Saved');
    $rows = array_values(array_filter($component->instance()->getTableRecords()->all(), fn (array $row): bool => $row['id'] !== "\0next"));

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['subject' => 'user:2', 'key' => 'entry.enter', 'granted_by' => 'Member'])
        ->and(AzGuard::panel('seller')->for(User::query()->findOrFail(2))->hasPermission('entry.enter'))->toBeTrue();
});

it('refuses a policy-only permission in a forged payload: the form does not offer it and the writer refuses it', function (): void {
    $user = GrantWorld::editor();
    $rows = [DB::table('azg_permission_grants')->count(), DB::table('azg_panel_state')->where('panel', 'seller')->value('version')];

    Livewire::test(ListPermissionGrants::class)
        ->callAction(TestAction::make('create')->table(), ['panel' => 'seller', 'subject' => 'user:2', 'key' => 'archived-orders.view', 'context_type' => '-'])
        ->assertHasActionErrors(['key']);

    $editor = GrantEditor::of(TargetSelector::current()->access('seller'), 'permission');

    expect(fn () => $editor->grant(['subject' => 'user:2', 'key' => 'archived-orders.view'], $user))->toThrow(PermissionNotGrantableException::class)
        ->and([DB::table('azg_permission_grants')->count(), DB::table('azg_panel_state')->where('panel', 'seller')->value('version')])->toBe($rows);
});

it('answers «Why?» with what explain() of the target panel says', function (): void {
    GrantWorld::editor();
    $receiver = User::query()->findOrFail(2);
    AzGuard::panel('seller')->for($receiver)->grantPermission('entry.enter');
    $request = static fn (string $permission): AccessRequest => AccessRequest::for(SubjectRef::of('user', 2), PermissionKey::of('seller', $permission))
        ->inTenant(TenantRef::global())->traced();
    $expected = AzGuard::panel('seller')->inTenant(TenantRef::global())->explain($request('entry.enter'))->toArray()['decision'];

    $component = Livewire::test(ListPermissionGrants::class)
        ->filterTable('grants', ['panel' => 'seller'])
        ->callAction(TestAction::make('why')->table(), ['subject' => 'user:2', 'permission' => 'entry.enter', 'context_type' => '-'])
        ->assertHasNoActionErrors()
        ->assertActionMounted('explanation');
    $page = $component->instance();
    $entries = collect($page->getSchema((string) $page->getMountedActionSchemaName())?->getFlatComponents() ?? [])
        ->filter(fn ($entry): bool => $entry instanceof TextEntry)
        ->mapWithKeys(fn (TextEntry $entry): array => [$entry->getName() => $entry->getState()]);

    expect($component->get('explanation.decision'))->toBe($expected)
        ->and($entries->all())->toMatchArray([
            'question' => 'Outsider · entry.enter · whole tenant', 'decision' => 'allow', 'reason' => $expected['reason'],
        ])
        ->and($entries['steps'])->not->toBeEmpty()
        ->and(implode("\n", $entries['steps']))->toContain('contribution');

    $denied = AzGuard::panel('seller')->inTenant(TenantRef::global())->explain($request('archived-orders.view'))->toArray()['decision'];

    $component = Livewire::test(ListPermissionGrants::class)
        ->filterTable('grants', ['panel' => 'seller'])
        ->callAction(TestAction::make('why')->table(), ['subject' => 'user:2', 'permission' => 'archived-orders.view', 'context_type' => '-']);

    expect($component->get('explanation.decision'))->toBe($denied)
        ->and($denied['effect'])->not->toBe('allow');
});

it('asks «Why?» from a row with its subject, and shows a role given by no stored grant only there', function (): void {
    GrantWorld::editor();
    $id = GrantWorld::memberGrant(1);

    $component = Livewire::test(ListRoleGrants::class)
        ->mountAction(TestAction::make('why_grant')->table($id))
        ->assertSchemaStateSet(['subject' => 'user:1', 'permission' => null, 'context_type' => '-'], 'mountedActionSchema0')
        ->fillForm(['permission' => 'entry.enter'])
        ->callMountedAction()
        ->assertActionMounted('explanation');

    expect($component->get('explanation.decision.effect'))->toBe('allow');
});

it('refuses «Why?» for a subject or a permission that the target panel does not know', function (): void {
    GrantWorld::editor();
    $editor = GrantEditor::of(TargetSelector::current()->access('seller'), 'permission');

    expect(fn () => $editor->explain('user:999', 'entry.enter', null, null))->toThrow(ValidationException::class)
        ->and(fn () => $editor->explain('user:2', 'orders.view', null, null))->toThrow(ValidationException::class)
        ->and(fn () => $editor->explain('user:2', 'entry.enter', 'team', '7'))->toThrow(ValidationException::class);
});

it('reads the label of a subject once for a page of grants, and again for the next page', function (): void {
    $user = GrantWorld::editor();
    $access = TargetSelector::current()->access('admin');
    $keys = [];
    foreach ($access->schema()->permissions() as $permission) {
        if ($permission->grantable()) {
            $keys[] = $permission->key->local();
        }
    }
    expect(count($keys))->toBeGreaterThanOrEqual(25);
    $access->for($user)->grantPermission(array_slice($keys, 0, 25));
    $editor = GrantEditor::of($access, 'permission');
    $filter = new GrantFilter(kind: 'permission', subject: SubjectRef::of('user', 1), limit: 25);
    $page = $editor->page($filter);
    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        if (preg_match('/from\s+["`]users["`]/i', $query->sql) === 1) {
            $queries[] = $query->sql;
        }
    });

    foreach ($page->items as $record) {
        $editor->row($record);
    }
    expect($page->items)->toHaveCount(25)->and($queries)->toHaveCount(1);

    $editor->row($page->items[0]);
    expect($queries)->toHaveCount(1);

    $editor->row($editor->page($filter)->items[0]);
    expect($queries)->toHaveCount(2);
});

it('omits raw exception messages from error steps in ExplainAction::describe and shows only the exception basename', function (): void {
    $scope = AccessScope::in(TenantRef::global());
    $state = CodeStateToken::of('admin', 'build-1', 'fp');
    $decision = Decision::failed(DecisionReason::SourceError, $state, $scope, 'database');
    $explanation = new Explanation(
        $decision,
        [
            [
                'stage' => 'sources',
                'component' => 'AzGuard\\Sources\\Database\\DatabaseSource',
                'outcome' => 'error',
                'result' => 'source_error',
                'detail' => [
                    'exception' => QueryException::class,
                    'message' => 'SQLSTATE[42P01]: Undefined table: SELECT * FROM secret_internal_table WHERE tenant_id = 42',
                ],
                'exception' => QueryException::class,
            ],
            [
                'stage' => 'policy',
                'component' => 'App\\Policies\\OrderPolicy',
                'outcome' => 'deny',
                'result' => 'deny',
                'detail' => ['message' => 'Order is archived'],
                'exception' => null,
            ],
        ],
        new DateTimeImmutable('2026-10-06T12:00:00Z'),
        SubjectRef::of('user', 1),
    );

    $described = ExplainAction::describe($explanation, 'user:1 · orders.view');

    expect($described['steps'])->toHaveCount(2)
        ->and($described['steps'][0])->toContain('exception=QueryException')
        ->not->toContain('SQLSTATE', 'secret_internal_table', 'Illuminate\\Database\\QueryException', 'message=')
        ->and($described['steps'][1])->toContain('message=Order is archived');
});
