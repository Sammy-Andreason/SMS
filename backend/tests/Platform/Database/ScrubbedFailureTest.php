<?php

declare(strict_types=1);

use App\Platform\Database\ScrubbedFailure;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/*
 * What a run reports for an error it goes on from (phase C review M10, re-review R4): enough to place it, never a
 * value the error carried.
 */

/** The error the database gives a second school on a slug taken, caught. */
function scrubbedDuplicateSlug(): QueryException
{
    School::factory()->create(['slug' => 'scrubbed-report']);
    try {
        DB::transaction(fn () => School::factory()->create(['slug' => 'scrubbed-report', 'name' => 'Pema Wangmo Private']));
    } catch (QueryException $error) {
        return $error;
    }

    throw new LogicException('the duplicate slug was accepted');
}

it('names the constraint a database error broke, and never the values in it (re-review R4)', function (): void {
    $report = ScrubbedFailure::of('Dues for enrolment [x]', scrubbedDuplicateSlug())->getMessage();

    expect($report)->toStartWith('Dues for enrolment [x] failed: '.UniqueConstraintViolationException::class.' (SQLSTATE 23505) [constraint schools_slug_unique] at ')
        ->and(str_contains($report, 'scrubbed-report'))->toBeFalse()
        ->and(str_contains($report, 'Pema'))->toBeFalse();
});

it('names no constraint for an error that is not the database\'s', function (): void {
    $report = ScrubbedFailure::of('Reminder for student [y]', new RuntimeException('Pema Wangmo, +97517000000'))->getMessage();

    expect($report)->toStartWith('Reminder for student [y] failed: '.RuntimeException::class.' at ScrubbedFailureTest.php:')
        ->and(str_contains($report, 'constraint'))->toBeFalse()
        ->and(str_contains($report, 'Pema'))->toBeFalse();
});
