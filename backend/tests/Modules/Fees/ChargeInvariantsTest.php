<?php

declare(strict_types=1);

use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;

/*
 * The database's own guard of fee_charges (design 3.6, 5.2), attempted as sms_app: the backstops behind GenerateDues.
 */

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * A schedule charge of $head for $enrolment covering $from to $to (written as the app role, in a savepoint).
 *
 * @param  array<string, mixed>  $attributes
 */
function scheduleCharge(Enrolment $enrolment, FeeHead $head, string $from, string $to, array $attributes = []): FeeCharge
{
    return DB::transaction(fn (): FeeCharge => FeeCharge::factory()->create([
        'enrolment_id' => $enrolment->id,
        'fee_head_id' => $head->id,
        'source' => ChargeSource::Schedule,
        'basis' => $head->basis,
        'covers_from' => $from,
        'covers_to' => $to,
        'months' => $head->basis === FeeBasis::Plan ? 1 : null,
        ...$attributes,
    ]));
}

/**
 * A charge for $enrolment with $attributes, made when called (in a savepoint).
 *
 * @param  array<string, mixed>  $attributes
 */
function chargeWith(Enrolment $enrolment, array $attributes): Closure
{
    return fn (): FeeCharge => DB::transaction(fn (): FeeCharge => FeeCharge::factory()->create(['enrolment_id' => $enrolment->id, ...$attributes]));
}

function chargeSchool(): Enrolment
{
    booksOf(School::factory()->create());

    return Enrolment::factory()->create();
}

it('refuses two schedule charges of one head over the same month', function (): void {
    $enrolment = chargeSchool();
    $tuition = FeeHead::factory()->create(['basis' => FeeBasis::Plan]);
    scheduleCharge($enrolment, $tuition, '2027-03-01', '2027-03-31');

    expect(fn () => scheduleCharge($enrolment, $tuition, '2027-03-01', '2027-08-31'))->toThrow(QueryException::class, 'fee_charges_no_overlap');

    // The next month, another head, or a charge that is not generated (an ad hoc one over the same month) is fine.
    scheduleCharge($enrolment, $tuition, '2027-04-01', '2027-04-30');
    scheduleCharge($enrolment, FeeHead::factory()->create(['basis' => FeeBasis::Plan]), '2027-03-01', '2027-03-31');
    scheduleCharge($enrolment, $tuition, '2027-03-01', '2027-03-31', ['source' => ChargeSource::AdHoc]);

    // A once-a-year head keeps once a year the same way: its charge covers the billable period.
    $development = FeeHead::factory()->create(['basis' => FeeBasis::OncePerYear]);
    scheduleCharge($enrolment, $development, '2027-03-01', '2028-02-29');
    expect(fn () => scheduleCharge($enrolment, $development, '2027-08-01', '2028-02-29'))->toThrow(QueryException::class, 'fee_charges_no_overlap');
    expect(FeeCharge::query()->count())->toBe(5);
});

it('lets a charge made in place of cancelled instalments overlap them, and no other charge of its kind (review I1)', function (): void {
    $enrolment = chargeSchool();
    $tuition = FeeHead::factory()->create(['basis' => FeeBasis::Plan]);
    $first = scheduleCharge($enrolment, $tuition, '2027-03-01', '2027-05-31');
    expect($first->refresh()->replaces_cancelled)->toBeFalse();

    // The year in place of the first instalment: over the same months, marked.
    $year = scheduleCharge($enrolment, $tuition, '2027-03-01', '2028-02-29', ['replaces_cancelled' => true]);
    expect($year->refresh()->replaces_cancelled)->toBeTrue();
    // A second replacing charge over any of its months is refused, and a charge that replaces nothing is still held
    // to the charges that replace nothing.
    expect(fn () => scheduleCharge($enrolment, $tuition, '2027-06-01', '2027-08-31', ['replaces_cancelled' => true]))->toThrow(QueryException::class, 'fee_charges_replacing_no_overlap');
    expect(fn () => scheduleCharge($enrolment, $tuition, '2027-05-01', '2027-05-31'))->toThrow(QueryException::class, 'fee_charges_no_overlap');

    // Only a plan charge from the schedule replaces anything.
    $development = FeeHead::factory()->create(['basis' => FeeBasis::OncePerYear]);
    expect(fn () => scheduleCharge($enrolment, $development, '2027-03-01', '2028-02-29', ['replaces_cancelled' => true]))->toThrow(QueryException::class, 'replaces_cancelled_on_plan_charge');
    expect(fn () => scheduleCharge($enrolment, $tuition, '2028-03-01', '2028-03-31', ['source' => ChargeSource::AdHoc, 'replaces_cancelled' => true]))->toThrow(QueryException::class, 'replaces_cancelled_on_plan_charge');
    expect(FeeCharge::query()->count())->toBe(2);
});

it('refuses a second admission charge for a student', function (): void {
    $first = chargeSchool();
    $admission = FeeHead::factory()->create(['basis' => FeeBasis::OnceOnAdmission]);
    scheduleCharge($first, $admission, '2027-03-01', '2028-02-29');

    // Another enrolment of the same student: still one admission charge.
    $second = Enrolment::factory()->create(['student_id' => $first->student_id]);
    expect(fn () => scheduleCharge($second, $admission, '2028-03-01', '2029-02-28'))->toThrow(QueryException::class, 'fee_charges_admission_once');

    // Another student is charged theirs.
    scheduleCharge(Enrolment::factory()->create(), $admission, '2027-03-01', '2028-02-29');
    expect(FeeCharge::query()->count())->toBe(2);
});

it('refuses a charge whose student is not its enrolment\'s', function (): void {
    $enrolment = chargeSchool();

    expect(fn () => DB::transaction(fn () => FeeCharge::factory()->create(['enrolment_id' => $enrolment->id, 'student_id' => Student::factory()->create()->id])))
        ->toThrow(QueryException::class, 'fee_charges_student_matches');
});

it('refuses a charge covering half a range, a generated one covering none, and a once charge with months', function (): void {
    $enrolment = chargeSchool();
    $tuition = FeeHead::factory()->create(['basis' => FeeBasis::Plan]);

    expect(chargeWith($enrolment, ['covers_from' => '2027-03-01']))->toThrow(QueryException::class, 'fee_charges_covers_both_or_neither')
        ->and(chargeWith($enrolment, ['source' => ChargeSource::Schedule, 'basis' => FeeBasis::Plan, 'fee_head_id' => $tuition->id, 'months' => 1]))->toThrow(QueryException::class, 'fee_charges_schedule_covers')
        ->and(chargeWith($enrolment, ['basis' => FeeBasis::OncePerYear, 'covers_from' => '2027-03-01', 'covers_to' => '2027-03-31', 'months' => 1]))->toThrow(QueryException::class, 'fee_charges_once_without_months')
        ->and(chargeWith($enrolment, ['issued_on' => '2027-03-10', 'due_on' => '2027-03-01']))->toThrow(QueryException::class, 'fee_charges_issued_not_after_due')
        ->and(chargeWith($enrolment, ['source' => ChargeSource::Module]))->toThrow(QueryException::class, 'fee_charges_module_has_origin');

    // One origin, one module charge.
    $origin = (string) Str::uuid7();
    chargeWith($enrolment, ['source' => ChargeSource::Module, 'origin_type' => 'library.fine', 'origin_id' => $origin])();
    expect(chargeWith($enrolment, ['source' => ChargeSource::Module, 'origin_type' => 'library.fine', 'origin_id' => $origin]))->toThrow(QueryException::class, 'fee_charges_module_origin_once');
});

it('cannot update or delete a charge', function (): void {
    $enrolment = chargeSchool();
    $charge = DB::transaction(fn (): FeeCharge => FeeCharge::factory()->create(['enrolment_id' => $enrolment->id]));

    foreach (['update fee_charges set description = \'Changed\'', 'delete from fee_charges', 'truncate fee_charges'] as $sql) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'permission denied');
    }
    expect(fn () => DB::transaction(fn () => $charge->forceFill(['description' => 'Changed'])->save()))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => $charge->delete()))->toThrow(QueryException::class, 'permission denied');

    // The owner is refused too, by the insert-only trigger.
    $owner = DB::connection('pgsql_owner');
    expect(fn () => $owner->transaction(fn () => $owner->statement('update fee_charges set description = \'Changed\'')))->toThrow(QueryException::class, 'fee_charges_insert_only');
});
