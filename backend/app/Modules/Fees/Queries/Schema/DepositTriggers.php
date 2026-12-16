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

    /** The trigger that keeps a void release from being marked paid after it was voided (B2.5 review F2a). */
    public const string PAID_AFTER_VOID = 'fee_deposit_releases_paid_after_void';

    /**
     * A release voided before it was ever paid is never paid afterwards: on a row already void, the six paid columns
     * (which the freeze lets be set once, and `paid_as_marked` lets stand on a void row, paid before it was voided)
     * cannot be written. MarkDepositReleasePaid refuses first (`not_approved`); this is the backstop.
     */
    public static function createPaidAfterVoidCheck(): void
    {
        $columns = ['paid_on', 'paid_at', 'method', 'paid_from_account_id', 'reference', 'refund_no'];
        $new = implode(', ', array_map(fn (string $column): string => "new.{$column}", $columns));
        $old = implode(', ', array_map(fn (string $column): string => "old.{$column}", $columns));

        Triggers::install('fee_deposit_releases', self::PAID_AFTER_VOID, 'before update', 'begin
                '.Triggers::checks([["old.voided_at is not null and ({$new}) is distinct from ({$old})", self::PAID_AFTER_VOID.': a void release of a security deposit is never marked paid']]).'
                return new;
            end');
    }

    public static function dropPaidAfterVoidCheck(): void
    {
        Triggers::drop('fee_deposit_releases', self::PAID_AFTER_VOID);
    }

    /** Removes the check from fee_deposits (the releases' migration's down(); the releases' table takes its own). */
    public static function dropHeldCheck(): void
    {
        Triggers::drop('fee_deposits', self::HELD);
    }
}
