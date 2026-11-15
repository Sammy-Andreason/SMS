<?php

declare(strict_types=1);

use App\Platform\Database\SchemaInspector;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FactPurge;
use Tests\Support\RaceConnection;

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

    // Once published, nothing changes: not the note, and not the status either, since this freeze lists no exit.
    expectViolation(fn () => updateFixtureRow('fixture_frozen_when', $draft, ['note' => 'edited']), 'fixture_frozen_when_freeze');
    expectViolation(fn () => updateFixtureRow('fixture_frozen_when', $draft, ['status' => 'draft']), 'fixture_frozen_when_freeze');
    // Writing the same status again is no move.
    updateFixtureRow('fixture_frozen_when', $draft, ['status' => 'published']);
    expect(fixtureRowOf('fixture_frozen_when', $draft))->toMatchArray(['note' => 'final', 'status' => 'published']);

    // A condition that comes out null (no status) freezes the row: it fails closed.
    $unknown = insertFixtureRow('fixture_frozen_when', ['note' => 'first', 'status' => null]);
    expectViolation(fn () => updateFixtureRow('fixture_frozen_when', $unknown, ['note' => 'edited']), 'fixture_frozen_when_freeze');
});

it('lets a frozen row leave its frozen state only to a listed exit', function (): void {
    $paid = insertFixtureRow('fixture_frozen_exit', ['note' => 'refund', 'status' => 'paid']);

    // The two-statement attack: move the status out of the frozen state, then edit the row it no longer freezes.
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $paid, ['status' => 'approved']), 'fixture_frozen_exit_freeze');
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $paid, ['status' => 'approved', 'note' => 'edited']), 'fixture_frozen_exit_freeze');
    expect(fixtureRowOf('fixture_frozen_exit', $paid))->toMatchArray(['note' => 'refund', 'status' => 'paid']);

    // The listed exit is allowed, and only with the changeable columns: the note stays frozen on the way out.
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $paid, ['status' => 'void', 'note' => 'edited']), 'fixture_frozen_exit_freeze');
    updateFixtureRow('fixture_frozen_exit', $paid, ['status' => 'void']);
    expect(fixtureRowOf('fixture_frozen_exit', $paid)['status'])->toBe('void');

    // Before the freeze applies, the status moves freely.
    $draft = insertFixtureRow('fixture_frozen_exit', ['note' => 'refund', 'status' => 'submitted']);
    updateFixtureRow('fixture_frozen_exit', $draft, ['status' => 'approved', 'note' => 'checked']);
    updateFixtureRow('fixture_frozen_exit', $draft, ['status' => 'paid']);
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $draft, ['status' => 'approved']), 'fixture_frozen_exit_freeze');
});

it('keeps a row at an exit frozen for good: the exit is terminal, not a way out', function (): void {
    $paid = insertFixtureRow('fixture_frozen_exit', ['note' => 'refund', 'status' => 'paid']);

    // The three-statement attack: paid to void (allowed), then edit the voided row, then move it back to paid.
    updateFixtureRow('fixture_frozen_exit', $paid, ['status' => 'void']);
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $paid, ['note' => 'edited']), 'fixture_frozen_exit_freeze');
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $paid, ['status' => 'paid']), 'fixture_frozen_exit_freeze');
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $paid, ['status' => 'submitted']), 'fixture_frozen_exit_freeze');
    // Writing the same exit value again is no change.
    updateFixtureRow('fixture_frozen_exit', $paid, ['status' => 'void']);
    expect(fixtureRowOf('fixture_frozen_exit', $paid))->toMatchArray(['note' => 'refund', 'status' => 'void']);

    // A row inserted at its exit is frozen from the start.
    $void = insertFixtureRow('fixture_frozen_exit', ['note' => 'refund', 'status' => 'void']);
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $void, ['note' => 'edited']), 'fixture_frozen_exit_freeze');
    expectViolation(fn () => updateFixtureRow('fixture_frozen_exit', $void, ['status' => 'paid']), 'fixture_frozen_exit_freeze');
});

it('moves the exit column of a frozen row only to an exit value, never to null', function (): void {
    // Frozen by another column (kind), so the status leaving never leaves the condition: only the exit rule holds it.
    $posted = insertFixtureRow('fixture_frozen_kind', ['note' => 'entry', 'kind' => 'posted', 'status' => 'open']);

    expectViolation(fn () => updateFixtureRow('fixture_frozen_kind', $posted, ['status' => null]), 'fixture_frozen_kind_freeze');
    expectViolation(fn () => updateFixtureRow('fixture_frozen_kind', $posted, ['status' => 'closed']), 'fixture_frozen_kind_freeze');
    updateFixtureRow('fixture_frozen_kind', $posted, ['status' => 'open']);
    updateFixtureRow('fixture_frozen_kind', $posted, ['status' => 'void']);
    expect(fixtureRowOf('fixture_frozen_kind', $posted)['status'])->toBe('void');

    // A row not yet posted moves its status freely, to null too.
    $draft = insertFixtureRow('fixture_frozen_kind', ['note' => 'entry', 'kind' => 'draft', 'status' => 'open']);
    updateFixtureRow('fixture_frozen_kind', $draft, ['status' => null]);
    expect(fixtureRowOf('fixture_frozen_kind', $draft)['status'])->toBeNull();
});

it('checks the freeze after every other trigger, on the row as it will be written', function (): void {
    // AFTER UPDATE, so no BEFORE trigger can change NEW once the freeze has looked at it.
    expect(dbStrings("select tgname || ':' || (tgtype & 2 = 2)::text from pg_trigger where tgrelid = 'fixture_frozen'::regclass and not tgisinternal"))
        ->toBe(['fixture_frozen_freeze:false']);
});

it('lets the owner purge an insert-only table only with the purge setting on', function (): void {
    // sms_app may not, setting or not: it holds no grant.
    expect(fn () => DB::transaction(function (): void {
        FactPurge::on(DB::connection());
        DB::statement('delete from fixture_insert_only');
    }))->toThrow(QueryException::class, 'permission denied');

    // The owner, with the setting on, may delete and truncate; without it, the trigger refuses both.
    $owner = DB::connection('pgsql_owner');
    foreach (['delete from fixture_insert_only', 'truncate fixture_insert_only'] as $sql) {
        $refused = null;
        try {
            $owner->transaction(fn () => $owner->statement($sql));
        } catch (QueryException $e) {
            $refused = $e;
        }
        expect($refused?->getMessage())->toContain('fixture_insert_only_insert_only: rows of fixture_insert_only never change');

        $owner->beginTransaction();
        try {
            FactPurge::on($owner);
            $owner->statement($sql);
            // The setting ends with the transaction (set_config local).
            expect(FactPurge::value($owner))->toBe('on');
        } finally {
            $owner->rollBack();
        }
        expect(FactPurge::value($owner))->toBe('');
    }
});

it('purges the committed facts of a school with ActsInSchool::purgeFacts', function (): void {
    RaceConnection::open();
    try {
        $school = School::factory()->create();
        inSchool($school, fn () => insertFixtureRow('fixture_insert_only', ['note' => 'committed']));
    } finally {
        RaceConnection::close(null, fn () => null);
    }

    ActsInSchool::purgeFacts($school, ['fixture_insert_only']);

    expect(DB::connection('pgsql_owner')->table('schools')->where('id', $school->id)->exists())->toBeFalse();
});

it('builds approvable, insert-only and frozen tables that pass every schema convention', function (): void {
    expect(SchemaInspector::violations(['fixture_vouchers', 'fixture_insert_only', 'fixture_frozen', 'fixture_frozen_when', 'fixture_frozen_exit', 'fixture_frozen_kind']))->toBe([]);
});
