<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Queries\DuesInputs;
use App\Modules\Fees\Support\GenerateResult;
use App\Modules\Fees\Support\MonthLabels;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Dues generation for one enrolment (design 3.7), as of $asOf (a calendar day of the school), in one transaction:
 *
 * 1. The People enrolment FOR SHARE (design 5.5, step 1: People's own changes wait, or are waited for); a void one
 *    is charged nothing (its fee enrolment, if any, keeps what it has).
 * 2. Its fee enrolment, made with the defaults when it has none (EnsureFeeEnrolment: the fees-start and creation
 *    locks), then every fee enrolment of the student FOR UPDATE, in id order (step 4: all fee work for a student,
 *    the admission fee, which is per student, too, is serialised).
 * 3. The inputs (Queries\DuesInputs, after Ensure, so the start month is the frozen one), the year's calendar rows
 *    FOR SHARE; ExpectedCharges says what should exist and does not.
 * 4. Each day a charge is issued on, its month locked open (Periods::lockOpen, step 7) before anything is written:
 *    a day in no open month (every month closed, or one closed after an open one, review M8) writes nothing and
 *    says so (GenerateResult::noOpenMonth), so a refused post never leaves a charge behind.
 * 5. Each charge inserted (source schedule) and posted (P1, `fees.charge`, its id, `issued`), in the order of their
 *    days, so the journal counters of two financial years are always taken in one order.
 *
 * Idempotent: run again it finds nothing to add. The exclusion constraint and the partial unique indexes on
 * fee_charges are the backstop, and the journal's source key a second one. It checks no permission (a job runs it);
 * the screens that run it check their own. Refused (from EnsureFeeEnrolment) before the year has a fee calendar
 * (`calendar`, `fees.calendar.missing`) or before fees are started. C6 adds concession adjustments, C7b advance
 * applied.
 */
final readonly class GenerateDues
{
    public function __construct(private CurrentSchool $current, private EnsureFeeEnrolment $ensure, private Periods $periods, private Poster $poster, private BooksSetup $books) {}

    public function handle(FeeEnrolment|Enrolment $target, CarbonImmutable $asOf): GenerateResult
    {
        $this->current->require();
        $enrolmentId = $target instanceof FeeEnrolment ? $target->enrolment_id : $target->id;

        return Transactions::run(function () use ($enrolmentId, $asOf): GenerateResult {
            $enrolment = Enrolment::query()->with(['academicYear'])->sharedLock()->findOrFail($enrolmentId);
            if ($enrolment->status === EnrolmentStatus::Void) {
                return GenerateResult::nothing();
            }

            $feeEnrolment = $this->ensure->handle($enrolment);
            FeeEnrolment::query()->whereIn('enrolment_id', Enrolment::query()->where('student_id', $enrolment->student_id)->select('id'))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $feeEnrolment = FeeEnrolment::query()->findOrFail($feeEnrolment->id);

            $inputs = DuesInputs::read($enrolment, $feeEnrolment, lock: true);
            $charges = $inputs->charges($asOf, $this->earliestPostable());
            if ($charges === []) {
                return GenerateResult::nothing();
            }
            usort($charges, fn (ExpectedCharge $a, ExpectedCharge $b): int => $a->issuedOn <=> $b->issuedOn);

            foreach (array_unique(array_map(fn (ExpectedCharge $charge): string => $charge->issuedOn->toDateString(), $charges)) as $day) {
                try {
                    $this->periods->lockOpen(CarbonImmutable::parse($day));
                } catch (PostingRefused) {
                    return GenerateResult::noOpenMonth();
                }
            }

            foreach ($charges as $expected) {
                $this->issue($enrolment, $inputs->heads[$expected->headId], $expected);
            }

            return GenerateResult::issued(count($charges), Money::sum(array_map(fn (ExpectedCharge $charge): Money => $charge->amount, $charges)));
        });
    }

    /**
     * After the caller's transaction commits (the C4 setup Actions, once a plan, a head or a billing period is
     * saved): generation for $enrolment as of $asOf. What it refuses (no calendar, no open month) is left to the
     * nightly job and "Generate now", so a save that committed never fails for it.
     */
    public static function afterCommit(Enrolment $enrolment, CarbonImmutable $asOf): void
    {
        DB::afterCommit(function () use ($enrolment, $asOf): void {
            try {
                app(self::class)->handle($enrolment, $asOf);
            } catch (FieldError) {
                // Refused: nothing was written, and the next run tries again.
            }
        });
    }

    /**
     * The first day a charge may be posted on: the earliest open day on or after the switch-over date (the months
     * before it may be open, but nothing posts into them, D19). Null when none is open.
     */
    private function earliestPostable(): ?CarbonImmutable
    {
        return $this->periods->earliestOpenDate($this->books->switchOverDate());
    }

    private function issue(Enrolment $enrolment, FeeHead $head, ExpectedCharge $expected): void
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
        ]);

        $this->poster->post(ChargeIssued::request($charge->id, $enrolment->student_id, $head->income_account_id, $expected->amount, $expected->issuedOn, $charge->description));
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
