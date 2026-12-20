<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesDepositReleases;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\Schema\DepositTriggers;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\FormId;
use App\Platform\Database\Transactions;
use App\Platform\Database\Violation;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Closure;
use Illuminate\Database\QueryException;

/**
 * Asks for a student's security deposit to be released (pilot plan B2.4b; spec 4.1): up to three parts, a refund to
 * the family, a part kept for damages and a part used for the student's fees, with a reason. fees.deposit.record (the
 * accountant's). It may be asked at any time, not only for a leaver (R36). It waits for the principal
 * (ApproveDepositRelease), posts nothing, and from now on holds its parts, so no other release, and no void of a
 * deposit, takes them meanwhile (Queries\DepositsHeld::available(), the trigger `fee_deposits_held`).
 *
 * Refused: a part below nothing (`<part>_amount`, `fees.deposit.release.amount_negative`, R118); all three nothing
 * (`form`, `fees.deposit.release.nothing`); a blank reason (`reason`, `fees.deposit.release.reason_required`); a
 * damages part while the school has no `fees.deposit_kept` mapping (`damages_amount`,
 * `fees.deposit.release.kept_account_missing`); and, read under the locks, in this order: parts that add up to more
 * than the student holds now, counting every release that still holds (`form`, `fees.deposit.release.more_than_held`;
 * the trigger is the backstop, answered the same way); another release of the student still waiting (`form`,
 * `fees.deposit.release.open_request`: one at a time); a fees part above what the student owes now (`fees_amount`,
 * `fees.deposit.release.more_than_owed`; R27, R116); and, where the school has its no-due rule on
 * (`fees.deposit.refund_needs_no_dues`), a refund part while the student would still owe fees after the fees part
 * (`refund_amount`, `fees.deposit.release.fees_owed`, saying what is owed).
 *
 * Idempotent by the form's id (design 5.3, Platform\Database\FormId), as RequestRefund: a resent save returns the
 * release saved under it; another submission under the id is `form`, `fees.deposit.release.changed`; an id no UUID,
 * or one another school holds, `form`, `fees.deposit.release.id_invalid`. Locks (Concerns\LocksStudentFees::lockStudent()):
 * the student FOR KEY SHARE, then every fee enrolment of theirs FOR UPDATE (two requests for one student at once are
 * taken one at a time, and the second sees the first).
 */
final readonly class RequestDepositRelease
{
    use HandlesDepositReleases;

    public function __construct(private CurrentSchool $current, private SchoolClock $clock, private ChartAccounts $chart) {}

    public function handle(string $studentId, Money $refund, Money $damages, Money $fees, string $reason, ?string $id = null): FeeDepositRelease
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::DEPOSIT_RECORD)->userId;
        $invalid = new FieldError('form', 'fees.deposit.release.id_invalid');
        $id = FormId::newOrValid($id, $invalid);
        foreach (['refund_amount' => $refund, 'damages_amount' => $damages, 'fees_amount' => $fees] as $field => $part) {
            if ($part->chhetrum < 0) {
                throw new FieldError($field, 'fees.deposit.release.amount_negative');
            }
        }
        if ($refund->isZero() && $damages->isZero() && $fees->isZero()) {
            throw new FieldError('form', 'fees.deposit.release.nothing');
        }
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.deposit.release.reason_required'));
        if (! $damages->isZero() && $this->chart->idForMapping(DepositKept::INCOME) === null) {
            throw new FieldError('damages_amount', 'fees.deposit.release.kept_account_missing');
        }
        $same = fn (FeeDepositRelease $release): bool => [$release->student_id, $release->refund_amount->chhetrum, $release->damages_amount->chhetrum, $release->fees_amount->chhetrum, $release->reason]
            === [$studentId, $refund->chhetrum, $damages->chhetrum, $fees->chhetrum, $reason];
        $changed = new FieldError('form', 'fees.deposit.release.changed');

        try {
            return Transactions::run(fn (): FeeDepositRelease => $this->write($studentId, $refund, $damages, $fees, $reason, $id, $userId, $same, $changed));
        } catch (QueryException $e) {
            return FormId::answer($e, FeeDepositRelease::query(), $id, $same, $changed, $invalid) ?? throw match (true) {
                Violation::is($e, DepositTriggers::HELD) => new FieldError('form', 'fees.deposit.release.more_than_held'),
                default => $e,
            };
        }
    }

    /** @param  Closure(FeeDepositRelease): bool  $same */
    private function write(string $studentId, Money $refund, Money $damages, Money $fees, string $reason, string $id, string $userId, Closure $same, FieldError $changed): FeeDepositRelease
    {
        self::lockStudent($studentId);
        $existing = FormId::find(FeeDepositRelease::query(), $id, $same, $changed);
        if ($existing !== null) {
            return $existing;
        }
        $today = $this->clock->today();
        if (Money::sum([$refund, $damages, $fees])->compare(DepositsHeld::available($studentId)) > 0) {
            throw new FieldError('form', 'fees.deposit.release.more_than_held');
        }
        if (FeeDepositRelease::query()->where('student_id', $studentId)->where('status', DepositReleaseStatus::Requested)->exists()) {
            throw new FieldError('form', 'fees.deposit.release.open_request');
        }
        $owed = self::owedNow($studentId, $today);
        if ($fees->compare($owed) > 0) {
            throw new FieldError('fees_amount', 'fees.deposit.release.more_than_owed');
        }
        $left = self::duesLeft($refund, $fees, $owed);
        if ($left !== null) {
            throw new FieldError('refund_amount', 'fees.deposit.release.fees_owed', $left);
        }

        $release = (new FeeDepositRelease)->forceFill([
            'id' => $id,
            'student_id' => $studentId,
            'refund_amount' => $refund,
            'damages_amount' => $damages,
            'fees_amount' => $fees,
            'reason' => $reason,
            'status' => DepositReleaseStatus::Requested,
            'requested_on' => $today->toDateString(),
            'submitted_by_user_id' => $userId,
            'submitted_at' => now(),
        ]);
        $release->save();

        return $release;
    }
}
