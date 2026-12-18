<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\HeldAdvance;
use App\Modules\Fees\Calculation\Input\PlanDiscountFacts;
use App\Modules\Fees\Calculation\OpenCharge;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\RefundStatus;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * What is still owed on charges, and what is held in advance (design 3.6), always computed, never stored: a charge's
 * amount less its adjustments in force (C6, C10a: those that reverse none and that none reverses) and its allocations
 * in force (C7a: those that release none and that none releases); a payment line's amount less its allocations in
 * force and its refunds (C10b). The settlement triggers sum the same (Schema\SettlementTriggers).
 *
 * Advance comes in two figures (C10b): what a student may still use or have back (less every refund not rejected or
 * void, RefundStatus::holding(): advancePerStudent(), heldAdvance(), the student page), and what the books hold
 * (less only the refunds paid, since P10 posts when a refund is paid: advancePerStudent(RefundStatus::booked()), which
 * ledger:verify ties to the advance account). Both are advanceLines() with a different set of refunds.
 */
final class Outstanding
{
    /**
     * A payment that stands, as SQL over `fee_payments`: not voided (C9). The one statement of it for every reader of
     * what a payment holds (advance here, the student page's "held in advance"): a voided payment's money is not the
     * student's, and the books have reversed it.
     */
    public const string STANDING = 'fee_payments.voided_at is null';

    /** What a payment line still holds, over advanceLines(): its amount less its allocations in force and its refunds counted. */
    private const string HELD = 'fee_payment_lines.amount - coalesce(p.allocated, 0) - coalesce(r.refunded, 0)';

    /** What is owed on a charge, over chargeFigures(): its amount less its adjustments in force by kind and its allocations in force. */
    private const string OWED = '(fee_charges.amount - coalesce(a.conceded, 0) - coalesce(a.cancelled, 0) - coalesce(a.written_off, 0) - coalesce(p.allocated, 0))';

    /**
     * ChargeStatus's overdue rule as SQL (C12, C13 review M13: the one statement of it for fee status and the
     * reminders' arrears): the due day of the charge row $alias plus $grace days (`fees.grace_days`, D4) is before
     * $today. The caller adds "owed above nothing". FeeStatusTest and RemindersTest pin it against ChargeStatus.
     *
     * @param  literal-string  $alias
     * @return array{literal-string, list<int|string>} the condition and its bindings
     */
    public static function overdue(string $alias, int $grace, CarbonImmutable $today): array
    {
        return ["{$alias}.due_on + ?::int < ?::date", [$grace, $today->toDateString()]];
    }

    /**
     * What is owed on each of $charges (already loaded), by charge id, in one read.
     *
     * @param  iterable<FeeCharge>  $charges
     * @return array<string, Money>
     */
    public static function of(iterable $charges): array
    {
        $ids = [];
        foreach ($charges as $charge) {
            $ids[] = $charge->id;
        }
        if ($ids === []) {
            return [];
        }

        $owed = [];
        foreach (self::owed()->whereIn('fee_charges.id', $ids)->addSelect('fee_charges.id')->toBase()->get() as $row) {
            /** @var object{id: string, owed: int|string} $row */
            $owed[$row->id] = Money::chhetrum((int) $row->owed);
        }

        return $owed;
    }

    /** What is owed on one charge now: of(), for one. */
    public static function ofCharge(FeeCharge $charge): Money
    {
        return self::of([$charge])[$charge->id] ?? Money::zero();
    }

    /**
     * What is cancelled and what is written off of each of $charges, by charge id, in force, in one read (only those
     * with either; a concession or a plan discount is neither): what the student page needs to know what is left to cancel, and whether a charge is part
     * cancelled already (CancellationPlan::open(), partCancelled()).
     *
     * @param  iterable<FeeCharge>  $charges
     * @return array<string, array{cancelled: Money, writtenOff: Money}>
     */
    public static function takenOff(iterable $charges): array
    {
        $ids = [];
        foreach ($charges as $charge) {
            $ids[] = $charge->id;
        }
        $rows = $ids === [] ? [] : self::inForce()->whereIn('fee_charge_adjustments.fee_charge_id', $ids)->whereIn('fee_charge_adjustments.kind', [AdjustmentKind::Cancellation->value, AdjustmentKind::WriteOff->value])
            ->selectRaw('fee_charge_adjustments.fee_charge_id, sum(case when fee_charge_adjustments.kind = ? then fee_charge_adjustments.amount else 0 end)::bigint as cancelled, sum(case when fee_charge_adjustments.kind = ? then fee_charge_adjustments.amount else 0 end)::bigint as written_off', [AdjustmentKind::Cancellation->value, AdjustmentKind::WriteOff->value])
            ->groupBy('fee_charge_adjustments.fee_charge_id')->toBase()->get();

        $taken = [];
        foreach ($rows as $row) {
            /** @var object{fee_charge_id: string, cancelled: int|string, written_off: int|string} $row */
            $taken[$row->fee_charge_id] = ['cancelled' => Money::chhetrum((int) $row->cancelled), 'writtenOff' => Money::chhetrum((int) $row->written_off)];
        }

        return $taken;
    }

    /**
     * Each of $studentIds' charges with something still owed, by student id, as the Allocator takes them: due day,
     * head position and outstanding; only the open ones are read. Read under the caller's fee enrolment locks, it is
     * what is owed now. With $issuedBy, only the charges issued on or before that day (advance applied as of a day
     * settles nothing the books do not yet hold). A charge whose plan discount offer is live (pilot plan F2.2) carries
     * the offer, its amount, its concessions in force and the in-time money on it (planDiscountFacts()), so the
     * Allocator caps money received in time at its net price (OpenCharge::openFor()). With $withOffers false (a caller
     * that reads only whether anything is open, or the outstanding amounts) the offers are not read and every charge
     * carries none.
     *
     * @param  list<string>  $studentIds
     * @return array<string, list<OpenCharge>>
     */
    public static function openCharges(array $studentIds, ?CarbonImmutable $issuedBy = null, bool $withOffers = true): array
    {
        $rows = DB::query()->fromSub(
            self::owed($studentIds)->whereIn('fee_charges.student_id', $studentIds)->join('fee_heads', 'fee_heads.id', '=', 'fee_charges.fee_head_id')
                ->when($issuedBy, fn (Builder $charges, CarbonImmutable $day) => $charges->where('fee_charges.issued_on', '<=', $day->toDateString()))
                ->addSelect('fee_charges.id', 'fee_charges.student_id', 'fee_charges.due_on', 'fee_charges.description', 'fee_heads.position', 'fee_charges.plan_discount_amount'),
            'o',
        )->where('owed', '>', 0)->orderBy('id')->get();

        $offered = [];
        foreach ($withOffers ? $rows : [] as $row) {
            /** @var object{id: string, plan_discount_amount: int|string|null} $row */
            if ($row->plan_discount_amount !== null) {
                $offered[] = $row->id;
            }
        }
        $offers = array_filter(self::planDiscountFacts($offered), fn (PlanDiscountFacts $facts): bool => $facts->live());

        $open = [];
        foreach ($rows as $row) {
            /** @var object{id: string, student_id: string, due_on: string, description: string, position: int|string, owed: int|string} $row */
            $offer = $offers[$row->id] ?? null;
            $open[$row->student_id][] = new OpenCharge($row->id, CarbonImmutable::parse($row->due_on), (int) $row->position, Money::chhetrum((int) $row->owed), $row->description,
                $offer?->offer, $offer?->offerBy, $offer?->inTimePaid, $offer?->amount, $offer?->concessions);
        }

        return $open;
    }

    /**
     * Each of $chargeIds with a plan discount offer, as its discount reads it (pilot plan F2.2), by charge id, in
     * three reads however many: its amount and offer, its adjustments in force by kind, and its allocations in force,
     * those of payments received on or before the offer's last day apart (in-time money). The one statement of in-time
     * money: openCharges() (what the Allocator may place) and SettlePlanDiscount (whether the discount should be in
     * force) both read it. Read under the caller's fee enrolment locks, it is what holds now; with $releasing, as it
     * will hold once those allocations are released (a void working out its plan discounts first, pilot plan F2.3).
     * In the order of the charges' ids, so a discount settling several charges posts them in the same order every time.
     *
     * @param  list<string>  $chargeIds
     * @param  list<string>  $releasing
     * @return array<string, PlanDiscountFacts>
     */
    public static function planDiscountFacts(array $chargeIds, array $releasing = []): array
    {
        if ($chargeIds === []) {
            return [];
        }
        $charges = FeeCharge::query()->whereIn('id', $chargeIds)->whereNotNull('plan_discount_amount')->orderBy('id')->get(['id', 'student_id', 'fee_head_id', 'description', 'amount', 'plan_discount_amount', 'plan_discount_by']);
        if ($charges->isEmpty()) {
            return [];
        }
        $ids = $charges->modelKeys();

        $adjusted = [];
        foreach (self::inForce()->whereIn('fee_charge_adjustments.fee_charge_id', $ids)
            ->selectRaw('fee_charge_adjustments.fee_charge_id, sum(case when fee_charge_adjustments.kind = ? then fee_charge_adjustments.amount else 0 end)::bigint as conceded, sum(case when fee_charge_adjustments.kind <> ? then fee_charge_adjustments.amount else 0 end)::bigint as other, bool_or(fee_charge_adjustments.kind = ?) as discounted, bool_or(fee_charge_adjustments.kind in (?, ?)) as ended',
                [AdjustmentKind::Concession->value, AdjustmentKind::PlanDiscount->value, AdjustmentKind::PlanDiscount->value, AdjustmentKind::Cancellation->value, AdjustmentKind::WriteOff->value])
            ->groupBy('fee_charge_adjustments.fee_charge_id')->toBase()->get() as $row) {
            /** @var object{fee_charge_id: string, conceded: int|string, other: int|string, discounted: bool, ended: bool} $row */
            $adjusted[$row->fee_charge_id] = $row;
        }

        $paid = [];
        foreach (self::allocationsInForce()->whereIn('fee_allocations.fee_charge_id', $ids)->whereNotIn('fee_allocations.id', $releasing)
            ->join('fee_payment_lines as pdl', 'pdl.id', '=', 'fee_allocations.fee_payment_line_id')
            ->join('fee_payments as pdp', 'pdp.id', '=', 'pdl.fee_payment_id')
            ->join('fee_charges as pdc', 'pdc.id', '=', 'fee_allocations.fee_charge_id')
            ->selectRaw('fee_allocations.fee_charge_id, sum(fee_allocations.amount)::bigint as allocated, sum(case when pdp.received_on <= pdc.plan_discount_by then fee_allocations.amount else 0 end)::bigint as in_time')
            ->groupBy('fee_allocations.fee_charge_id')->toBase()->get() as $row) {
            /** @var object{fee_charge_id: string, allocated: int|string, in_time: int|string} $row */
            $paid[$row->fee_charge_id] = $row;
        }

        $facts = [];
        foreach ($charges as $charge) {
            $adjustments = $adjusted[$charge->id] ?? null;
            $payments = $paid[$charge->id] ?? null;
            $facts[$charge->id] = new PlanDiscountFacts($charge->id, $charge->student_id, $charge->fee_head_id, $charge->description, $charge->amount,
                $charge->plan_discount_amount, $charge->plan_discount_by,
                Money::chhetrum((int) ($adjustments->conceded ?? 0)), Money::chhetrum((int) ($adjustments->other ?? 0)),
                (bool) ($adjustments->discounted ?? false), (bool) ($adjustments->ended ?? false),
                Money::chhetrum((int) ($payments->allocated ?? 0)), Money::chhetrum((int) ($payments->in_time ?? 0)));
        }

        return $facts;
    }

    /**
     * What each student of $open (openCharges()) owes over those charges, by student id: the one sum the payment form
     * and the receipt show. With $receivedOn, what money received that day would settle (OpenCharge::openFor(): the
     * net price on a live plan discount offer in time, pilot plan F2.2): the payment form's default amount.
     *
     * @param  array<string, list<OpenCharge>>  $open
     * @return array<string, Money>
     */
    public static function totals(array $open, ?CarbonImmutable $receivedOn = null): array
    {
        return array_map(fn (array $charges): Money => Money::sum(array_map(fn (OpenCharge $charge): Money => $receivedOn === null ? $charge->outstanding : $charge->openFor($receivedOn), $charges)), $open);
    }

    /**
     * What each student owes over all their charges, by student id; those owing nothing left out.
     *
     * @return array<string, Money>
     */
    public static function perStudent(): array
    {
        $rows = DB::query()->fromSub(self::owed()->addSelect('fee_charges.student_id'), 'o')
            ->selectRaw('student_id, sum(owed)::bigint as amount')->groupBy('student_id')->get();

        return self::nonZero($rows);
    }

    /**
     * What each student holds in advance (D16), by student id, those holding nothing left out: the lines of payments
     * that stand less those lines' allocations in force and their refunds of $refunds. By default what the student
     * may still use or have back (RefundStatus::holding(): every refund not rejected or void, C10b); with
     * RefundStatus::booked() what the books hold (P10 posts when a refund is paid), which ledger:verify ties to the
     * advance account. A voided payment's lines hold nothing: its journals are reversed (VoidPayment).
     *
     * @param  list<RefundStatus>|null  $refunds
     * @return array<string, Money>
     */
    public static function advancePerStudent(?array $refunds = null): array
    {
        return self::nonZero(self::advanceByStudent($refunds ?? RefundStatus::holding())->toBase()->get());
    }

    /**
     * What each of $studentIds may still use of their advance (RefundStatus::holding(): money asked back is not
     * counted), those holding nothing left out: advancePerStudent() for a few students (review I1, the payment form).
     *
     * @param  list<string>  $studentIds
     * @return array<string, Money>
     */
    public static function usableAdvance(array $studentIds): array
    {
        return self::nonZero(self::advanceByStudent(RefundStatus::holding())->whereIn('fee_payment_lines.student_id', $studentIds)->toBase()->get());
    }

    /**
     * advancePerStudent()'s statement, for a caller to join (`student_id`, `amount`; C12's fee status): what each
     * student's lines of payments that stand hold, less their refunds of $refunds.
     *
     * @param  list<RefundStatus>  $refunds
     * @return Builder<FeePaymentLine>
     */
    public static function advanceByStudent(array $refunds): Builder
    {
        return self::advanceLines(null, $refunds)
            ->selectRaw('fee_payment_lines.student_id, sum('.self::HELD.')::bigint as amount')
            ->groupBy('fee_payment_lines.student_id');
    }

    /**
     * $studentId's payment lines still holding advance as of $on, as Allocator::applyAdvance takes them: of payments
     * that stand (a voided payment's money is not the student's to use) and that the books hold by $on (entered on
     * or before it, so advance is never used before the journal that holds it), each with what of it is not on a
     * charge and not held by a refund not rejected or void (C10b: money asked back is never applied meanwhile). Read
     * under the caller's fee enrolment locks, it is what is held now.
     *
     * @return list<HeldAdvance>
     */
    public static function heldAdvance(string $studentId, CarbonImmutable $on): array
    {
        $rows = self::advanceLines($studentId, RefundStatus::holding())->where('fee_payments.entry_date', '<=', $on->toDateString())
            ->whereRaw(self::HELD.' > 0')
            ->selectRaw('fee_payment_lines.id, fee_payments.id as payment_id, fee_payments.received_on, ('.self::HELD.')::bigint as held')
            ->orderBy('fee_payment_lines.id')->toBase()->get();

        $held = [];
        foreach ($rows as $row) {
            /** @var object{id: string, payment_id: string, received_on: string, held: int|string} $row */
            $held[] = new HeldAdvance($row->id, $row->payment_id, CarbonImmutable::parse($row->received_on), Money::chhetrum((int) $row->held));
        }

        return $held;
    }

    /**
     * What each of $studentIds owes now that a deposit release's fees part may pay (pilot plan B2.4b, R116), the one
     * statement of it (final review A, N9): what money received on $on may place on their open charges issued by $on
     * (OpenCharge::openFor(): on a charge with a live plan discount offer, the net price less the in-time money on it,
     * so no deposit money lands in fee advance by way of a discount, N1 and review B, M12), less the advance they
     * hold as of $on (it settles those charges first), never below nothing; those owing nothing left out. The advance
     * is heldAdvance()'s lines summed, read here, or $held per student when the caller has read it under its locks
     * (ApplyAdvance::lockHeld(), HandlesDepositReleases::owedNow()). Two reads for any number of students (the
     * approvals screen's column and the release form).
     *
     * @param  list<string>  $studentIds
     * @param  array<string, Money>|null  $held
     * @return array<string, Money>
     */
    public static function owedNow(array $studentIds, CarbonImmutable $on, ?array $held = null): array
    {
        if ($studentIds === []) {
            return [];
        }
        $held ??= self::nonZero(self::advanceByStudent(RefundStatus::holding())->whereIn('fee_payment_lines.student_id', $studentIds)
            ->where('fee_payments.entry_date', '<=', $on->toDateString())->whereRaw(self::HELD.' > 0')->toBase()->get());
        $owed = [];
        foreach (self::totals(self::openCharges($studentIds, $on), $on) as $studentId => $open) {
            $advance = $held[$studentId] ?? Money::zero();
            if ($open->compare($advance) > 0) {
                $owed[$studentId] = $open->minus($advance);
            }
        }

        return $owed;
    }

    /**
     * What one payment line still holds that a refund may take (D25): its amount less its allocations in force and
     * its refunds not rejected or void; nothing for a line of a payment voided. Read under the caller's locks (the
     * student's fee enrolments and the line's payment), it is what is held now.
     */
    public static function heldOnLine(FeePaymentLine $line): Money
    {
        $held = self::advanceLines($line->student_id, RefundStatus::holding(), $line->id)
            ->selectRaw('('.self::HELD.')::bigint as held')->toBase()->value('held');

        return Money::chhetrum(is_numeric($held) ? (int) $held : 0);
    }

    /**
     * Each payment line's refunds of $statuses, summed (`fee_payment_line_id`, `refunded`). With $studentId, only that
     * student's; with $lineId, only that line's. SettlementTriggers sums the refunds holding a line the same way.
     *
     * @param  list<RefundStatus>  $statuses
     * @return Builder<FeeRefund>
     */
    public static function refundedPerLine(array $statuses, ?string $studentId = null, ?string $lineId = null): Builder
    {
        return FeeRefund::query()->whereIn('fee_refunds.status', array_column($statuses, 'value'))
            ->when($studentId, fn (Builder $rows, string $id) => $rows->where('fee_refunds.student_id', $id))
            ->when($lineId, fn (Builder $rows, string $id) => $rows->where('fee_refunds.fee_payment_line_id', $id))
            ->selectRaw('fee_refunds.fee_payment_line_id, sum(fee_refunds.amount) as refunded')
            ->groupBy('fee_refunds.fee_payment_line_id');
    }

    /**
     * Every payment line of $studentId's, newest payment first, with what the student page shows of it: what of it
     * is on charges (`allocated`), what refunds not rejected or void hold (`refunded`), whether its payment stands
     * (`standing`), and what it still holds in advance (`held`: HELD, nothing for a voided payment's line). The
     * caller adds the payment's own columns. The same statement as advanceLines(), voided payments' lines kept.
     *
     * @return Builder<FeePaymentLine>
     */
    public static function linesOf(string $studentId): Builder
    {
        return self::linesWithUse($studentId, RefundStatus::holding())
            ->orderByDesc('fee_payments.received_on')->orderByDesc('fee_payments.id')
            ->selectRaw('fee_payment_lines.id, fee_payment_lines.amount, coalesce(p.allocated, 0)::bigint as allocated, coalesce(r.refunded, 0)::bigint as refunded, ('.self::STANDING.') as standing, (case when '.self::STANDING.' then '.self::HELD.' else 0 end)::bigint as held');
    }

    /**
     * The one statement of advance (D16, design 3.6): each payment line of a payment that stands (STANDING), as
     * linesWithUse() gives it, so HELD is what it still holds.
     *
     * @param  list<RefundStatus>  $refunds
     * @return Builder<FeePaymentLine>
     */
    private static function advanceLines(?string $studentId, array $refunds, ?string $lineId = null): Builder
    {
        return self::linesWithUse($studentId, $refunds, $lineId)->whereRaw(self::STANDING);
    }

    /**
     * Each payment line, its payment joined, with what of it is on charges summed (`p.allocated`) and its refunds of
     * $refunds summed (`r.refunded`, C10b). For one student ($studentId), or one line ($lineId), only theirs are
     * summed.
     *
     * @param  list<RefundStatus>  $refunds
     * @return Builder<FeePaymentLine>
     */
    private static function linesWithUse(?string $studentId, array $refunds, ?string $lineId = null): Builder
    {
        return FeePaymentLine::query()->join('fee_payments', 'fee_payments.id', '=', 'fee_payment_lines.fee_payment_id')
            ->leftJoinSub(self::allocatedPerLine($studentId, $lineId), 'p', 'p.fee_payment_line_id', '=', 'fee_payment_lines.id')
            ->leftJoinSub(self::refundedPerLine($refunds, $studentId, $lineId), 'r', 'r.fee_payment_line_id', '=', 'fee_payment_lines.id')
            ->when($studentId, fn (Builder $lines, string $id) => $lines->where('fee_payment_lines.student_id', $id))
            ->when($lineId, fn (Builder $lines, string $id) => $lines->where('fee_payment_lines.id', $id));
    }

    /**
     * The one statement of what is owed on a charge, as SQL: each charge (`fee_charges`) with `owed`, its amount less
     * its adjustments in force and its allocations in force (SettlementTriggers sums the same). Callers add the
     * columns they need and filter it. With $studentIds, the sums are over those students' charges only (so a read
     * for one student does not sum the whole school); the caller still filters the charges themselves.
     *
     * @param  list<string>|null  $studentIds
     * @return Builder<FeeCharge>
     */
    public static function owed(?array $studentIds = null): Builder
    {
        $theirs = fn (string $column) => fn (Builder $rows) => $rows->whereIn($column, FeeCharge::query()->select('id')->whereIn('student_id', $studentIds ?? []));
        $adjusted = self::inForce()->when($studentIds !== null, $theirs('fee_charge_adjustments.fee_charge_id'))
            ->selectRaw('fee_charge_adjustments.fee_charge_id, sum(fee_charge_adjustments.amount) as adjusted')
            ->groupBy('fee_charge_adjustments.fee_charge_id');
        $allocated = self::allocationsInForce()->when($studentIds !== null, $theirs('fee_allocations.fee_charge_id'))
            ->selectRaw('fee_allocations.fee_charge_id, sum(fee_allocations.amount) as allocated')
            ->groupBy('fee_allocations.fee_charge_id');

        return FeeCharge::query()->leftJoinSub($adjusted, 'a', 'a.fee_charge_id', '=', 'fee_charges.id')
            ->leftJoinSub($allocated, 'p', 'p.fee_charge_id', '=', 'fee_charges.id')
            ->selectRaw('(fee_charges.amount - coalesce(a.adjusted, 0) - coalesce(p.allocated, 0))::bigint as owed');
    }

    /**
     * The charges $charges selects (a FeeCharge builder of `fee_charges.id`), each with what is in force on it by kind
     * (`conceded`, a plan discount with the concessions, `cancelled`, `written_off`), what is paid (`allocated`) and what is owed (`owed`): owed()'s statement
     * with the kinds apart (simplify C12 #1: fee status reads it, the in-force rule stays written once). The sums are
     * over those charges only. The caller adds its columns.
     *
     * @param  Builder<FeeCharge>  $charges
     * @return Builder<FeeCharge>
     */
    public static function chargeFigures(Builder $charges): Builder
    {
        // A plan discount counts with the concessions (pilot plan F2.2, R33).
        $kinds = [AdjustmentKind::Concession->value, AdjustmentKind::PlanDiscount->value, AdjustmentKind::Cancellation->value, AdjustmentKind::WriteOff->value];
        $adjusted = self::inForce()->whereIn('fee_charge_adjustments.fee_charge_id', (clone $charges))
            ->selectRaw('fee_charge_adjustments.fee_charge_id, sum(case when fee_charge_adjustments.kind in (?, ?) then fee_charge_adjustments.amount else 0 end) as conceded, sum(case when fee_charge_adjustments.kind = ? then fee_charge_adjustments.amount else 0 end) as cancelled, sum(case when fee_charge_adjustments.kind = ? then fee_charge_adjustments.amount else 0 end) as written_off', $kinds)
            ->groupBy('fee_charge_adjustments.fee_charge_id');
        $allocated = self::allocationsInForce()->whereIn('fee_allocations.fee_charge_id', (clone $charges))
            ->selectRaw('fee_allocations.fee_charge_id, sum(fee_allocations.amount) as allocated')
            ->groupBy('fee_allocations.fee_charge_id');

        return FeeCharge::query()->whereIn('fee_charges.id', $charges)
            ->leftJoinSub($adjusted, 'a', 'a.fee_charge_id', '=', 'fee_charges.id')
            ->leftJoinSub($allocated, 'p', 'p.fee_charge_id', '=', 'fee_charges.id')
            ->selectRaw('coalesce(a.conceded, 0) as conceded, coalesce(a.cancelled, 0) as cancelled, coalesce(a.written_off, 0) as written_off, coalesce(p.allocated, 0) as allocated, '.self::OWED.' as owed');
    }

    /**
     * Both advance figures per student in one statement (simplify C12 #3): what the books hold (`booked`: less refunds
     * paid, RefundStatus::booked()) and what the student may still use (`usable`: less every refund holding,
     * RefundStatus::holding()); advanceLines()' lines of payments that stand.
     *
     * @return Builder<FeePaymentLine>
     */
    public static function advanceFiguresByStudent(): Builder
    {
        $refunds = FeeRefund::query()->whereIn('fee_refunds.status', RefundStatus::holdingValues())
            ->selectRaw('fee_refunds.fee_payment_line_id, sum(case when fee_refunds.status in ('.implode(', ', array_fill(0, count(RefundStatus::booked()), '?')).') then fee_refunds.amount else 0 end) as booked, sum(fee_refunds.amount) as holding', array_column(RefundStatus::booked(), 'value'))
            ->groupBy('fee_refunds.fee_payment_line_id');

        return FeePaymentLine::query()->join('fee_payments', 'fee_payments.id', '=', 'fee_payment_lines.fee_payment_id')
            ->leftJoinSub(self::allocatedPerLine(), 'p', 'p.fee_payment_line_id', '=', 'fee_payment_lines.id')
            ->leftJoinSub($refunds, 'r', 'r.fee_payment_line_id', '=', 'fee_payment_lines.id')
            ->whereRaw(self::STANDING)
            ->selectRaw('fee_payment_lines.student_id, sum(fee_payment_lines.amount - coalesce(p.allocated, 0) - coalesce(r.booked, 0))::bigint as booked, sum(fee_payment_lines.amount - coalesce(p.allocated, 0) - coalesce(r.holding, 0))::bigint as usable')
            ->groupBy('fee_payment_lines.student_id');
    }

    /**
     * Each payment line's allocations in force, summed (`fee_payment_line_id`, `allocated`): what of the line is on
     * charges; the rest is advance. With $studentId, only that student's lines; with $lineId, only that line.
     *
     * @return Builder<FeeAllocation>
     */
    public static function allocatedPerLine(?string $studentId = null, ?string $lineId = null): Builder
    {
        return self::allocationsInForce()
            ->when($studentId, fn (Builder $rows, string $id) => $rows->whereIn('fee_allocations.fee_payment_line_id', FeePaymentLine::query()->select('id')->where('student_id', $id)))
            ->when($lineId, fn (Builder $rows, string $id) => $rows->where('fee_allocations.fee_payment_line_id', $id))
            ->selectRaw('fee_allocations.fee_payment_line_id, sum(fee_allocations.amount) as allocated')
            ->groupBy('fee_allocations.fee_payment_line_id');
    }

    /**
     * The adjustments in force: those reversing none, and reversed by none. The one PHP statement of it:
     * SettlementTriggers writes the same in SQL, and the two are changed together.
     *
     * @return Builder<FeeChargeAdjustment>
     */
    public static function inForce(): Builder
    {
        return FeeChargeAdjustment::query()->whereNull('fee_charge_adjustments.reverses_adjustment_id')
            ->whereNotExists(fn (QueryBuilder $reversal) => $reversal->selectRaw('1')->from('fee_charge_adjustments as r')
                ->whereColumn('r.reverses_adjustment_id', 'fee_charge_adjustments.id'));
    }

    /**
     * The allocations in force: those releasing none, and released by none. As inForce(), SettlementTriggers writes
     * the same in SQL.
     *
     * @return Builder<FeeAllocation>
     */
    public static function allocationsInForce(): Builder
    {
        return FeeAllocation::query()->whereNull('fee_allocations.releases_allocation_id')
            ->whereNotExists(fn (QueryBuilder $release) => $release->selectRaw('1')->from('fee_allocations as r')
                ->whereColumn('r.releases_allocation_id', 'fee_allocations.id'));
    }

    /**
     * Each row's `amount` (chhetrum) as Money by its `student_id`, those at nothing left out.
     *
     * @param  iterable<mixed>  $rows
     * @return array<string, Money>
     */
    private static function nonZero(iterable $rows): array
    {
        $amounts = [];
        foreach ($rows as $row) {
            /** @var object{student_id: string, amount: int|string} $row */
            $chhetrum = (int) $row->amount;
            if ($chhetrum !== 0) {
                $amounts[$row->student_id] = Money::chhetrum($chhetrum);
            }
        }

        return $amounts;
    }
}
