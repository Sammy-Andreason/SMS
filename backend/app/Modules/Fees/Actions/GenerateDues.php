<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\DuesInputs;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Support\GenerateResult;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Dues generation for one enrolment (design 3.7), as of $asOf (a calendar day of the school). Every charge it makes
 * is dated $asOf, the day it is made (rulings C5b R-a, R-c, I2: ExpectedCharges).
 *
 * First a plain read, a shortcut: a void enrolment, one with no fee enrolment in a year with no published schedule
 * (ruling R-b: no fee enrolment, and so no start-month freeze, before anything can be priced), or one with nothing
 * expected, is done with no transaction and no lock. Otherwise, in one transaction, everything is read again under
 * the locks before anything is written:
 *
 * 1. The student FOR KEY SHARE (ruling I7: the charge's foreign key takes it anyway; taken first, it is in People's
 *    student-then-enrolment order), then the People enrolment FOR SHARE (design 5.5, step 1).
 * 2. Its fee enrolment, made with the defaults when it has none (EnsureFeeEnrolment), then every fee enrolment of
 *    the student FOR UPDATE, in id order (step 4).
 * 3. The inputs again (Queries\DuesInputs::read: the calendar rows FOR SHARE, the start month afresh), and what
 *    ExpectedCharges says is missing.
 * 4. The payments whose lines hold the student's advance FOR UPDATE, in id order (ApplyAdvance::lockHeld, step 6),
 *    then $asOf's month locked open (Periods::lockOpen, step 7) before the first insert: a day in no open month writes
 *    nothing and says so (GenerateResult::noOpenMonth). All or nothing per run: every charge has the one day.
 * 5. Each charge inserted (source schedule; a charge whose discount must be earned with its offer, pilot plan F2.1) and posted (P1, `fees.charge`, its id, `issued`), then the concession
 *    adjustments of the approved concessions in force for its first month (C6, D13), each posted (P3,
 *    `fees.adjustment`, its id, `applied`) on the charge's day; then the student's advance applied to their open
 *    charges (ApplyAdvance, D16: P8 for each allocation, on $asOf), its payments locked in 4.
 *
 * Idempotent: run again it finds nothing to add. The exclusion constraint and the partial unique indexes on
 * fee_charges are the backstop, and the journal's source key a second one. It checks no permission (a job runs it);
 * the screens that run it check their own. Refused (from EnsureFeeEnrolment) before the year has a fee calendar
 * (`calendar`, `fees.calendar.missing`), and by the books (a PostingRefused); attempt() returns those as results.
 * Never run inside Transactions::flat under a caller that catches and carries on: the rollback of a refusal is the
 * caller's there.
 */
final readonly class GenerateDues
{
    public function __construct(private CurrentSchool $current, private EnsureFeeEnrolment $ensure, private Periods $periods, private Poster $poster, private ApplyAdvance $advance) {}

    public function handle(string $enrolmentId, CarbonImmutable $asOf, ?DuesContext $context = null, bool $pending = false): GenerateResult
    {
        $this->current->require();
        $asOf = CalendarDay::of($asOf);
        $context ??= new DuesContext;

        if (! $pending && ! self::pending($enrolmentId, $asOf, $context)) {
            return GenerateResult::nothing();
        }

        return Transactions::run(function () use ($enrolmentId, $asOf, $context): GenerateResult {
            FeeEnrolmentLocks::students([Enrolment::query()->findOrFail($enrolmentId, ['id', 'student_id'])->student_id]);
            $enrolment = Enrolment::query()->with('academicYear')->sharedLock()->findOrFail($enrolmentId);
            if ($enrolment->status === EnrolmentStatus::Void) {
                return GenerateResult::nothing();
            }

            $feeEnrolmentId = $this->ensure->handle($enrolment)->id;
            $locked = FeeEnrolmentLocks::feeEnrolmentsOf([$enrolment->student_id]);
            $feeEnrolment = $locked->firstWhere('id', $feeEnrolmentId) ?? throw new LogicException('The fee enrolment just ensured is the student\'s.');

            return $this->generate($enrolment, $feeEnrolment, $asOf, $context, []);
        });
    }

    /**
     * Charges $enrolment again, as of $asOf, for the months of $replaced: charges of it the caller has just cancelled
     * in full, in this transaction (MoveToYearlyPlan, review I1). They are left out of the charges that exist, so
     * their months are charged under the plan now in force, and every charge made is marked `replaces_cancelled`
     * (the no-overlap rule lets such a charge cover a cancelled charge's months). Steps 3 to 5 of handle(), under
     * the caller's locks: the student, the People enrolment ($enrolment, its academic year loaded) and every fee
     * enrolment of the student, $feeEnrolment among them.
     *
     * @param  list<string>  $replaced
     */
    public function rechargeLocked(Enrolment $enrolment, FeeEnrolment $feeEnrolment, array $replaced, CarbonImmutable $asOf): GenerateResult
    {
        Transactions::requireTransaction('GenerateDues::rechargeLocked()');

        return $this->generate($enrolment, $feeEnrolment, CalendarDay::of($asOf), new DuesContext, $replaced);
    }

    /**
     * Steps 3 to 5, under the locks of steps 1 and 2.
     *
     * @param  list<string>  $replaced  charges cancelled in this transaction, to be charged again (rechargeLocked())
     */
    private function generate(Enrolment $enrolment, FeeEnrolment $feeEnrolment, CarbonImmutable $asOf, DuesContext $context, array $replaced): GenerateResult
    {
        $inputs = DuesInputs::read($enrolment, $feeEnrolment, $context, $replaced);
        $charges = $inputs->charges($asOf);
        if ($charges === []) {
            return GenerateResult::nothing();
        }

        // Step 6 before step 7: the payments whose lines hold the student's advance (design 5.5, C7a review I3).
        $held = ApplyAdvance::lockHeld($enrolment->student_id, $asOf);
        try {
            $this->periods->lockOpen($asOf);
        } catch (PostingRefused) {
            return GenerateResult::noOpenMonth();
        }

        foreach ($charges as $expected) {
            $this->issue($enrolment, $inputs->heads[$expected->headId], $expected, $inputs, $replaced !== []);
        }
        if ($held !== []) {
            $this->advance->applyLocked($enrolment->student_id, $asOf, $held);
        }

        $conceded = [];
        foreach ($charges as $expected) {
            foreach ($expected->concessions as $written) {
                $conceded[] = $written->amount;
            }
        }

        return GenerateResult::issued(count($charges), Money::sum(array_map(fn (ExpectedCharge $charge): Money => $charge->amount, $charges)), Money::sum($conceded));
    }

    /** handle(), with a refusal (a FieldError: no calendar, a posting the books refused) as a result. */
    public function attempt(string $enrolmentId, CarbonImmutable $asOf, ?DuesContext $context = null, bool $pending = false): GenerateResult
    {
        try {
            return $this->handle($enrolmentId, $asOf, $context, $pending);
        } catch (FieldError $refused) {
            return GenerateResult::refused($refused->messageKey, $refused->message());
        }
    }

    /**
     * Among $enrolments (academic years loaded), from a plain read: the ids with a charge expected as of $asOf
     * (`pending`; the nightly job's shortcut, a chunk at a time: what is found is read again under the locks before it
     * is written, and a charge that becomes due meanwhile is made by the next run), and the ids whose year has no fee
     * calendar yet (`noCalendar`: nothing can be billed until it is made). An enrolment with no fee enrolment whose
     * default plan has no row in its year's calendar is pending too, so its refusal (EnsureFeeEnrolment's
     * `fees.enrolment.plan_not_in_calendar`) is made and counted, never a silent nothing (pilot plan R41).
     *
     * @param  Collection<int, Enrolment>  $enrolments
     * @return array{pending: list<string>, noCalendar: list<string>}
     */
    public static function pendingAmong(Collection $enrolments, CarbonImmutable $asOf, DuesContext $context): array
    {
        $asOf = CalendarDay::of($asOf);
        $live = $enrolments->filter(fn (Enrolment $enrolment): bool => $enrolment->status !== EnrolmentStatus::Void);
        $found = ['pending' => [], 'noCalendar' => []];
        foreach (DuesInputs::forMany($live, $context) as $enrolmentId => $inputs) {
            if ($inputs === null) {
                $found['noCalendar'][] = $enrolmentId;
            } elseif ($inputs->charges($asOf) !== [] || $inputs->defaultPlanNotInCalendar()) {
                $found['pending'][] = $enrolmentId;
            }
        }

        return $found;
    }

    /**
     * After the caller's transaction commits (the C4 setup Actions, once a plan, a head or a billing period is
     * saved): generation for the enrolment as of $asOf. Whatever it throws is reported, never thrown: the save has
     * committed, and the next run tries again.
     */
    public static function afterCommit(string $enrolmentId, CarbonImmutable $asOf): void
    {
        DB::afterCommit(function () use ($enrolmentId, $asOf): void {
            try {
                app(self::class)->handle($enrolmentId, $asOf);
            } catch (Throwable $e) {
                report(ScrubbedFailure::of("Dues for enrolment [{$enrolmentId}]", $e));
            }
        });
    }

    /** The plain shortcut: whether the enrolment may have a charge to make (ruling R-b first). */
    private static function pending(string $enrolmentId, CarbonImmutable $asOf, DuesContext $context): bool
    {
        $enrolment = Enrolment::query()->with('academicYear')->findOrFail($enrolmentId);
        if ($enrolment->status === EnrolmentStatus::Void) {
            return false;
        }
        if (! $context->hasPublished($enrolment->academic_year_id) && ! FeeEnrolment::query()->where('enrolment_id', $enrolmentId)->exists()) {
            return false;
        }

        return self::pendingAmong(new Collection([$enrolment]), $asOf, $context)['pending'] !== [];
    }

    private function issue(Enrolment $enrolment, FeeHead $head, ExpectedCharge $expected, DuesInputs $inputs, bool $replaces): void
    {
        $charge = FeeCharge::query()->create([
            'student_id' => $enrolment->student_id,
            'enrolment_id' => $enrolment->id,
            'fee_head_id' => $head->id,
            'source' => ChargeSource::Schedule,
            'basis' => $expected->basis,
            'covers_from' => $expected->coversFrom->toDateString(),
            'covers_to' => $expected->coversTo->toDateString(),
            'months' => $expected->months,
            'fee_plan_instalment_id' => $expected->instalmentId,
            'fee_schedule_line_id' => $expected->scheduleLineId,
            'unit_amount' => $expected->unitAmount,
            'amount' => $expected->amount,
            'issued_on' => $expected->issuedOn->toDateString(),
            'due_on' => $expected->dueOn->toDateString(),
            'description' => self::description($enrolment, $head, $expected),
            // The offer it is issued with, if any (pilot plan F2.1, R29): its last day is this charge's own issue day
            // plus the term's days.
            'plan_discount_amount' => $expected->planDiscount,
            'plan_discount_rate' => $expected->planDiscountRate,
            'plan_discount_by' => $expected->planDiscountBy()?->toDateString(),
            // Made in place of charges cancelled in this transaction (rechargeLocked()); only a plan charge is marked.
            'replaces_cancelled' => $replaces && $expected->basis === FeeBasis::Plan,
        ]);

        $this->poster->post(ChargeIssued::request($charge->id, $enrolment->student_id, $head->income_account_id, $expected->amount, $expected->issuedOn, $charge->description));

        foreach ($expected->concessions as $written) {
            $this->concede($charge, $head, $inputs->concessions[$written->concessionId], $written->amount, $expected->issuedOn);
        }
    }

    /**
     * A concession written with the charge it reduces (design 3.6, 3.7 step 4): the adjustment, effective the day the
     * charge is issued, with the concession's reason and made by the principal who approved it (a job has nobody
     * signed in), then P3 (`fees.adjustment`, its id, `applied`).
     */
    private function concede(FeeCharge $charge, FeeHead $head, FeeConcession $concession, Money $amount, CarbonImmutable $issuedOn): void
    {
        $adjustment = FeeChargeAdjustment::query()->create([
            'fee_charge_id' => $charge->id,
            'kind' => AdjustmentKind::Concession,
            'amount' => $amount,
            'effective_on' => $issuedOn->toDateString(),
            'reason' => $concession->reason,
            'fee_concession_id' => $concession->id,
            'by_user_id' => $concession->decided_by_user_id ?? throw new LogicException('An approved concession has its approver.'),
        ]);

        // The type is read here, for the few concessions applied, not with every concession the nightly scan reads.
        $description = (string) __('fees.concession.journal', ['type' => $concession->loadMissing('type')->type->name, 'charge' => $charge->description]);
        $this->poster->post(ConcessionApplied::request($adjustment->id, $charge->student_id, $head->concession_account_id, $amount, $issuedOn, $description));
    }

    /** "Tuition, March 2026", "Development, 2026", "Admission". */
    private static function description(Enrolment $enrolment, FeeHead $head, ExpectedCharge $expected): string
    {
        return (string) __($expected->descriptionKey(), match ($expected->basis) {
            FeeBasis::OncePerYear => ['head' => $head->name, 'year' => $enrolment->academicYear->name],
            FeeBasis::Plan => ['head' => $head->name, 'period' => MonthLabels::range($expected->coversFrom, $expected->coversTo)],
            default => ['head' => $head->name],
        });
    }
}
