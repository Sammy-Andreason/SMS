<?php

declare(strict_types=1);

use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\SchemaInspector;

// SchemaInspector compares each tenant_isolation policy with the ARCHITECTURE 2.2 predicate after normalising
// both, because Postgres stores a policy as a parsed tree and prints it back in its own words, which differ
// between major versions (CI runs two of them).

it('accepts the predicate as written, as Postgres 17 prints it, and in other spellings of the same thing', function (string $printed): void {
    expect(SchemaInspector::isTenantPredicate($printed))->toBeTrue();
})->with([
    'as written in the macro' => [fn (): string => BlueprintMacros::TENANT_PREDICATE],
    'Postgres 17 deparse' => ["(school_id = ( SELECT (NULLIF(current_setting('app.school_id'::text, true), ''::text))::uuid AS \"nullif\"))"],
    'no alias, no outer parentheses' => ["school_id = (SELECT NULLIF(current_setting('app.school_id'::text, true), ''::text)::uuid)"],
    'unquoted alias, other spacing' => ["( school_id = (SELECT (NULLIF(current_setting('app.school_id'::text, true), ''::text))::uuid AS nullif) )"],
]);

it('rejects every weaker or different predicate', function (string $printed): void {
    expect(SchemaInspector::isTenantPredicate($printed))->toBeFalse();
})->with([
    'open to all' => ['true'],
    'or true' => ["((school_id = ( SELECT (NULLIF(current_setting('app.school_id'::text, true), ''::text))::uuid AS \"nullif\")) OR true)"],
    'is not false' => ["((school_id = ( SELECT (NULLIF(current_setting('app.school_id'::text, true), ''::text))::uuid AS \"nullif\")) IS NOT FALSE)"],
    'missing_ok dropped' => ["(school_id = ( SELECT (NULLIF(current_setting('app.school_id'::text), ''::text))::uuid AS \"nullif\"))"],
    'missing_ok false' => ["(school_id = ( SELECT (NULLIF(current_setting('app.school_id'::text, false), ''::text))::uuid AS \"nullif\"))"],
    'no nullif' => ["(school_id = ( SELECT (current_setting('app.school_id'::text, true))::uuid AS current_setting))"],
    'another setting' => ["(school_id = ( SELECT (NULLIF(current_setting('app.other_id'::text, true), ''::text))::uuid AS \"nullif\"))"],
    'another column' => ["(id = ( SELECT (NULLIF(current_setting('app.school_id'::text, true), ''::text))::uuid AS \"nullif\"))"],
    'not equal' => ["(school_id <> ( SELECT (NULLIF(current_setting('app.school_id'::text, true), ''::text))::uuid AS \"nullif\"))"],
    'is not distinct from (null matches null)' => ["(NOT (school_id IS DISTINCT FROM ( SELECT (NULLIF(current_setting('app.school_id'::text, true), ''::text))::uuid AS \"nullif\")))"],
    'nullif against another value' => ["(school_id = ( SELECT (NULLIF(current_setting('app.school_id'::text, true), 'x'::text))::uuid AS \"nullif\"))"],
    'compared as text' => ["((school_id)::text = ( SELECT NULLIF(current_setting('app.school_id'::text, true), ''::text) AS \"nullif\"))"],
    'empty' => [''],
]);

it('reads the same predicate from the real tenant tables on this server', function (): void {
    $printed = dbStrings("select qual from pg_policies where schemaname = current_schema() and policyname = 'tenant_isolation' and tablename = 'staff'");

    expect($printed)->toHaveCount(1);
    expect(SchemaInspector::isTenantPredicate($printed[0]))->toBeTrue();
});
