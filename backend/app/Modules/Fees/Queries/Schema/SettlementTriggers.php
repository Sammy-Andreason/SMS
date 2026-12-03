<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries\Schema;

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
 * at each step.
 */
final class SettlementTriggers
{
    /** The trigger on fee_charge_adjustments that keeps what settles a charge within its amount. */
    public const string NOT_OVER_SETTLED = 'fee_charge_adjustments_not_over_settled';

    /** The trigger on fee_allocations that keeps what settles a charge within its amount. */
    public const string ALLOCATION_NOT_OVER_SETTLED = 'fee_allocations_not_over_settled';

    /** The trigger on fee_allocations that keeps a payment line's allocations in force within its amount. */
    public const string WITHIN_LINE = 'fee_allocations_within_line';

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
     * amount), then the payment line (its payment locked FOR UPDATE, design 5.5 step 6, so two writers of one line's
     * allocations are taken one at a time, then its allocations in force within its amount; refunds join in C10b). A
     * line it cannot see is left to the foreign key and RLS.
     */
    public static function createAllocationChecks(): void
    {
        Triggers::install('fee_allocations', self::ALLOCATION_NOT_OVER_SETTLED, 'after insert', self::chargeCheck(self::ALLOCATION_NOT_OVER_SETTLED, 'allocated to', true));

        $name = self::WITHIN_LINE;
        $over = BlueprintMacros::raiseFor("{$name}: a payment line is never used beyond its amount", 'check_violation');
        Triggers::install('fee_allocations', $name, 'after insert', 'declare
                line record;
                used bigint;
            begin
                select l.fee_payment_id, l.amount into line from fee_payment_lines l where l.id = new.fee_payment_line_id and l.school_id = new.school_id;
                if not found then
                    return null;
                end if;
                perform 1 from fee_payments p where p.id = line.fee_payment_id and p.school_id = new.school_id for update;
                select coalesce(sum(a.amount), 0) into used from fee_allocations a
                    where a.fee_payment_line_id = new.fee_payment_line_id and a.school_id = new.school_id and '.self::allocationInForce().';
                if used > line.amount then
                    '.$over.'
                end if;
                return null;
            end');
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
