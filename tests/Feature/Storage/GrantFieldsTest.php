<?php

declare(strict_types=1);

use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Changes\InvalidChangeFieldsException;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Schema\Field;
use AzGuard\Schema\FieldTarget;
use AzGuard\Storage\Internal\GrantFields;
use AzGuard\Storage\Internal\StorageMutation;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Storage\Models\PermissionGrant;
use AzGuard\Storage\Schema\StorageSchema;
use AzGuard\Tests\Fixtures\Storage\AdminRoleGrant;
use AzGuard\Tests\Fixtures\Storage\Department;
use AzGuard\Tests\Fixtures\Storage\SchemaAssertions;
use AzGuard\Tests\Fixtures\Storage\Weekday;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;

beforeEach(function (): void {
    $this->storage = app(StorageRegistry::class)->get('default');
    app(StorageSchema::class)->drop('default');
    app(StorageSchema::class)->create('default');
    $schema = $this->storage->connection()->getSchemaBuilder();
    $schema->dropIfExists('departments');
    $schema->create('departments', function (Blueprint $table): void {
        $table->id();
    });
    $this->storage->connection()->table('departments')->insert(['id' => 7]);
    $schema->table($this->storage->prefix().'role_grants', function (Blueprint $table): void {
        $table->integer('department_id')->nullable();
    });
});

afterEach(function (): void {
    app(StorageSchema::class)->drop('default');
    $this->storage->connection()->getSchemaBuilder()->dropIfExists('departments');
});

it('validates custom fields writes columns and meta through mutate and restricts decision values', function (): void {
    $fields = GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class, decisionFields: ['weekdays']);
    $row = $fields->toRow($fields->validate(['department_id' => 7, 'weekdays' => [Weekday::Monday, 5]]));
    expect($row)->toBe(['columns' => ['department_id' => 7], 'meta' => ['weekdays' => [1, 5]]]);
    $this->storage->mutate('admin', function (StorageMutation $mutation) use ($row): void {
        $mutation->table('role_grants')->insert(SchemaAssertions::grant() + $row['columns'] + ['meta' => json_encode($row['meta'])]);
        $mutation->touch('admin');
    });
    $model = $this->storage->model('role_grant', AdminRoleGrant::class)->newQuery()->firstOrFail();
    expect($model->department_id)->toBe(7)->and($fields->decisionValues($model))->toBe(['weekdays' => [1, 5]])
        ->and($this->storage->state('admin')->version)->toBe(1);
});

it('returns field errors for unknown missing invalid enum and nonexistent model values', function (array $values, string $error): void {
    $fields = GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class);

    try {
        $fields->validate($values);
        test()->fail('Expected InvalidChangeFieldsException');
    } catch (InvalidChangeFieldsException $exception) {
        expect($exception->code())->toBe('invalid_change_fields')->and($exception->errors())->toHaveKey($error);
    }
})->with([
    'unknown' => [['department_id' => 7, 'floor' => 2], 'floor'],
    'missing required' => [[], 'department_id'],
    'invalid enum' => [['department_id' => 7, 'weekdays' => [9]], 'weekdays.0'],
    'not array' => [['department_id' => 7, 'weekdays' => 1], 'weekdays'],
    'missing model' => [['department_id' => 8], 'department_id'],
]);

it('normalizes scalar enum and date values and applies custom rules', function (): void {
    $fields = GrantFields::for($this->storage, FieldTarget::PermissionGrant, PermissionGrant::class, [
        Field::string('note')->rules(['max:4'])->inMeta(), Field::int('floor')->inMeta(), Field::bool('enabled')->inMeta(),
        Field::date('starts')->inMeta(), Field::enum('day', Weekday::class)->inMeta(),
    ]);
    expect($fields->toRow(['note' => 'yes', 'floor' => '2', 'enabled' => '1', 'starts' => CarbonImmutable::parse('2026-10-01T12:00:00+03:00'), 'day' => Weekday::Friday]))
        ->toBe(['columns' => [], 'meta' => ['note' => 'yes', 'floor' => 2, 'enabled' => true, 'starts' => '2026-10-01T09:00:00+00:00', 'day' => 5]])
        ->and(fn () => $fields->validate(['note' => 'longer']))->toThrow(InvalidChangeFieldsException::class)
        ->and(fn () => $fields->toRow(['unknown' => 1]))->toThrow(InvalidChangeFieldsException::class);
});

it('rejects duplicate model and panel fields and undeclared decision fields', function (): void {
    expect(fn () => GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class, [Field::string('weekdays')->withContribution('plugin:notes')]))
        ->toThrow(DefinitionException::class, 'and plugin:notes')
        ->and(fn () => GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class, decisionFields: ['floor']))->toThrow(DefinitionException::class);
});

it('keeps a list in a column as JSON text and decides on a list only from meta', function (): void {
    $tags = Field::string('tags')->multiple();
    $fields = GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class, [$tags]);

    expect($fields->toRow(['department_id' => 7, 'tags' => ['a', 'b']])['columns'])->toBe(['department_id' => 7, 'tags' => '["a","b"]'])
        ->and($fields->canonical(['columns' => ['tags' => '["a", "b"]'], 'meta' => []])['tags'])->toBe(['a', 'b'])
        ->and(fn () => $fields->canonical(['columns' => ['tags' => '{"a":"b"}'], 'meta' => []]))->toThrow(InvalidSourceContributionException::class)
        ->and(fn () => GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class, [$tags], ['tags']))->toThrow(DefinitionException::class, 'list in a column')
        ->and(GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class, [Field::string('tags')->multiple()->inMeta()], ['tags'])->declared())->not->toBeEmpty();
});

it('parses default models without coupling configuration to storage inheritance', function (): void {
    config()->set('azguard.defaults.models.role_grant', AdminRoleGrant::class);
    expect(AzGuardConfig::fromRepository(config())->defaultModels()['role_grant'])->toBe(AdminRoleGrant::class);
    config()->set('azguard.defaults.models.role_grant', 'MissingModel');
    expect(fn () => AzGuardConfig::fromRepository(config()))->toThrow(InvalidConfigurationException::class);
});

it('validates model grant fields with exact ModelKey matching without driver coercion', function (): void {
    $fields = GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class);
    expect($fields->validate(['department_id' => 7])['department_id'])->toBe(7)
        ->and($fields->validate(['department_id' => '7'])['department_id'])->toBe('7');

    foreach (['7abc', '07', ' 7', 8, 7.0, true, ['7']] as $bad) {
        expect(fn () => $fields->validate(['department_id' => $bad]))->toThrow(InvalidChangeFieldsException::class);
    }

    $optional = GrantFields::for($this->storage, FieldTarget::PermissionGrant, PermissionGrant::class, [
        Field::model('department_id', Department::class)->inMeta(),
    ]);
    expect($optional->validate(['department_id' => null]))->toBe(['department_id' => null]);

    $schema = $this->storage->connection()->getSchemaBuilder();
    $schema->dropIfExists('string_key_tags');
    $schema->create('string_key_tags', function (Blueprint $table): void {
        $table->string('id')->primary();
    });
    $this->storage->connection()->table('string_key_tags')->insert(['id' => 'abc']);

    try {
        $stringModel = new class extends Model
        {
            protected $table = 'string_key_tags';

            protected $keyType = 'string';

            public $incrementing = false;

            public $timestamps = false;
        };
        $stringFields = GrantFields::for($this->storage, FieldTarget::PermissionGrant, PermissionGrant::class, [
            Field::model('tag_id', $stringModel::class)->inMeta(),
        ]);

        expect($stringFields->validate(['tag_id' => 'abc']))->toBe(['tag_id' => 'abc'])
            ->and(fn () => $stringFields->validate(['tag_id' => 'ABC']))->toThrow(InvalidChangeFieldsException::class);
    } finally {
        $schema->dropIfExists('string_key_tags');
    }
});

it('canonicalizes decisionValues consistently with stored', function (): void {
    $fields = GrantFields::for($this->storage, FieldTarget::RoleGrant, AdminRoleGrant::class, [
        Field::int('floor'),
        Field::bool('enabled'),
        Field::date('starts'),
    ], ['department_id', 'floor', 'enabled', 'starts', 'weekdays']);

    $model = $this->storage->model('role_grant', AdminRoleGrant::class);
    $model->setRawAttributes([
        'department_id' => '7',
        'floor' => '42',
        'enabled' => '1',
        'starts' => '2026-10-01 09:00:00',
        'meta' => json_encode(['weekdays' => [1, 5]]),
    ], true);

    $expected = [
        'department_id' => 7,
        'floor' => 42,
        'enabled' => true,
        'starts' => '2026-10-01T09:00:00+00:00',
        'weekdays' => [1, 5],
    ];
    $sorted = $expected;
    ksort($sorted, SORT_STRING);

    expect($fields->decisionValues($model))->toBe($expected)
        ->and($fields->stored($model))->toBe($sorted);
});
