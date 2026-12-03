<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ArchiveFeeHead;
use App\Modules\Fees\Actions\AssignFeeHead;
use App\Modules\Fees\Actions\EndFeeHead;
use App\Modules\Fees\Actions\EnsureFeeEnrolment;
use App\Modules\Fees\Actions\SetBillingPeriod;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SetPlanForMany;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\PeriodKind;
use App\Modules\Fees\Support\FeeEnrolmentView;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Http\FieldError;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\Money\ChecksBooksAfterEach;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function month(string $day): CarbonImmutable
{
    return CarbonImmutable::parse($day);
}

it('a fee enrolment is created with defaults', function (): void {
    ['section' => $section] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);

    $fe = FeeEnrolments::ensure($enrolment);

    // The year's fee months (March 2026 to February 2027) from the fees start month (November, D53), full year (D7),
    // monthly (D5) from the first billed month; nobody has confirmed it.
    expect(FeeEnrolments::period($fe))->toBe(['2026-11-01', '2027-02-28', 'full_year'])
        ->and(FeeEnrolments::plans($fe))->toBe([['2026-11-01', 'monthly']])
        ->and($fe->confirmed_by_user_id)->toBeNull()
        ->and(AuditEvent::query()->where('subject_id', $fe->id)->pluck('action')->all())->toBe(['fees.enrolment.created']);

    // Idempotent: the same row back, nothing added.
    expect(FeeEnrolments::ensure($enrolment)->id)->toBe($fe->id)
        ->and(FeeEnrolment::query()->count())->toBe(1)
        ->and(FeeEnrolmentPlan::query()->count())->toBe(1);
});

it('starts billing no earlier than the joining month or the fees start month', function (): void {
    // Fees start in January 2027 (the start page's correction, before any fee enrolment).
    ['section' => $section] = FeeEnrolments::school(startMonth: '2027-01-01');

    $march = FeeEnrolments::ensure(FeeEnrolments::enrol($section, 'Pema', '2026-03-01'));
    $december = FeeEnrolments::ensure(FeeEnrolments::enrol($section, 'Karma', '2026-12-14'));

    expect(FeeEnrolments::period($march))->toBe(['2027-01-01', '2027-02-28', 'full_year'])
        ->and(FeeEnrolments::period($december))->toBe(['2027-01-01', '2027-02-28', 'full_year'])
        ->and(FeeEnrolments::plans($december))->toBe([['2027-01-01', 'monthly']]);
});

it('starts a late joiner\'s billing in the month they joined', function (): void {
    ['section' => $section] = FeeEnrolments::school();

    // The fees start month is November; a December joiner is billed from December, part month as a full one.
    expect(FeeEnrolments::period(FeeEnrolments::ensure(FeeEnrolments::enrol($section, 'Karma', '2026-12-14'))))
        ->toBe(['2026-12-01', '2027-02-28', 'full_year']);
});

it('marks a fee enrolment not billed when no fee month of its year is left', function (): void {
    // Fees start in March 2027, after the 2026 year's last fee month (February 2027).
    ['section' => $section] = FeeEnrolments::school(startMonth: '2027-03-01');

    $fe = FeeEnrolments::ensure(FeeEnrolments::enrol($section));

    // Kept, for locking and opening arrears (R5), and charged nothing: the year's last month, not billed.
    expect(FeeEnrolments::period($fe))->toBe(['2027-02-01', '2027-02-28', 'not_billed']);
});

it('a plan change applies from its month', function (): void {
    ['section' => $section, 'accountant' => $accountant] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);

    // The first change makes the fee enrolment (the defaults), then changes it, in one transaction.
    app(SetFeePlan::class)->handle($enrolment, FeePlan::Annual, month('2027-01-01'));
    $fe = FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole();

    // Monthly for November and December, annual from January (D6), confirmed by the accountant.
    expect(FeeEnrolments::plans($fe))->toBe([['2026-11-01', 'monthly'], ['2027-01-01', 'annual']])
        ->and(FeeEnrolmentView::of($fe->load('plans', 'heads'))->planAt(month('2026-12-01')))->toBe(FeePlan::Monthly)
        ->and(FeeEnrolmentView::of($fe)->planAt(month('2027-02-01')))->toBe(FeePlan::Annual)
        ->and($fe->confirmed_by_user_id)->toBe($accountant->id);

    // A change from December leaves January's row: it still takes over from its own month.
    app(SetFeePlan::class)->handle($enrolment, FeePlan::HalfYearly, month('2026-12-01'));
    expect(FeeEnrolments::plans($fe))->toBe([['2026-11-01', 'monthly'], ['2026-12-01', 'half_yearly'], ['2027-01-01', 'annual']]);

    // A month that has a row changes that row; a month before the first billed one is the first billed month.
    app(SetFeePlan::class)->handle($enrolment, FeePlan::Annual, month('2026-09-01'));
    expect(FeeEnrolments::plans($fe))->toBe([['2026-11-01', 'annual'], ['2026-12-01', 'half_yearly'], ['2027-01-01', 'annual']])
        ->and(AuditEvent::query()->where('action', 'fees.enrolment_plan.updated')->count())->toBe(1);

    // Refused: not a first of month; after the billing period. Nothing changes.
    expect(refusedWith(fn () => app(SetFeePlan::class)->handle($enrolment, FeePlan::Monthly, month('2026-12-15'))))->toBe('from_month|fees.enrolment.not_first_of_month')
        ->and(refusedWith(fn () => app(SetFeePlan::class)->handle($enrolment, FeePlan::Monthly, month('2027-03-01'))))->toBe('from_month|fees.enrolment.month_after_period')
        ->and(FeeEnrolmentPlan::query()->count())->toBe(3);
});

it('sets the plan of many fee enrolments in one step, all or none', function (): void {
    ['section' => $section, 'accountant' => $accountant] = FeeEnrolments::school();
    $pemaEnrolment = FeeEnrolments::enrol($section, 'Pema');
    $karmaEnrolment = FeeEnrolments::enrol($section, 'Karma', '2026-12-14');
    $ids = [$pemaEnrolment->id, $karmaEnrolment->id];

    // Refused for one student (after their billing period): named, and nobody's fees are made.
    expect(refusedWith(fn () => app(SetPlanForMany::class)->handle($ids, FeePlan::Annual, month('2027-03-01'))))->toBe('from_month|fees.setup.month_after_period_for')
        ->and(FeeEnrolment::query()->count())->toBe(0)
        ->and(app(FeesStartState::class)->isFrozen())->toBeFalse();
    try {
        app(SetPlanForMany::class)->handle($ids, FeePlan::Annual, month('2027-03-01'));
    } catch (FieldError $e) {
        expect($e->message())->toContain('Pema Dorji');
    }

    app(SetPlanForMany::class)->handle($ids, FeePlan::HalfYearly, month('2026-11-01'));
    $pema = FeeEnrolment::query()->where('enrolment_id', $pemaEnrolment->id)->sole();
    $karma = FeeEnrolment::query()->where('enrolment_id', $karmaEnrolment->id)->sole();

    // Karma is billed from December, so the plan is theirs from December.
    expect(FeeEnrolments::plans($pema))->toBe([['2026-11-01', 'half_yearly']])
        ->and(FeeEnrolments::plans($karma))->toBe([['2026-12-01', 'half_yearly']])
        ->and($karma->refresh()->confirmed_by_user_id)->toBe($accountant->id);

    // An id that is not a fee enrolment of the school, or none: refused, and nobody changes.
    expect(refusedWith(fn () => app(SetPlanForMany::class)->handle([$pemaEnrolment->id, (string) Str::uuid7()], FeePlan::Annual, month('2026-11-01'))))->toBe('form|fees.setup.not_found')
        ->and(refusedWith(fn () => app(SetPlanForMany::class)->handle([$pemaEnrolment->id, 'nope'], FeePlan::Annual, month('2026-11-01'))))->toBe('form|fees.setup.not_found')
        ->and(refusedWith(fn () => app(SetPlanForMany::class)->handle([], FeePlan::Annual, month('2026-11-01'))))->toBe('form|fees.setup.none_selected')
        ->and(FeeEnrolments::plans($pema))->toBe([['2026-11-01', 'half_yearly']]);
});

it('needs fees.enrolment.manage to change a student\'s fees, and none to make the defaults', function (): void {
    ['school' => $school, 'section' => $section] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::signedIn($school, $principal);

    // The defaults are made for anyone (a job, a payment), confirming nothing.
    $fe = FeeEnrolments::ensure($enrolment);
    $hostel = FeeHead::query()->where('code', 'HOS')->sole();

    expect(fn () => app(SetFeePlan::class)->handle($enrolment, FeePlan::Annual, month('2026-11-01')))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SetPlanForMany::class)->handle([$enrolment->id], FeePlan::Annual, month('2026-11-01')))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::Custom, month('2026-12-01'), month('2027-01-01')))->toThrow(AuthorizationException::class)
        ->and(fn () => app(AssignFeeHead::class)->handle($enrolment, $hostel, month('2026-12-01')))->toThrow(AuthorizationException::class)
        ->and(FeeEnrolments::plans($fe))->toBe([['2026-11-01', 'monthly']])
        ->and($fe->refresh()->confirmed_by_user_id)->toBeNull();
});

it('sets a billing period within the months the enrolment may be billed', function (): void {
    ['section' => $section, 'accountant' => $accountant] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);

    // A refusal on a student with no fee enrolment yet makes none, and the start month stays open.
    expect(refusedWith(fn () => app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::FullYear, month('2026-10-01'), month('2027-02-01'))))->toBe('from|fees.enrolment.before_earliest')
        ->and(FeeEnrolment::query()->count())->toBe(0)
        ->and(app(FeesStartState::class)->isFrozen())->toBeFalse();
    $fe = FeeEnrolments::ensure($enrolment);

    // December and January only (D7: custom), given as the first of the last month or any day of it.
    app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::Custom, month('2026-12-01'), month('2027-01-01'));
    expect(FeeEnrolments::period($fe))->toBe(['2026-12-01', '2027-01-31', 'custom'])
        ->and($fe->confirmed_by_user_id)->toBe($accountant->id);
    app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::Custom, month('2026-12-01'), month('2027-01-20'));
    expect(FeeEnrolments::period($fe))->toBe(['2026-12-01', '2027-01-31', 'custom']);

    // Not billed keeps the row and its months (R5).
    app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::NotBilled, month('2026-12-01'), month('2027-01-01'));
    expect(FeeEnrolments::period($fe))->toBe(['2026-12-01', '2027-01-31', 'not_billed']);

    // Refused: before the fees start month (D53); after the year's last fee month; the end before the start; not a
    // first of month. Nothing changes.
    expect(refusedWith(fn () => app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::FullYear, month('2026-10-01'), month('2027-02-01'))))->toBe('from|fees.enrolment.before_earliest')
        ->and(refusedWith(fn () => app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::FullYear, month('2026-11-01'), month('2027-03-01'))))->toBe('to|fees.enrolment.after_year')
        ->and(refusedWith(fn () => app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::Custom, month('2027-01-01'), month('2026-12-01'))))->toBe('to|fees.enrolment.period_reversed')
        ->and(refusedWith(fn () => app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::Custom, month('2026-12-02'), month('2027-01-01'))))->toBe('from|fees.enrolment.not_first_of_month')
        ->and(FeeEnrolments::period($fe))->toBe(['2026-12-01', '2027-01-31', 'not_billed']);

    // The database keeps the period whole months and in order, whoever writes it.
    expect(fn () => FeeEnrolment::query()->whereKey($fe->id)->firstOrFail()->forceFill(['billing_to' => '2027-01-30'])->save())->toThrow(QueryException::class, 'billing_to_last_of_month');
});

it('moves the first plan back with a billing period that now starts before it', function (): void {
    ['section' => $section] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);
    // A fee enrolment made from December (as one made before the joining date was corrected to an earlier month).
    $fe = FeeEnrolment::factory()->create(['enrolment_id' => $enrolment->id, 'billing_from' => '2026-12-01', 'billing_to' => '2027-02-28']);
    FeeEnrolmentPlan::factory()->create(['fee_enrolment_id' => $fe->id, 'plan' => FeePlan::Annual]);

    app(SetBillingPeriod::class)->handle($enrolment, PeriodKind::FullYear, month('2026-11-01'), month('2027-02-01'));

    // November has a plan in force too: the first row moved back to it.
    expect(FeeEnrolments::period($fe))->toBe(['2026-11-01', '2027-02-28', 'full_year'])
        ->and(FeeEnrolments::plans($fe))->toBe([['2026-11-01', 'annual']]);
});

it('refuses a selected head assignment for a head that applies to all', function (): void {
    ['section' => $section] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);
    $head = fn (string $code): FeeHead => FeeHead::query()->where('code', $code)->sole();

    // Tuition is every student's (D9: only Hostel and Mess are assigned). Refused before the student has a fee
    // enrolment: none is made.
    expect(refusedWith(fn () => app(AssignFeeHead::class)->handle($enrolment, $head('TUI'), month('2026-12-01'))))->toBe('fee_head_id|fees.enrolment.head_applies_to_all')
        ->and(FeeEnrolmentHead::query()->count())->toBe(0)
        ->and(FeeEnrolment::query()->count())->toBe(0);

    // Hostel from December, open; confirmed.
    $hostel = app(AssignFeeHead::class)->handle($enrolment, $head('HOS'), month('2026-12-01'));
    $fe = FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole();
    expect($hostel->to_month)->toBeNull()
        ->and($fe->confirmed_by_user_id)->not->toBeNull();

    // A second hostel while the first is open overlaps; a month outside the billing period, not a first of month, an
    // end before the start, and an archived head are refused.
    expect(refusedWith(fn () => app(AssignFeeHead::class)->handle($enrolment, $head('HOS'), month('2027-01-01'))))->toBe('from_month|fees.enrolment.head_overlaps')
        ->and(refusedWith(fn () => app(AssignFeeHead::class)->handle($enrolment, $head('MES'), month('2026-10-01'))))->toBe('from_month|fees.enrolment.month_not_billed')
        ->and(refusedWith(fn () => app(AssignFeeHead::class)->handle($enrolment, $head('MES'), month('2026-12-05'))))->toBe('from_month|fees.enrolment.not_first_of_month')
        ->and(refusedWith(fn () => app(AssignFeeHead::class)->handle($enrolment, $head('MES'), month('2027-01-01'), month('2026-12-01'))))->toBe('to_month|fees.enrolment.months_reversed');
    app(ArchiveFeeHead::class)->handle($head('MES'));
    expect(refusedWith(fn () => app(AssignFeeHead::class)->handle($enrolment, $head('MES'), month('2026-12-01'))))->toBe('fee_head_id|fees.enrolment.head_archived');

    // Ended at December (included): it covers December, not January; a second end is refused; then a new stay from
    // February does not overlap.
    app(EndFeeHead::class)->handle($hostel, month('2026-12-01'));
    expect($hostel->to_month?->toDateString())->toBe('2026-12-01')
        ->and(refusedWith(fn () => app(EndFeeHead::class)->handle($hostel, month('2027-01-01'))))->toBe('to_month|fees.enrolment.head_ended');
    $again = app(AssignFeeHead::class)->handle($enrolment, $head('HOS'), month('2027-02-01'));
    expect(refusedWith(fn () => app(EndFeeHead::class)->handle($again, month('2027-01-01'))))->toBe('to_month|fees.enrolment.months_reversed')
        ->and(AuditEvent::query()->where('action', 'fees.enrolment_head.created')->count())->toBe(2);

    // The exclusion constraint is the backstop: an overlapping row written past the Action is refused.
    expect(fn () => FeeEnrolmentHead::factory()->create(['fee_enrolment_id' => $fe->id, 'fee_head_id' => $head('HOS')->id, 'from_month' => '2026-12-01', 'to_month' => '2026-12-01']))
        ->toThrow(QueryException::class, 'fee_enrolment_heads_no_overlap');
});

it('refuses to create a fee enrolment before the year has a calendar', function (): void {
    ['section' => $section] = FeeEnrolments::school(calendar: false);
    $enrolment = FeeEnrolments::enrol($section);

    // No calendar, no billing period yet (C3 carry).
    expect(refusedWith(fn () => FeeEnrolments::ensure($enrolment)))->toBe('calendar|fees.calendar.missing')
        ->and(FeeEnrolment::query()->count())->toBe(0);
});

it('refuses a fee enrolment for a void enrolment', function (): void {
    ['section' => $section] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);
    app(VoidEnrolment::class)->handle($enrolment);

    expect(refusedWith(fn () => app(EnsureFeeEnrolment::class)->handle($enrolment)))->toBe('enrolment|fees.enrolment.void')
        ->and(FeeEnrolment::query()->count())->toBe(0);
});

it('refuses a plan change from a month already charged (D6), and charges the new plan after the save', function (): void {
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    Carbon::setTestNow('2026-03-02 10:00:00');
    FeeDues::generate($enrolment, '2026-03-01');

    // March is charged on the monthly plan: the plan can change from April, not from March, alone or in a batch.
    expect(refusedWith(fn () => app(SetFeePlan::class)->handle($enrolment, FeePlan::HalfYearly, month('2026-03-01'))))->toBe('from_month|fees.enrolment.month_charged')
        ->and(refusedWith(fn () => app(SetPlanForMany::class)->handle([$enrolment->id], FeePlan::HalfYearly, month('2026-03-01'))))->toBe('from_month|fees.setup.month_charged_for')
        ->and(FeeEnrolments::plans(FeeEnrolment::query()->sole()))->toBe([['2026-03-01', 'monthly']]);

    // From April: saved, then generated after the commit, as of today: the half-yearly instalment covering March to
    // August charges April to August.
    Carbon::setTestNow('2026-04-02 10:00:00');
    app(SetFeePlan::class)->handle($enrolment, FeePlan::HalfYearly, month('2026-04-01'));

    expect(FeeEnrolments::plans(FeeEnrolment::query()->sole()))->toBe([['2026-03-01', 'monthly'], ['2026-04-01', 'half_yearly']])
        ->and(array_map(fn (array $row): array => [$row[1], $row[2]], FeeDues::rows($enrolment)))->toBe([['2026-03-01..2026-03-31', 1], ['2026-04-01..2026-08-31', 5]]);
});

it('reports, and never throws, what the after-commit generation throws: the save stands', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the receivable mapping is removed on purpose');
    Exceptions::fake();
    ['section' => $section] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    AccountMapping::query()->where('mapping_key', 'fees.receivable')->delete();

    app(SetFeePlan::class)->handle($enrolment, FeePlan::Annual, month('2026-03-01'));

    expect(FeeEnrolments::plans(FeeEnrolment::query()->sole()))->toBe([['2026-03-01', 'annual']])
        ->and(FeeCharge::query()->count())->toBe(0);
    // Reported scrubbed (phase C review M10): the refusal's class and key, never its message's data.
    Exceptions::assertReported(fn (ScrubbedFailure $e): bool => str_contains($e->getMessage(), PostingRefused::class.' [ledger.mapping_missing]'));
});

it('a refused batch generates nothing after it: its after-commit runs go with its rollback', function (): void {
    ['section' => $section] = FeeDues::school();
    $first = FeeEnrolments::enrol($section, 'Pema');
    $second = FeeEnrolments::enrol($section, 'Karma');
    app(SetBillingPeriod::class)->handle($second, PeriodKind::FirstTerm, month('2026-03-01'), month('2026-06-01'));
    $charges = FeeCharge::query()->count();

    // July is past Karma's billing period: the whole batch is refused, Pema's change included, and nothing is run.
    expect(refusedWith(fn () => app(SetPlanForMany::class)->handle([$first->id, $second->id], FeePlan::Annual, month('2026-07-01'))))->toBe('from_month|fees.setup.month_after_period_for')
        ->and(FeeCharge::query()->count())->toBe($charges)
        ->and(FeeCharge::query()->where('enrolment_id', $first->id)->count())->toBe(0);
});

it('makes a batch\'s fee enrolments in student order, as a payment and the opening import do (phase C review I3)', function (): void {
    ['section' => $section] = FeeEnrolments::school();
    // Student A comes before B, but B is enrolled first: B's enrolment id comes before A's.
    $a = Student::factory()->create(['first_name' => 'Ama', 'last_name' => 'Dorji']);
    $b = Student::factory()->create(['first_name' => 'Bumpa', 'last_name' => 'Dorji']);
    $enrolmentB = app(EnrolStudent::class)->handle($b, $section, month('2026-03-01'));
    $enrolmentA = app(EnrolStudent::class)->handle($a, $section, month('2026-03-01'));
    expect([$a->id < $b->id, $enrolmentB->id < $enrolmentA->id])->toBe([true, true]);
    $made = [];
    DB::listen(function (QueryExecuted $query) use (&$made): void {
        $key = $query->bindings[0] ?? null;
        if (str_contains($query->sql, 'pg_advisory_xact_lock') && is_string($key) && str_starts_with($key, 'fee_enrolment:')) {
            $made[] = substr($key, strlen('fee_enrolment:'));
        }
    });

    app(SetPlanForMany::class)->handle([$enrolmentB->id, $enrolmentA->id], FeePlan::HalfYearly, month('2026-11-01'));

    // The creation locks in student id order (A, then B), so a payment for both waits rather than deadlocks.
    expect($made)->toBe([$enrolmentA->id, $enrolmentB->id]);
});
