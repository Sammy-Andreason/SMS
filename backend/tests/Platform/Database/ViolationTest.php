<?php

declare(strict_types=1);

use App\Platform\Database\Violation;
use Illuminate\Database\QueryException;

it('reads the constraint name from the driver message, not from the SQL', function (string $driverMessage, ?string $constraint): void {
    expect(Violation::constraintIn($driverMessage))->toBe($constraint);
})->with([
    'unique' => ['SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "students_school_id_admission_no_unique"'."\n".'DETAIL:  Key (school_id, admission_no)=(0198, A-1) already exists.', 'students_school_id_admission_no_unique'],
    'foreign key' => ['SQLSTATE[23503]: Foreign key violation: 7 ERROR:  insert or update on table "sections" violates foreign key constraint "sections_school_id_class_id_foreign"', 'sections_school_id_class_id_foreign'],
    'check' => ['SQLSTATE[23514]: Check violation: 7 ERROR:  new row for relation "enrolments" violates check constraint "enrolments_dates_check"', 'enrolments_dates_check'],
    'exclusion' => ['SQLSTATE[23P01]: Exclusion violation: 7 ERROR:  conflicting key value violates exclusion constraint "academic_years_no_overlap"', 'academic_years_no_overlap'],
    'a trigger of ours' => ['SQLSTATE[23514]: Check violation: 7 ERROR:  enrolment_placements_matching_section: the enrolments and the sections differ on academic_year_id, class_id'."\n".'CONTEXT:  PL/pgSQL function enrolment_placements_matching_section() line 7 at RAISE', 'enrolment_placements_matching_section'],
    'something else' => ['SQLSTATE[42703]: Undefined column: 7 ERROR:  column "nope" does not exist', null],
]);

it('ignores a column of the statement that looks like a constraint', function (): void {
    // Laravel's own message carries the SQL, which lists cid_hash on every student insert that sets a CID.
    $driver = new PDOException('SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "students_school_id_admission_no_unique"');
    $e = new QueryException('pgsql', 'insert into "students" ("admission_no", "cid_hash") values (?, ?)', ['A-1', 'h'], $driver);

    expect(Violation::constraint($e))->toBe('students_school_id_admission_no_unique')
        ->and(Violation::is($e, 'students_school_id_admission_no_unique'))->toBeTrue()
        ->and(Violation::is($e, 'students_school_id_cid_hash_unique'))->toBeFalse();
});
