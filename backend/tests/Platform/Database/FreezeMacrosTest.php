<?php

declare(strict_types=1);

use App\Platform\Database\SchemaInspector;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;

/**
 * Inserts a row into $table in the current school and returns its id.
 *
 * @param  array<string, mixed>  $values
 */
function insertFixtureRow(string $table, array $values): string
{
    $id = (string) Str::uuid7();
    DB::table($table)->insert(['id' => $id, 'school_id' => dbSchoolSetting(), 'created_at' => now(), 'updated_at' => now(), ...$values]);

    return $id;
}

/**
 * Updates the row $id of $table with $values, in a savepoint so a refusal leaves the test's transaction usable.
 *
 * @param  array<string, mixed>  $values
 */
function updateFixtureRow(string $table, string $id, array $values): void
{
    DB::transaction(fn () => DB::table($table)->where('id', $id)->update($values));
}

/** @return array<string, mixed> */
function fixtureRowOf(string $table, string $id): array
{
    $row = (array) DB::table($table)->where('id', $id)->first();

    return array_combine(array_map(strval(...), array_keys($row)), $row);
}

beforeEach(function (): void {
    ActsInSchool::as(School::factory()->create());
});

it('an insert-only table refuses update and delete as sms_app', function (): void {
    $id = insertFixtureRow('fixture_insert_only', ['note' => 'kept']);

    foreach (['update fixture_insert_only set note = ?', 'delete from fixture_insert_only where note = ?', 'truncate fixture_insert_only'] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql, str_contains($sql, '?') ? ['kept'] : [])))
            ->toThrow(QueryException::class, 'permission denied');
    }
    expect(fixtureRowOf('fixture_insert_only', $id)['note'])->toBe('kept');

    // The table owner holds every grant, yet the trigger refuses it too (any role). It fires per statement, so
    // it refuses even a statement that matches no row the owner can see.
    $owner = DB::connection('pgsql_owner');
    foreach (['update fixture_insert_only set note = note', 'delete from fixture_insert_only'] as $sql) {
        $thrown = null;
        try {
            $owner->transaction(fn () => $owner->statement($sql));
        } catch (QueryException $e) {
            $thrown = $e;
        }
        expect($thrown?->getMessage())->toContain('fixture_insert_only_insert_only: rows of fixture_insert_only never change');
    }
});

it('a frozen row lets only its settable-once columns change, once, and its changeable columns freely', function (): void {
    $id = insertFixtureRow('fixture_frozen', ['note' => 'paid', 'status' => 'recorded']);

    // A frozen column refuses, at the trigger.
    expectViolation(fn () => updateFixtureRow('fixture_frozen', $id, ['note' => 'changed']), 'fixture_frozen_freeze');
    expectViolation(fn () => updateFixtureRow('fixture_frozen', $id, ['created_at' => now()->subDay()]), 'fixture_frozen_freeze');

    // The changeable column moves freely, back and forth; updated_at may change with it.
    updateFixtureRow('fixture_frozen', $id, ['status' => 'printed', 'updated_at' => now()->addMinute()]);
    updateFixtureRow('fixture_frozen', $id, ['status' => 'recorded']);

    // A settable-once column is set from null once (two together, as a void sets its columns) ...
    updateFixtureRow('fixture_frozen', $id, ['receipt_ref' => 'R-1']);
    updateFixtureRow('fixture_frozen', $id, ['voided_at' => now(), 'status' => 'void']);
    expect(fixtureRowOf('fixture_frozen', $id))->toMatchArray(['note' => 'paid', 'status' => 'void', 'receipt_ref' => 'R-1']);

    // ... and then never changes, nor goes back to null.
    expectViolation(fn () => updateFixtureRow('fixture_frozen', $id, ['receipt_ref' => 'R-2']), 'fixture_frozen_freeze');
    expectViolation(fn () => updateFixtureRow('fixture_frozen', $id, ['voided_at' => null]), 'fixture_frozen_freeze');
    // Writing the same value again is no change.
    updateFixtureRow('fixture_frozen', $id, ['receipt_ref' => 'R-1']);

    // Delete stays revoked.
    expect(fn () => DB::transaction(fn () => DB::table('fixture_frozen')->where('id', $id)->delete()))
        ->toThrow(QueryException::class, 'permission denied');
});

it('a conditional freeze applies only to rows that meet it', function (): void {
    $draft = insertFixtureRow('fixture_frozen_when', ['note' => 'first', 'status' => 'draft']);

    // A draft changes freely, and may be published in the same update as an edit (OLD is still a draft).
    updateFixtureRow('fixture_frozen_when', $draft, ['note' => 'second']);
    updateFixtureRow('fixture_frozen_when', $draft, ['note' => 'final', 'status' => 'published']);

    // Once published, only the changeable status moves.
    expectViolation(fn () => updateFixtureRow('fixture_frozen_when', $draft, ['note' => 'edited']), 'fixture_frozen_when_freeze');
    updateFixtureRow('fixture_frozen_when', $draft, ['status' => 'superseded']);
    expect(fixtureRowOf('fixture_frozen_when', $draft))->toMatchArray(['note' => 'final', 'status' => 'superseded']);

    // Superseded no longer meets the condition, so the row is editable again: the Action owns the transitions.
    updateFixtureRow('fixture_frozen_when', $draft, ['note' => 'after']);
    expect(fixtureRowOf('fixture_frozen_when', $draft)['note'])->toBe('after');

    // A condition that comes out null (no status) freezes the row: it fails closed.
    $unknown = insertFixtureRow('fixture_frozen_when', ['note' => 'first', 'status' => null]);
    expectViolation(fn () => updateFixtureRow('fixture_frozen_when', $unknown, ['note' => 'edited']), 'fixture_frozen_when_freeze');
});

it('builds approvable, insert-only and frozen tables that pass every schema convention', function (): void {
    expect(SchemaInspector::violations(['fixture_vouchers', 'fixture_insert_only', 'fixture_frozen', 'fixture_frozen_when']))->toBe([]);
});
