<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\ExpectedCharge;
use App\Modules\Fees\Calculation\Input\FeeConcessionFacts;
use App\Modules\Fees\Calculation\MonthRange;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Money\RoundingMode;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use LogicException;

/**
 * A charge added by hand (design 3.6, `source = ad_hoc`; D24: a late fee is added this way): one of the student's
 * enrolments (not void), a live head (not the opening balance's, C15's own), an amount, the day it is due (today or
 * later) and a description; issued today and posted (P1, `fees.charge`, its id, `issued`), then the student's
 * advance applied to their open charges (D16, ApplyAdvance: P8 each), and `fees.charge.added` written.
 * fees.charge.adjust.
 *
 * It covers no months (`covers_from`, `covers_to` null) unless both ends are given, from the first of the first's
 * month to the last of the second's. One added on the screen for months takes the enrolment's approved concessions
 * on its head in force for its first month, written with it and posted (P3) before any advance is applied
 * (ownConcessions(); full test walk 2, Major 2); the offer for paying a plan charge in time is generation's alone,
 * so a charge added by hand never carries one. Any charge of a once head (Admission, Development) stands for it (ruling C5a M3):
 * generation never adds the head's own after one, which the screen says (`fees.adhoc.once_head_note`); and a plan
 * head's charge covering months keeps those months from being generated again.
 *
 * Idempotent by the form's id (design 5.3, Platform\Database\FormId): the form makes the charge's id, so a resent
 * save returns the charge saved under it (found under the locks, its stored columns compared with what was sent:
 * the insert-only row holds every input, so no payload hash is kept) and posts nothing more; another submission
 * under the id is refused (`form`, `fees.adhoc.changed`), and an id that is no UUID (`form`, `fees.adhoc.id_invalid`).
 * After an insert breaks the id's key (a resend that committed while this waited), the same is answered after the
 * rollback. Without an id one is made, and the call is not idempotent.
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, the enrolment and the head FOR SHARE (step 1: rows read before
 * a fee enrolment is made; the head as AssignFeeHead reads it, ruling C4 m2), its fee enrolment made with the
 * defaults when it has none (EnsureFeeEnrolment), every fee enrolment of the student FOR UPDATE (step 4), the
 * payments holding the student's advance FOR UPDATE (step 6, ApplyAdvance::lockHeld), today's month locked open
 * (step 7), then the journal numbers. write() is the same under the caller's transaction, for ChargeCreator. What
 * the input says of itself (an amount, a description, the covers) is checked before any lock; what may change since
 * a first save (the head live, the enrolment not void, the due day not past) only after the same submission is
 * looked for, so a resend finds its charge.
 */
final readonly class AddAdHocCharge
{
    public const string AUDIT = 'fees.charge.added';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private EnsureFeeEnrolment $ensure,
        private Periods $periods,
        private Poster $poster,
        private ApplyAdvance $advance,
        private AuditWriter $audit,
        private Settings $settings,
    ) {}

    /**
     * The charge added, in a transaction of its own. Never under Transactions::flat (as RecordPayment): a resend that
     * committed under the form's id while this one waited breaks the insert, and the answer (FormId::answer) is read
     * only after this transaction has rolled back, which a flattened transaction cannot do without aborting its
     * caller's.
     */
    public function handle(string $studentId, string $enrolmentId, string $feeHeadId, Money $amount, CarbonImmutable $dueOn, string $description, ?CarbonImmutable $coversFrom = null, ?CarbonImmutable $coversTo = null, ?string $id = null): FeeCharge
    {
        $this->current->require();
        AccessContext::require(FeesPermission::CHARGE_ADJUST);
        $id = FormId::newOrValid($id, new FieldError('form', 'fees.adhoc.id_invalid'));
        $head = Str::isUuid($feeHeadId) ? FeeHead::query()->whereKey($feeHeadId) : FeeHead::query()->whereRaw('false');
        $write = fn (): FeeCharge => $this->write($studentId, $enrolmentId, $head, $amount, $dueOn, $description, $coversFrom, $coversTo, $id, ownConcessions: true);

        try {
            return Transactions::run($write);
        } catch (QueryException $e) {
            // Rolled back: the resend that took the id meanwhile can be read now.
            return FormId::answer($e, FeeCharge::query(), $id, self::sameAs($studentId, $enrolmentId, $feeHeadId, $amount, $dueOn, $description, $coversFrom, $coversTo), self::changed(), new FieldError('form', 'fees.adhoc.id_invalid')) ?? throw $e;
        }
    }

    /**
     * The charge written, under the caller's transaction: checked, locked, inserted, posted, advance applied and
     * audited, under $id (one is made when null). $head names the head (its id, or for ChargeCreator its system
     * key); it is read FOR SHARE. With $origin (ChargeCreator: `source = module`), the charge already made for it is
     * returned (madeFor()); else the charge already saved under $id, when it is the same submission (FormId).
     *
     * @param  Builder<FeeHead>  $head
     * @param  array{type: string, id: string}|null  $origin
     * @param  array<array-key, Money>  $concessions  concessions written on it with it, by concession id (P3; before any
     *                                                advance is applied: CorrectClassPrice's dearer difference, re-review N4)
     * @param  bool  $ownConcessions  the screen's charge (handle()): when it covers months, the enrolment's approved
     *                                concessions on its head in force for its first month are written with it, as
     *                                generation writes them with a charge it issues (ownConcessions())
     */
    public function write(string $studentId, string $enrolmentId, Builder $head, Money $amount, CarbonImmutable $dueOn, string $description, ?CarbonImmutable $coversFrom = null, ?CarbonImmutable $coversTo = null, ?string $id = null, ?array $origin = null, array $concessions = [], bool $ownConcessions = false): FeeCharge
    {
        Transactions::requireTransaction('AddAdHocCharge::write()');
        $today = CalendarDay::of($this->clock->today());
        $description = trim($description);
        [$from, $to] = self::covers($coversFrom, $coversTo);
        $dueOn = CalendarDay::of($dueOn);
        if (! $amount->isPositive()) {
            throw new FieldError('amount', 'fees.adhoc.amount_positive');
        }
        if ($description === '') {
            throw new FieldError('description', 'fees.adhoc.description_required');
        }

        if (! Str::isUuid($studentId) || FeeEnrolmentLocks::students([$studentId]) === []) {
            throw new FieldError('student_id', 'fees.adhoc.student_unknown');
        }
        $enrolment = Str::isUuid($enrolmentId) ? Enrolment::query()->whereKey($enrolmentId)->where('student_id', $studentId)->sharedLock()->first() : null;
        if ($enrolment === null) {
            throw new FieldError('enrolment_id', 'fees.adhoc.enrolment_unknown');
        }
        $headRow = $head->sharedLock()->first();
        $this->ensureFeeEnrolment($enrolment);
        FeeEnrolmentLocks::feeEnrolmentsOf([$studentId]);

        $id ??= (string) Str::uuid7();
        $existing = $origin !== null
            ? self::madeFor($origin['type'], $origin['id'], $studentId, $headRow?->id, $amount)
            : FormId::find(FeeCharge::query(), $id, self::sameAs($studentId, $enrolmentId, $headRow->id ?? '', $amount, $dueOn, $description, $coversFrom, $coversTo), self::changed());
        if ($existing !== null) {
            return $existing;
        }

        if ($enrolment->status === EnrolmentStatus::Void) {
            throw new FieldError('enrolment_id', 'fees.adhoc.enrolment_void');
        }
        if ($headRow === null || ! $headRow->isChargeable()) {
            throw new FieldError('fee_head_id', 'fees.adhoc.head_unknown');
        }
        if ($dueOn->lessThan($today)) {
            throw new FieldError('due_on', 'fees.adhoc.due_before_today');
        }

        $held = ApplyAdvance::lockHeld($studentId, $today);
        $this->periods->lockOpen($today);

        $charge = new FeeCharge([
            'student_id' => $studentId,
            'enrolment_id' => $enrolment->id,
            'fee_head_id' => $headRow->id,
            'source' => $origin === null ? ChargeSource::AdHoc : ChargeSource::Module,
            'basis' => FeeBasis::AdHoc,
            'covers_from' => $from?->toDateString(),
            'covers_to' => $to?->toDateString(),
            'amount' => $amount,
            'issued_on' => $today->toDateString(),
            'due_on' => $dueOn->toDateString(),
            'description' => $description,
            'origin_type' => $origin['type'] ?? null,
            'origin_id' => $origin['id'] ?? null,
        ]);
        $charge->id = $id;
        $charge->save();
        $this->poster->post(ChargeIssued::request($charge->id, $studentId, $headRow->income_account_id, $amount, $today, $description));
        foreach ($ownConcessions && $from !== null && $to !== null ? $this->ownConcessions($charge, $from, $to) : [] as [$concession, $conceded]) {
            // As GenerateDues writes one: the concession's own reason, made by the principal who approved it.
            $adjustment = FeeChargeAdjustment::record($charge->id, AdjustmentKind::Concession, $conceded, $today, $concession->reason,
                $concession->decided_by_user_id ?? throw new LogicException('An approved concession has its approver.'), concessionId: $concession->id);
            $this->poster->post(ConcessionApplied::request($adjustment->id, $studentId, $headRow->concession_account_id, $conceded, $today,
                (string) __('fees.concession.journal', ['type' => $concession->loadMissing('type')->type->name, 'charge' => $description])));
        }
        foreach ($concessions as $concessionId => $conceded) {
            $userId = AccessContext::current()->userId ?? throw new LogicException('A concession is written by a signed-in user.');
            $adjustment = FeeChargeAdjustment::record($charge->id, AdjustmentKind::Concession, $conceded, $today, $description, $userId, concessionId: (string) $concessionId);
            $this->poster->post(ConcessionApplied::request($adjustment->id, $studentId, $headRow->concession_account_id, $conceded, $today, (string) __('fees.cancel.concession_journal', ['charge' => $description])));
        }
        if ($held !== []) {
            $this->advance->applyLocked($studentId, $today, $held);
        }

        $this->audit->record(self::AUDIT, $charge, after: [
            'amount' => $amount->chhetrum, 'head' => $headRow->code, 'due_on' => $dueOn->toDateString(), 'source' => $charge->source->value,
            'covers_from' => $from?->toDateString(), 'covers_to' => $to?->toDateString(),
        ]);

        return $charge;
    }

    /**
     * What each approved concession takes off $charge, a charge added on the screen for the months $from to $to (full
     * test walk 2, Major 2: a concession approved after a charge was issued never reaches it, D13, so the office cancels
     * that charge and adds it again here): the enrolment's approved concessions, in generation's order (DuesInputs),
     * each as generation reckons it on a charge of those months (ExpectedCharge::withConcessions(): on the charge's
     * head, in force for its first month; a percentage of the charge, a fixed amount for each month covered; capped at
     * what those before it left). Read under the fee enrolment's lock (step 4), which ApproveConcession takes too. A
     * charge with no months takes none: a concession runs from a month to a month. A fixed amount a month is given
     * once a month: it counts no month another charge already carries it for (given(); full test fix review I1).
     *
     * @return list<array{FeeConcession, Money}>
     */
    private function ownConcessions(FeeCharge $charge, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $approved = FeeConcession::query()->where('decision', ApprovalDecision::Approved)
            ->whereHas('feeEnrolment', fn (Builder $fees) => $fees->where('enrolment_id', $charge->enrolment_id))
            ->orderBy('from_month')->orderBy('id')->get()->keyBy('id');
        $facts = array_values($approved->map(fn (FeeConcession $row): FeeConcessionFacts => new FeeConcessionFacts(
            $row->id, $row->fee_head_id, $row->method, $row->rate, $row->amount, $row->from_month, $row->to_month,
        ))->all());
        $months = count(MonthRange::monthsBetween($from, $to));
        $priced = new ExpectedCharge($charge->fee_head_id, FeeBasis::AdHoc, $from, $to, $months, null, null, $charge->amount, $charge->amount, $charge->issued_on, $charge->due_on);

        $written = [];
        foreach ($priced->withConcessions($facts, RoundingMode::from($this->settings->string('fees.rounding')), self::given($charge, $from, $to))->concessions as $concession) {
            $written[] = [$approved->get($concession->concessionId) ?? throw new LogicException('A concession written is one of those read.'), $concession->amount];
        }

        return $written;
    }

    /**
     * By concession id, the months (firsts, Y-m-d) of $from to $to that another charge of the enrolment and head
     * carries that concession for now: a charge covering the month with an adjustment of the concession in force (a
     * charge cancelled whole carries none: CancellationPlan takes its concessions back), less the months a
     * cancellation by month took of it (`months_from` to `leaving_to` or the charge's last). It reads charges, not
     * months (ruling R259): a charge that carries the concession counts for every month it still covers, whichever of
     * them its amount was reckoned on, and a part cancellation by amount frees no month, so the concession is never
     * given twice for a month and may, after overlapping charges, be given for none until they are cancelled.
     *
     * @return array<string, list<string>>
     */
    private static function given(FeeCharge $charge, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $others = FeeCharge::query()->where('enrolment_id', $charge->enrolment_id)->where('fee_head_id', $charge->fee_head_id)->whereKeyNot($charge->id)
            ->where('covers_from', '<=', $to->toDateString())->where('covers_to', '>=', $from->toDateString())->get()->keyBy('id');
        $carried = [];
        $taken = [];
        foreach ($others->isEmpty() ? [] : Outstanding::inForce()->whereIn('fee_charge_adjustments.fee_charge_id', $others->modelKeys())->get() as $adjustment) {
            $other = $others->get($adjustment->fee_charge_id);
            if ($other === null || $other->covers_from === null || $other->covers_to === null) {
                continue;
            }
            if ($adjustment->kind === AdjustmentKind::Concession && $adjustment->fee_concession_id !== null) {
                $carried[$other->id][$adjustment->fee_concession_id] = true;
            } elseif ($adjustment->kind === AdjustmentKind::Cancellation && $adjustment->months_from !== null) {
                foreach (MonthRange::taken(MonthRange::monthsBetween($other->covers_from, $other->covers_to), $adjustment->months_from, $adjustment->leaving_to) as $month) {
                    $taken[$other->id][$month->toDateString()] = true;
                }
            }
        }

        $given = [];
        foreach ($carried as $chargeId => $concessions) {
            $other = $others->get($chargeId);
            foreach ($other === null || $other->covers_from === null || $other->covers_to === null ? [] : MonthRange::monthsBetween($other->covers_from, $other->covers_to) as $month) {
                if (! isset($taken[$chargeId][$month->toDateString()])) {
                    foreach (array_keys($concessions) as $concessionId) {
                        $given[(string) $concessionId][] = $month->toDateString();
                    }
                }
            }
        }

        return $given;
    }

    /**
     * The charge another module already raised for its origin (ChargeCreator), or null. One for another student,
     * head or amount is a LogicException: the module would believe it charged what it did not.
     */
    public static function madeFor(string $originType, string $originId, string $studentId, ?string $headId, Money $amount): ?FeeCharge
    {
        $charge = FeeCharge::query()->ofOrigin($originType, $originId)->first();
        if ($charge !== null && ($charge->student_id !== $studentId || $charge->fee_head_id !== $headId || ! $charge->amount->equals($amount))) {
            throw new LogicException("The charge for {$originType} {$originId} is another student's, head's or amount's than this call's.");
        }

        return $charge;
    }

    /** Another submission under the form's id. */
    private static function changed(): FieldError
    {
        return new FieldError('form', 'fees.adhoc.changed');
    }

    /**
     * Whether a charge saved under the form's id is this submission: its stored columns as the inputs would be
     * written (the description trimmed, the due day and the covers as whole days and months).
     *
     * @return Closure(FeeCharge): bool
     */
    private static function sameAs(string $studentId, string $enrolmentId, string $headId, Money $amount, CarbonImmutable $dueOn, string $description, ?CarbonImmutable $coversFrom, ?CarbonImmutable $coversTo): Closure
    {
        [$from, $to] = self::covers($coversFrom, $coversTo);

        return fn (FeeCharge $charge): bool => $charge->source === ChargeSource::AdHoc
            && [$charge->student_id, $charge->enrolment_id, $charge->fee_head_id, $charge->amount->chhetrum, $charge->due_on->toDateString(), $charge->description, $charge->covers_from?->toDateString(), $charge->covers_to?->toDateString()]
            === [$studentId, $enrolmentId, $headId, $amount->chhetrum, CalendarDay::of($dueOn)->toDateString(), trim($description), $from?->toDateString(), $to?->toDateString()];
    }

    /**
     * Both ends or neither (`covers_from` / `covers_to`, `fees.adhoc.covers_both`), as whole months, the first not
     * after the second (`covers_to`, `fees.adhoc.covers_order`).
     *
     * @return array{CarbonImmutable|null, CarbonImmutable|null}
     */
    private static function covers(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        if ($from === null && $to === null) {
            return [null, null];
        }
        if ($from === null || $to === null) {
            throw new FieldError($from === null ? 'covers_from' : 'covers_to', 'fees.adhoc.covers_both');
        }
        $first = CalendarDay::of($from)->startOfMonth();
        $last = CalendarDay::of($to)->endOfMonth()->startOfDay();
        if ($last->lessThan($first)) {
            throw new FieldError('covers_to', 'fees.adhoc.covers_order');
        }

        return [$first, $last];
    }

    /** The enrolment's fee enrolment, made with the defaults when it has none; its refusals named on the enrolment. */
    private function ensureFeeEnrolment(Enrolment $enrolment): void
    {
        try {
            $this->ensure->handle($enrolment);
        } catch (FieldError $refused) {
            throw EnsureFeeEnrolment::refusedAs($refused, [
                'fees.calendar.missing' => new FieldError('enrolment_id', 'fees.adhoc.no_fee_calendar'),
                'fees.start.not_started' => new FieldError('enrolment_id', 'fees.adhoc.fees_not_started'),
                'fees.enrolment.void' => new FieldError('enrolment_id', 'fees.adhoc.enrolment_void'),
            ], 'enrolment_id');
        }
    }
}
