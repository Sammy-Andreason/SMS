<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\Calculation\HeldAdvance;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Support\DepositNumbers;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use Carbon\CarbonImmutable;

/**
 * What the deposit release Actions share (pilot plan B2.4b; design 5.5's lock order, as the deposits', LocksStudentFees):
 * - lockStudent() (LocksStudentFees): a new release's student and their fee enrolments, a student the school does not
 *   have refused (`student_id`, `fees.deposit.student_not_enrolled`).
 * - lockRelease(): an existing release's student and fee enrolments as above, then the release FOR UPDATE (step 6's
 *   documents), read again (MarkDepositReleasePaid, VoidDepositRelease; B2.5).
 * - syncFrom(): the caller's model given the locked row's attributes, as HandlesRefunds does.
 * - waitingRelease(): lockRelease(), then the guard asked (never its maker, D34), and refused unless it still waits
 *   (`decision`, `fees.deposit.release.not_requested`: a second click, or another approver first).
 * - owedNow(): what a fees part may be (R27, R116): Outstanding::owedNow(), the one statement of it (N9), with the
 *   advance read under the locks when the caller has it.
 * - duesLeft(): the school's no-due rule for a part paid back, when it is asked and again when it is approved.
 */
trait HandlesDepositReleases
{
    use LocksStudentFees;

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
        self::lockStudentRows($release->student_id);

        return FeeDepositRelease::query()->lockForUpdate()->findOrFail($release->id);
    }

    private static function syncFrom(FeeDepositRelease $release, FeeDepositRelease $locked): void
    {
        $release->setRawAttributes($locked->getAttributes(), true);
    }

    /**
     * The school's no-due rule (`fees.deposit.refund_needs_no_dues`, off by default; the pilot accountant's answers 10
     * and 12): a release that pays any of the deposit back ($refund above nothing) is refused while the student would
     * still owe fees once its own fees part is taken ($owed, as owedNow() gives it, less $fees). Null when the release
     * may go on; else the refusal's placeholders, what is owed now (`owed`) and what the release would leave owed
     * (`left`), for the caller's FieldError. A release with no refund part (damages, fees) is never refused by it.
     *
     * @return array{owed: string, left: string}|null
     */
    private static function duesLeft(Money $refund, Money $fees, Money $owed): ?array
    {
        if ($refund->isPositive() && $owed->compare($fees) > 0 && app(Settings::class)->bool(DepositNumbers::REFUND_NEEDS_NO_DUES_SETTING)) {
            return ['owed' => $owed->format(), 'left' => $owed->minus($fees)->format()];
        }

        return null;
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
        $advance = $held === null ? null : [$studentId => Money::sum(array_map(fn (HeldAdvance $line): Money => $line->held, $held))];

        return Outstanding::owedNow([$studentId], $on, $advance)[$studentId] ?? Money::zero();
    }
}
