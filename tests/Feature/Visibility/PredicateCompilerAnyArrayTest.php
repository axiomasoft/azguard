<?php

declare(strict_types=1);

use AzGuard\Authorization\Internal\Query\PredicateCompiler;
use AzGuard\Kernel\Decision\AccessPredicate as P;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PgArrayItem extends Model
{
    protected $table = 'pg_array_items';

    public $timestamps = false;

    protected $guarded = [];
}

it('preserves SQLite whereIn and empty-array 1 = 0 semantics', function (): void {
    Schema::create('pg_array_items', static function (Blueprint $table): void {
        $table->bigInteger('id')->primary();
        $table->string('item_uuid')->nullable();
        $table->string('tag')->nullable();
    });

    PgArrayItem::query()->insert([
        ['id' => 1, 'item_uuid' => '00000000-0000-4000-8000-000000000001', 'tag' => 'alpha'],
        ['id' => 2, 'item_uuid' => null, 'tag' => null],
    ]);

    $compiler = new PredicateCompiler;

    expect($compiler->constrain(PgArrayItem::query(), P::in('item_uuid', []))->pluck('id')->all())->toBe([])
        ->and($compiler->constrain(PgArrayItem::query(), P::not(P::in('item_uuid', [])))->orderBy('id')->pluck('id')->all())->toBe([1, 2])
        ->and($compiler->constrain(PgArrayItem::query(), P::in('item_uuid', [null]))->pluck('id')->all())->toBe([2])
        ->and($compiler->constrain(PgArrayItem::query(), P::not(P::in('tag', ['alpha'])))->pluck('id')->all())->toBe([2])
        ->and($compiler->constrain(PgArrayItem::query(), P::not(P::in('tag', ['alpha', null])))->pluck('id')->all())->toBe([]);
});

it('compiles 1500 UUID IN predicates as single-bind = ANY(?::uuid[]) on PG 19 and handles bigint, text, varchar-uuid, NULL, and empty arrays', function (): void {
    expect(DB::connection()->getDriverName())->toBe('pgsql');

    Schema::dropIfExists('pg_array_items');
    DB::statement('CREATE TABLE pg_array_items (id bigint primary key, item_uuid uuid null, uuid_text varchar(64) null, tag text null)');

    try {
        $uuids = [];
        $rows = [];
        for ($i = 1; $i <= 1500; $i++) {
            $uuid = sprintf('00000000-0000-4000-8000-%012x', $i);
            $uuids[] = $uuid;
            $rows[] = [
                'id' => $i,
                'item_uuid' => $uuid,
                'uuid_text' => $uuid,
                'tag' => match ($i) {
                    1 => '',
                    2 => 'NULL',
                    3 => 'null',
                    4 => 'a,b"{}\c',
                    5 => "'; DROP TABLE pg_array_items; --",
                    default => 'tag-'.$i,
                },
            ];
        }
        $rows[] = ['id' => 1501, 'item_uuid' => null, 'uuid_text' => null, 'tag' => null];
        $rows[] = ['id' => 1502, 'item_uuid' => '00000000-0000-4000-8000-000000009999', 'uuid_text' => '00000000-0000-4000-8000-000000009999', 'tag' => 'outside'];

        foreach (array_chunk($rows, 300) as $chunk) {
            DB::table('pg_array_items')->insert($chunk);
        }

        $compiler = new PredicateCompiler;

        // 1500 UUIDs => 1 binding using = ANY(?::uuid[]), valid EXPLAIN plan, and exact results.
        $uuidQuery = $compiler->constrain(PgArrayItem::query(), P::in('item_uuid', $uuids));
        expect($uuidQuery->toSql())->toContain('= ANY(?::uuid[])')
            ->and($uuidQuery->getBindings())->toHaveCount(1)
            ->and($uuidQuery->count())->toBe(1500);

        $explain = DB::select('EXPLAIN '.$uuidQuery->toSql(), $uuidQuery->getBindings());
        expect($explain)->not->toBeEmpty();

        // varchar column storing UUID strings must emit = ANY(?::text[]) to avoid varchar = uuid operator mismatch.
        $varcharQuery = $compiler->constrain(PgArrayItem::query(), P::in('uuid_text', [$uuids[0], $uuids[9]]));
        expect($varcharQuery->toSql())->toContain('= ANY(?::text[])')
            ->and($varcharQuery->orderBy('id')->pluck('id')->all())->toBe([1, 10]);

        // bigint[] parameter compilation.
        $intQuery = $compiler->constrain(PgArrayItem::query(), P::in('id', [1, 500, 1500]));
        expect($intQuery->toSql())->toContain('= ANY(?::bigint[])')
            ->and($intQuery->getBindings())->toHaveCount(1)
            ->and($intQuery->orderBy('id')->pluck('id')->all())->toBe([1, 500, 1500]);

        // text[] special edge cases: empty string, 'NULL', 'null', quotes/backslashes/braces/commas, SQL-injection payload.
        $specialTags = ['', 'NULL', 'null', 'a,b"{}\c', "'; DROP TABLE pg_array_items; --"];
        $textQuery = $compiler->constrain(PgArrayItem::query(), P::in('tag', $specialTags));
        expect($textQuery->toSql())->toContain('= ANY(?::text[])')
            ->and($textQuery->getBindings())->toHaveCount(1)
            ->and($textQuery->orderBy('id')->pluck('id')->all())->toBe([1, 2, 3, 4, 5]);

        // Nullable list and two-valued NOT semantics preserve or exclude NULL rows properly.
        $withNull = $compiler->constrain(PgArrayItem::query(), P::in('item_uuid', [$uuids[0], null]));
        expect($withNull->orderBy('id')->pluck('id')->all())->toBe([1, 1501]);

        $notWithoutNull = $compiler->constrain(PgArrayItem::query(), P::not(P::in('item_uuid', $uuids)));
        expect($notWithoutNull->orderBy('id')->pluck('id')->all())->toBe([1501, 1502]);

        $notWithNull = $compiler->constrain(PgArrayItem::query(), P::not(P::in('item_uuid', [...$uuids, null])));
        expect($notWithNull->orderBy('id')->pluck('id')->all())->toBe([1502]);

        // Empty array => 1 = 0 fail-closed, NOT([]) => all rows including NULL.
        expect($compiler->constrain(PgArrayItem::query(), P::in('item_uuid', []))->count())->toBe(0)
            ->and($compiler->constrain(PgArrayItem::query(), P::not(P::in('item_uuid', [])))->count())->toBe(1502);
    } finally {
        Schema::dropIfExists('pg_array_items');
    }
})->group('pg');

it('selects PG ANY only for compatible column and element types and retains whereIn for dates, 64-bit string bounds, and mismatched types', function (): void {
    expect(DB::connection()->getDriverName())->toBe('pgsql');

    Schema::dropIfExists('pg_array_compat');
    DB::statement('CREATE TABLE pg_array_compat (id bigint primary key, published_on date null, tag varchar(64) null, code char(8) null, payload jsonb null)');

    try {
        DB::table('pg_array_compat')->insert([
            ['id' => 1, 'published_on' => '2026-01-15', 'tag' => '1', 'code' => 'A', 'payload' => '"00000000-0000-4000-8000-000000000001"'],
            ['id' => 9223372036854775807, 'published_on' => '2026-02-20', 'tag' => '2', 'code' => 'B', 'payload' => '"other"'],
        ]);

        $model = new class extends Model
        {
            protected $table = 'pg_array_compat';

            public $timestamps = false;

            protected $guarded = [];
        };

        $compiler = new PredicateCompiler;

        // Date column with ISO date strings retains whereIn instead of emitting invalid text[] comparison.
        $dateQuery = $compiler->constrain($model->newQuery(), P::in('published_on', ['2026-01-15']));
        expect($dateQuery->toSql())->not->toContain('ANY(?::text[])')
            ->and($dateQuery->pluck('id')->all())->toBe([1]);

        $padded = P::in('code', ['A ', 'C']);
        $fixedWidth = $compiler->constrain($model->newQuery(), $padded);
        expect($fixedWidth->toSql())->toContain('in (?, ?)')
            ->and($fixedWidth->pluck('id')->all())->toBe([1])
            ->and($compiler->constrain($model->newQuery(), P::not($padded))->pluck('id')->all())->toBe([9223372036854775807]);

        // Bigint column with valid signed 64-bit max string uses = ANY(?::bigint[]).
        $maxIntQuery = $compiler->constrain($model->newQuery(), P::in('id', ['9223372036854775807']));
        expect($maxIntQuery->toSql())->toContain('= ANY(?::bigint[])')
            ->and($maxIntQuery->pluck('id')->all())->toBe([9223372036854775807]);

        // Overflow integer string (> 64-bit signed max) falls back cleanly instead of emitting text[].
        $overflowSql = $compiler->constrain($model->newQuery(), P::in('id', ['9223372036854775808']))->toSql();
        expect($overflowSql)->not->toContain('ANY(?::text[])')
            ->and($overflowSql)->not->toContain('ANY(?::bigint[])');

        // Text/varchar column with integer elements retains whereIn instead of emitting bigint[].
        $intOnVarcharSql = $compiler->constrain($model->newQuery(), P::in('tag', [1, 2]))->toSql();
        expect($intOnVarcharSql)->not->toContain('ANY(?::bigint[])');

        // Non-UUID jsonb column with UUID string retains whereIn instead of emitting uuid[].
        $uuidOnJsonbSql = $compiler->constrain($model->newQuery(), P::in('payload', ['00000000-0000-4000-8000-000000000001']))->toSql();
        expect($uuidOnJsonbSql)->not->toContain('ANY(?::uuid[])');
    } finally {
        Schema::dropIfExists('pg_array_compat');
    }
})->group('pg');
