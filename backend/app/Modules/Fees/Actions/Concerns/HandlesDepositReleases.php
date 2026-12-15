<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Calculation\HeldAdvance;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Queries\FeeEnrolmentLocks;
use App\Modules\Fees\Queries\Outstanding;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What the deposit release Actions share (pilot plan B2.4b; design 5.5's lock order, as the deposits', HandlesDeposits):
 * - lockStudentOf(): a new release's student FOR KEY SHARE, then every fee enrolment of theirs FOR UPDATE (step 4: it
 *   serialises all fee work for the student, a deposit's void and another release included). A student the school
 *   does not have is refused (`student_id`, `fees.deposit.student_not_enrolled`).
 * - lockRelease(): an existing release's student and fee enrolments as above, then the release FOR UPDATE (step 6's
 *   documents), read again (MarkDepositReleasePaid, VoidDepositRelease; B2.5).
 * - waitingRelease(): lockRelease(), then the guard asked (never its maker, D34), and refused unless it still waits
 *   (`decision`, `fees.deposit.release.not_requested`: a second click, or another approver first).
 * - owedNow(): what a fees part may be (R27, R116): the student's open charges issued by the day, less the advance
 *   they already hold, which settles those charges first.
 */
trait HandlesDepositReleases
{
    private static function lockStudentOf(string $studentId): void
    {
        if (! Str::isUuid($studentId) || FeeEnrolmentLocks::students([$studentId]) === []) {
            throw new FieldError('student_id', 'fees.deposit.student_not_enrolled');
        }
        FeeEnrolmentLocks::feeEnrolmentsOf([$studentId]);
    }

    private static function waitingRelease(ApprovalGuard $guard, FeeDepositRelease $release): FeeDepositRelease
    {
        $locked = self::lockRelease($release);
        $guard->assertMayDecide($locked);
        if ($locked->status !== DepositReleaseStatus::Requested) {
            throw new FieldError('decision', 'fees.deposit.release.not_requested');
        }

        return $locked;
    }

    /** $release's student FOR KEY SHARE, every fee enrolment of theirs FOR UPDATE, then the release FOR UPDATE, read again. */
    private static function lockRelease(FeeDepositRelease $release): FeeDepositRelease
    {
        // A release's student never changes (approvable's decides), so it is read before the locks.
        FeeEnrolmentLocks::students([$release->student_id]);
        FeeEnrolmentLocks::feeEnrolmentsOf([$release->student_id]);

        return FeeDepositRelease::query()->lockForUpdate()->findOrFail($release->id);
    }

    /**
     * What $studentId owes now that a fees part may pay: their open charges issued by $on, less what they hold in
     * advance as of $on, never below nothing. $held: Outstanding::heldAdvance()'s answer when the caller has it already
     * (ApplyAdvance::lockHeld()). Read under the student's locks.
     *
     * @param  list<HeldAdvance>|null  $held
     */
    private static function owedNow(string $studentId, CarbonImmutable $on, ?array $held = null): Money
    {
        if ($held === null) {
            return Outstanding::owedNow([$studentId], $on)[$studentId] ?? Money::zero();
        }
        $owed = Outstanding::totals(Outstanding::openCharges([$studentId], $on))[$studentId] ?? Money::zero();
        $advance = Money::sum(array_map(fn (HeldAdvance $line): Money => $line->held, $held));

        return $owed->compare($advance) > 0 ? $owed->minus($advance) : Money::zero();
    }
}
