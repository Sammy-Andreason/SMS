<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries\Schema;

use App\Modules\Fees\DepositReleaseStatus;
use App\Platform\Database\BlueprintMacros;
use App\Platform\Database\Triggers;

/**
 * "A student's security deposit is never given back, kept or used beyond what is held" (pilot plan B2.4b; Review
 * Focus 3), the database's statement of it: for the row's student, the deposits not voided less every part of the
 * releases that hold (DepositReleaseStatus::holding(): requested, approved, paid) is never below nothing. Checked after
 * a release is written or moves, and after a deposit changes (its void). The Actions check first, for a clean
 * message (RequestDepositRelease, VoidDeposit, through Queries\DepositsHeld::available(), the same sum); this is the
 * backstop.
 *
 * It first locks the student's fee enrolments FOR UPDATE (design 5.5 step 4, the lock every Action of the student
 * takes first; as SettlementTriggers' charge check), so a writer that skipped the Action's locks still queues behind
 * one that holds them, and sums what that one committed. A student with no fee enrolment has nothing to lock: the sum
 * is still checked.
 */
final class DepositTriggers
{
    /** The trigger, on fee_deposit_releases and fee_deposits, raised as `restrict_violation` under this name. */
    public const string HELD = 'fee_deposits_held';

    public static function createHeldCheck(): void
    {
        $holding = implode(', ', array_map(BlueprintMacros::sqlLiteral(...), DepositReleaseStatus::holdingValues()));
        $raise = BlueprintMacros::raiseFor(self::HELD.': a student\'s security deposit is never released beyond what is held', 'restrict_violation');
        $body = "declare
                held bigint;
                released bigint;
            begin
                perform 1 from fee_enrolments fe join enrolments e on e.id = fe.enrolment_id and e.school_id = fe.school_id
                    where e.student_id = new.student_id and fe.school_id = new.school_id order by fe.id for update of fe;
                select coalesce(sum(d.amount), 0) into held from fee_deposits d
                    where d.student_id = new.student_id and d.school_id = new.school_id and d.voided_at is null;
                select coalesce(sum(r.refund_amount + r.damages_amount + r.fees_amount), 0) into released from fee_deposit_releases r
                    where r.student_id = new.student_id and r.school_id = new.school_id and r.status in ({$holding});
                if held - released < 0 then
                    {$raise}
                end if;
                return null;
            end";

        Triggers::install('fee_deposit_releases', self::HELD, 'after insert or update', $body);
        Triggers::install('fee_deposits', self::HELD, 'after update', $body);
    }

    /** Removes the check from fee_deposits (the releases' migration's down(); the releases' table takes its own). */
    public static function dropHeldCheck(): void
    {
        Triggers::drop('fee_deposits', self::HELD);
    }
}
