<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries\Schema;

use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;

/**
 * "A charge is never settled beyond its amount" (design 5.2), which only Fees needs, so it lives here and not as a
 * Blueprint macro (plan, Raw SQL). The fee_charge_adjustments migration installs it through Platform\Database\Triggers;
 * C7a adds the allocations in force to the same sum.
 */
final class SettlementTriggers
{
    /** The trigger on fee_charge_adjustments that keeps a charge's adjustments in force within its amount. */
    public const string NOT_OVER_SETTLED = 'fee_charge_adjustments_not_over_settled';

    /**
     * After an adjustment is inserted: the charge's fee enrolment is locked FOR UPDATE (the row every money Action
     * locks first, design 5.5 step 4; a charge cannot be locked by the app role, plan Global Constraints), then the
     * adjustments in force on the charge (those reversing none, and reversed by none) add up to no more than its
     * amount. A charge with no fee enrolment fails closed: every charge writer makes one first (plan Phase C), so the
     * lock always has a row. A charge it cannot see (another school's) is left to the foreign key and RLS. Every
     * Action checks first, for a clean message; this is the backstop. Not deferred: a cancellation that reverses a
     * concession first (design 4.4) is checked at each step.
     */
    public static function createAdjustmentCheck(): void
    {
        $name = self::NOT_OVER_SETTLED;
        $over = BlueprintMacros::raiseFor("{$name}: a charge is never settled beyond its amount", 'check_violation');
        $unlocked = BlueprintMacros::raiseFor("{$name}: a charge is adjusted only with its fee enrolment", 'check_violation');

        Triggers::install('fee_charge_adjustments', $name, 'after insert', "declare
                charge record;
                settled bigint;
            begin
                select c.enrolment_id, c.amount into charge from fee_charges c where c.id = new.fee_charge_id and c.school_id = new.school_id;
                if not found then
                    return null;
                end if;
                perform 1 from fee_enrolments fe where fe.enrolment_id = charge.enrolment_id and fe.school_id = new.school_id for update;
                if not found then
                    {$unlocked}
                end if;
                select coalesce(sum(a.amount), 0) into settled from fee_charge_adjustments a
                    where a.fee_charge_id = new.fee_charge_id and a.school_id = new.school_id and a.reverses_adjustment_id is null
                        and not exists (select 1 from fee_charge_adjustments r where r.reverses_adjustment_id = a.id and r.school_id = a.school_id);
                if settled > charge.amount then
                    {$over}
                end if;
                return null;
            end");
    }
}
