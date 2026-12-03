<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries\Schema;

use App\Modules\Fees\RefundStatus;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;

/**
 * "A charge is never settled beyond its amount" and "a payment line is never used beyond its amount" (design 5.2),
 * which only Fees needs, so they live here and not as Blueprint macros (plan, Raw SQL). The fee_charge_adjustments
 * and fee_allocations migrations install them through Platform\Database\Triggers.
 *
 * What settles a charge is its adjustments in force (reversing none, reversed by none) and its allocations in force
 * (releasing none, released by none). Queries\Outstanding::inForce() and allocationsInForce() are the same in PHP
 * (what is owed is computed from them): the two are changed together. Every Action checks first, for a clean message;
 * these are the backstops. None is deferred: a cancellation that reverses a concession first (design 4.4) is checked
 * at each step. What uses a payment line is its allocations in force and its refunds holding it (C10b: not rejected
 * or void), so advance = the line's amount less both (design 3.6); Outstanding::advanceLines() is the same in PHP.
 */
final class SettlementTriggers
{
    /** The trigger on fee_charge_adjustments that keeps what settles a charge within its amount. */
    public const string NOT_OVER_SETTLED = 'fee_charge_adjustments_not_over_settled';

    /** The trigger on fee_allocations that keeps what settles a charge within its amount. */
    public const string ALLOCATION_NOT_OVER_SETTLED = 'fee_allocations_not_over_settled';

    /** The trigger on fee_allocations that keeps what uses a payment line within its amount. */
    public const string WITHIN_LINE = 'fee_allocations_within_line';

    /** The trigger on fee_refunds that keeps what uses a payment line within its amount (C10b). */
    public const string REFUND_WITHIN_LINE = 'fee_refunds_within_line';

    /** The name fee_refunds_within_line raises a refund of a voided payment under (C10b fix round 1, M5). */
    public const string REFUND_OF_STANDING_PAYMENT = 'fee_refunds_of_standing_payment';

    /** The trigger on fee_payments that refuses voiding a payment while a refund holds part of its lines (C10b). */
    public const string VOID_WITHOUT_REFUNDS = 'fee_payments_void_without_refunds';

    /**
     * After an adjustment is inserted: the charge's fee enrolment is locked FOR UPDATE (the row every money Action
     * locks first, design 5.5 step 4; a charge cannot be locked by the app role, plan Global Constraints), then the
     * adjustments in force on the charge and its allocations in force add up to no more than its amount. A charge with
     * no fee enrolment fails closed: every charge writer makes one first (plan Phase C), so the lock always has a
     * row. A charge it cannot see (another school's) is left to the foreign key and RLS. Without $withAllocations
     * (before fee_allocations exists: the allocations migration's down()), the adjustments alone, as C6 built it.
     */
    public static function createAdjustmentCheck(bool $withAllocations = true): void
    {
        Triggers::install('fee_charge_adjustments', self::NOT_OVER_SETTLED, 'after insert', self::chargeCheck(self::NOT_OVER_SETTLED, 'adjusted', $withAllocations));
    }

    /**
     * After an allocation is inserted, two checks, in the order their names give: first the charge (as for an
     * adjustment, its fee enrolment locked FOR UPDATE, then its adjustments and allocations in force within its
     * amount), then the payment line (lockedLine(), withinLine(): its payment locked FOR UPDATE, design 5.5 step 6, then what uses
     * the line within its amount). Without $withRefunds (before fee_refunds exists: the refunds migration's down()),
     * the allocations alone, as C7a built it.
     */
    public static function createAllocationChecks(bool $withRefunds = true): void
    {
        Triggers::install('fee_allocations', self::ALLOCATION_NOT_OVER_SETTLED, 'after insert', self::chargeCheck(self::ALLOCATION_NOT_OVER_SETTLED, 'allocated to', true));
        Triggers::install('fee_allocations', self::WITHIN_LINE, 'after insert', 'declare
                line record;
                payment record;
                used bigint;
                refunded bigint;
            begin
                '.self::lockedLine().'
                '.self::withinLine(self::WITHIN_LINE, $withRefunds).'
                return null;
            end');
    }

    /**
     * C10b's refunds (design 3.6, 5.2): a refund that holds its part of a line (RefundStatus::holding(): not rejected
     * or void), when it is written or moves, is checked as an allocation is (REFUND_WITHIN_LINE: its payment locked
     * FOR UPDATE, then the line's allocations in force and refunds holding within its amount), and is of a payment
     * that stands (raised as REFUND_OF_STANDING_PAYMENT, fix round 1 M5: its own name, so an Action answers it apart).
     * A move to rejected or void frees the line and is not checked. And a payment is voided only while no refund holds part of its lines (VOID_WITHOUT_REFUNDS, on
     * fee_payments: VoidPayment refuses first, under the same payment lock).
     */
    public static function createRefundChecks(): void
    {
        $voided = BlueprintMacros::raiseFor(self::REFUND_OF_STANDING_PAYMENT.': a refund is of a payment that stands', 'check_violation');
        Triggers::install('fee_refunds', self::REFUND_WITHIN_LINE, 'after insert or update', 'declare
                line record;
                payment record;
                used bigint;
                refunded bigint;
            begin
                if not (new.status in ('.self::holdingList().')) then
                    return null;
                end if;
                '.self::lockedLine().'
                if payment.voided_at is not null then
                    '.$voided.'
                end if;
                '.self::withinLine(self::REFUND_WITHIN_LINE, true).'
                return null;
            end');

        $held = BlueprintMacros::raiseFor(self::VOID_WITHOUT_REFUNDS.': a payment is voided only while no refund holds part of its lines', 'check_violation');
        Triggers::install('fee_payments', self::VOID_WITHOUT_REFUNDS, 'after update of voided_at', 'begin
                if old.voided_at is null and new.voided_at is not null and exists (select 1 from fee_refunds r
                    join fee_payment_lines l on l.id = r.fee_payment_line_id and l.school_id = r.school_id
                    where l.fee_payment_id = new.id and l.school_id = new.school_id and '.self::refundHolding().') then
                    '.$held.'
                end if;
                return null;
            end');
    }

    /** Removes what createRefundChecks() installed outside fee_refunds (the refunds migration's down()). */
    public static function dropRefundChecks(): void
    {
        Triggers::drop('fee_payments', self::VOID_WITHOUT_REFUNDS);
    }

    /**
     * A line check's start (into `line` and `payment`): the line read, a line it cannot see left to the foreign key
     * and RLS, then its payment locked FOR UPDATE (design 5.5 step 6, so two writers of one line are taken one at a
     * time).
     */
    private static function lockedLine(): string
    {
        return 'select l.fee_payment_id, l.amount into line from fee_payment_lines l where l.id = new.fee_payment_line_id and l.school_id = new.school_id;
                if not found then
                    return null;
                end if;
                select p.voided_at into payment from fee_payments p where p.id = line.fee_payment_id and p.school_id = new.school_id for update;';
    }

    /**
     * What uses the line within its amount, raised as $name: its allocations in force and, $withRefunds, its refunds
     * holding it. Without refunds only for the refunds migration's down(), which puts C7a's body back once
     * fee_refunds is gone (a body naming the table would then fail at run time).
     */
    private static function withinLine(string $name, bool $withRefunds): string
    {
        $refunded = $withRefunds
            ? 'select coalesce(sum(r.amount), 0) into refunded from fee_refunds r
                    where r.fee_payment_line_id = new.fee_payment_line_id and r.school_id = new.school_id and '.self::refundHolding().';'
            : 'refunded := 0;';

        return 'select coalesce(sum(a.amount), 0) into used from fee_allocations a
                    where a.fee_payment_line_id = new.fee_payment_line_id and a.school_id = new.school_id and '.self::allocationInForce().';
                '.$refunded.'
                if used + refunded > line.amount then
                    '.BlueprintMacros::raiseFor("{$name}: a payment line is never used beyond its amount", 'check_violation').'
                end if;';
    }

    /** A refund `r` that holds its part of a line (RefundStatus::holding(); Queries\Outstanding::refundedPerLine). */
    private static function refundHolding(): string
    {
        return 'r.status in ('.self::holdingList().')';
    }

    private static function holdingList(): string
    {
        return implode(', ', array_map(BlueprintMacros::sqlLiteral(...), RefundStatus::holdingValues()));
    }

    /** The body of a charge's check named $name, for a row that $verb the charge ("adjusted": a charge is adjusted only with its fee enrolment). */
    private static function chargeCheck(string $name, string $verb, bool $withAllocations): string
    {
        $over = BlueprintMacros::raiseFor("{$name}: a charge is never settled beyond its amount", 'check_violation');
        $unlocked = BlueprintMacros::raiseFor("{$name}: a charge is {$verb} only with its fee enrolment", 'check_violation');
        $allocated = $withAllocations
            ? 'select coalesce(sum(a.amount), 0) into allocated from fee_allocations a
                    where a.fee_charge_id = new.fee_charge_id and a.school_id = new.school_id and '.self::allocationInForce().';'
            : 'allocated := 0;';

        return "declare
                charge record;
                adjusted bigint;
                allocated bigint;
            begin
                select c.enrolment_id, c.amount into charge from fee_charges c where c.id = new.fee_charge_id and c.school_id = new.school_id;
                if not found then
                    return null;
                end if;
                perform 1 from fee_enrolments fe where fe.enrolment_id = charge.enrolment_id and fe.school_id = new.school_id for update;
                if not found then
                    {$unlocked}
                end if;
                select coalesce(sum(j.amount), 0) into adjusted from fee_charge_adjustments j
                    where j.fee_charge_id = new.fee_charge_id and j.school_id = new.school_id and j.reverses_adjustment_id is null
                        and not exists (select 1 from fee_charge_adjustments r where r.reverses_adjustment_id = j.id and r.school_id = j.school_id);
                {$allocated}
                if adjusted + allocated > charge.amount then
                    {$over}
                end if;
                return null;
            end";
    }

    /** An allocation `a` in force: it releases none, and none releases it (Queries\Outstanding::allocationsInForce). */
    private static function allocationInForce(): string
    {
        return 'a.releases_allocation_id is null and not exists (select 1 from fee_allocations r where r.releases_allocation_id = a.id and r.school_id = a.school_id)';
    }
}
