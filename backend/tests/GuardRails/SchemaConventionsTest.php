<?php

declare(strict_types=1);

use App\Platform\Database\SchemaInspector;

/**
 * @param  list<string>  $tables
 */
function schemaProblems(array $tables): string
{
    return implode("\n", array_merge(...array_values(SchemaInspector::violations($tables))));
}

it('finds no convention violations in real tables', function (): void {
    expect(SchemaInspector::violations())->toBe([]);
});

it('actually inspects the real tables', function (): void {
    // Guards against a green result that came from an empty table list.
    expect(SchemaInspector::tableNames())->toContain('schools', 'users', 'migrations');
});

it('passes the well-formed fixture tables', function (): void {
    expect(SchemaInspector::violations(['fixture_children']))->toBe([]);
    // fixture_parents carries a definer_lookup policy for the definer-function tests; that is the only finding.
    expect(schemaProblems(['fixture_parents']))->toBe('check 1: definer_lookup policy on a table outside DefinerFunctions::LOOKUP_TABLES');
});

it('reports a tenant table without forced RLS', function (): void {
    expect(schemaProblems(['fixture_bad_no_rls']))
        ->toContain('row level security is not enabled')
        ->toContain('row level security is not forced')
        ->toContain('missing the tenant_isolation policy');
});

it('reports a naive timestamp, a float column and a non-composite tenant FK', function (): void {
    expect(schemaProblems(['fixture_bad_naive_ts']))->toContain('check 3: column [seen_at]');
    expect(schemaProblems(['fixture_bad_float']))
        ->toContain('check 4: column [ratio]')
        ->toContain('check 4: money column [fee_amount]');
    expect(schemaProblems(['fixture_bad_simple_fk']))->toContain('check 2:');
});

it('fails a bare amount column that is not bigint', function (): void {
    // The design names its money columns `amount` and `unit_amount` (N8): both spellings must be bigint.
    expect(schemaProblems(['fixture_bad_amount']))->toContain('check 4: money column [amount] is integer; it must be bigint');
    expect(schemaProblems(['fixture_bad_amount']))->not->toContain('money column [ok_amount] is');
    expect(SchemaInspector::violations(['fixture_money']))->toBe([]);
});

it('fails a money column without its sign check', function (): void {
    expect(SchemaInspector::violations(['fixture_bad_amount'])['fixture_bad_amount'] ?? [])->toContain(
        'check 4: money column [amount] has no fixture_bad_amount_amount_sign CHECK (amount >= 0 or > 0)',
        'check 4: money column [ok_amount] has no fixture_bad_amount_ok_amount_sign CHECK (ok_amount >= 0 or > 0)',
    );
});

it('reports an index that does not lead with school_id', function (): void {
    expect(schemaProblems(['fixture_bad_index']))->toContain('check 5:');
});

it('lets an index lead with a foreign key into a global table, and nothing else', function (): void {
    expect(schemaProblems(['school_logins']))->toBe('');
    expect(schemaProblems(['fixture_global_fk_index']))->toBe('');
    // A uuid with no foreign key, and a column of a composite FK into a tenant table, still must lead with school_id.
    expect(schemaProblems(['fixture_bad_user_index']))->toContain('check 5: index [fixture_bad_user_index_user_id_index]');
    expect(schemaProblems(['fixture_bad_tenant_fk_index']))->toContain('check 5: index [fixture_bad_tenant_fk_index_parent_id_index]');
});

it('reports a foreign key without an index', function (): void {
    expect(schemaProblems(['fixture_bad_unindexed_fk']))->toContain('check 6:');
    expect(schemaProblems(['fixture_bad_simple_fk']))->toContain('check 6:');
});

it('reports an enum CHECK that no longer matches its PHP enum', function (): void {
    expect(schemaProblems(['fixture_bad_enum']))->toContain('check 7:')->toContain('archived');
    expect(schemaProblems(['fixture_parents']))->not->toContain('check 7');
});

it('reports a foreign key into a log table', function (): void {
    $problems = schemaProblems(['fixture_bad_log_fk']);

    expect(substr_count($problems, 'check 8:'))->toBe(3);
    expect($problems)->toContain('fixture_audit_events', 'fixture_notifications', 'fixture_attendance_mark_events');
});

it('reports a tenant table sms_app cannot insert into', function (): void {
    expect(schemaProblems(['fixture_bad_grants']))->toContain('check 9: sms_app lacks INSERT');
});

it('reports a table without a uuid id', function (): void {
    expect(schemaProblems(['fixture_bad_int_id']))->toContain('check 10:');
});

it('reports a misplaced, an ill-formed and an unknown policy', function (): void {
    expect(schemaProblems(['fixture_bad_lookup_place']))->toContain('outside DefinerFunctions::LOOKUP_TABLES');
    expect(schemaProblems(['fixture_bad_lookup_place']))->not->toContain('must be PERMISSIVE FOR SELECT');
    expect(schemaProblems(['fixture_bad_lookup_form']))->toContain('must be PERMISSIVE FOR SELECT TO sms_definer USING (true)');
    expect(schemaProblems(['fixture_bad_policy']))->toContain('unexpected policy [open_read]');
});

it('reports a weakened tenant_isolation policy', function (): void {
    expect(schemaProblems(['fixture_bad_weak_isolation']))->toContain('tenant_isolation must be PERMISSIVE FOR ALL TO public with the exact');
});

it('reports a nullable school_id and a missing unique(school_id, id)', function (): void {
    expect(schemaProblems(['fixture_bad_nullable_school']))->toBe('check 1: needs school_id uuid NOT NULL');
    expect(schemaProblems(['fixture_bad_no_unique']))->toBe('check 1: missing unique(school_id, id)');
});

it('reports a composite tenant foreign key that does not pair school_id with school_id', function (): void {
    expect(schemaProblems(['fixture_bad_swapped_fk']))->toContain('check 2:')->toContain('must pair school_id with school_id');
    // The control: the macro's own composite key passes.
    expect(schemaProblems(['fixture_children']))->toBe('');
});

it('reports a foreign key that cascades or nulls on delete', function (): void {
    expect(schemaProblems(['fixture_bad_cascade_fk']))->toBe('check 11: foreign key [fixture_bad_cascade_fk_school_id_parent_id_foreign] is ON DELETE CASCADE; foreign keys must be RESTRICT');
});

it('finds nothing outside the conventions in the database as a whole', function (): void {
    expect(SchemaInspector::databaseViolations())->toBe([]);
});

it('reports a materialised view, a table in another schema and anything sms_definer owns beyond its functions', function (): void {
    $problems = implode("\n", SchemaInspector::databaseViolations(includeFixtures: true));

    expect($problems)
        ->toContain('materialised view [public.fixture_bad_matview]')
        ->toContain('[fixture_elsewhere.fixture_stray] is outside the public schema')
        ->toContain('[public.fixture_bad_definer_view] is owned by sms_definer');
    // The fixture definer function is the only function beyond the allow-list.
    expect($problems)->toContain('function [public.fixture_all_parents] is owned by sms_definer but is not on DefinerFunctions::ALLOWED');
});
