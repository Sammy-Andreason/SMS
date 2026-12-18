<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesDepositReleases;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SameDayRule;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use LogicException;

/**
 * Voids a release of a student's security deposit (pilot plan B2.5; spec 4.1; Review Focus 3), with a reason, in one
 * transaction. One waiting is withdrawn: nothing had posted. One approved or paid has everything it did undone:
 * - P20 reversed when it was paid, under `refund_voided` (REFUND_VOIDED), and P21 when it kept damages, under
 *   `kept_voided` (KEPT_VOIDED): two events, since both journals share the release's source key and a journal is
 *   unique on it (review I1);
 * - its "from the deposit" payment voided through VoidPayment::voidWithin(), which takes those two with it: its
 *   allocations released (the charges they paid are owed again), P22 and each P8 reversed (`voided`); a release with
 *   no fees part reverses its own journals through VoidPayment::reverseWithin(). Either way it is one sorted pass:
 *   every reversal's month locked in date order, and only then any journal number (review I7), each landing on its
 *   original's day while that month is open, else today (design 3.14).
 * Then `void` and the three void columns in one update (`void_complete`); the RF- number is kept. The receipt of the
 * payment from the deposit is never rendered (it has none, R112). Auditable writes `fees.deposit_release.voided`
 * with the reason. The student holds what the release had taken again.
 *
 * Who (allows(), plan ruling R37, tightened by ruling C-8): a waiting release is withdrawn with fees.deposit.record
 * (the accountant, who asks for releases); an approved one as a fee payment is voided (D20), on the day it was decided:
 * fees.deposit.record on that school day, fees.deposit.approve (the principal) after it; a paid one the same, only
 * when it was both decided and marked paid (`paid_at`) on that day (ruling C-15). The permission is asked again of the row under its lock, since a release approved or
 * marked paid meanwhile is the principal's once that day has passed. Before the lock only one of the two is asked for,
 * and under it a void or rejected release is refused before its permission is asked (ruling C-9): an approver who
 * retries a void is told it is voided already, not refused fees.deposit.record.
 *
 * Refused: a blank reason (`reason`, `fees.deposit.release.void.reason_required`); under the lock, a release voided
 * already (`release`, `fees.deposit.release.void.already_voided`), a rejected one, which holds nothing (`release`,
 * `fees.deposit.release.void.rejected`), and one whose payment from the deposit a fee refund holds part of (`release`,
 * `fees.deposit.release.void.refund_held`: void that refund first; R120, the trigger
 * `fee_payments_void_without_refunds` is the backstop).
 *
 * Lock order (design 5.5): the student FOR KEY SHARE, every fee enrolment of theirs FOR UPDATE, the release FOR UPDATE
 * (Concerns\HandlesDepositReleases::lockRelease()), its payment FOR UPDATE, then the months of every reversal in date
 * order (one pass), then the journal numbers.
 */
final readonly class VoidDepositRelease
{
    use HandlesDepositReleases;

    /** The source event of a paid release's P20 reversal. */
    public const string REFUND_VOIDED = 'refund_voided';

    /** The source event of the P21 reversal (damages kept). */
    public const string KEPT_VOIDED = 'kept_voided';

    public function __construct(private CurrentSchool $current, private SameDayRule $sameDay, private VoidPayment $payments) {}

    /** Whether the signed-in user may void $release now (R37): the screen asks this before it offers Void. */
    public function allows(FeeDepositRelease $release): bool
    {
        return self::refusal($release->status) === null
            && AccessContext::currentCan($this->permissionFor($release));
    }

    /** Why a release in $status cannot be voided at all, whoever asks; null while it can. */
    private static function refusal(DepositReleaseStatus $status): ?FieldError
    {
        return match ($status) {
            DepositReleaseStatus::Void => new FieldError('release', 'fees.deposit.release.void.already_voided'),
            DepositReleaseStatus::Rejected => new FieldError('release', 'fees.deposit.release.void.rejected'),
            default => null,
        };
    }

    public function handle(FeeDepositRelease $release, string $reason): void
    {
        $this->current->require();
        // Before the lock, only that the user may void some release: which permission this one needs is decided from
        // the row under the lock, after its "voided already" or rejected refusal (ruling C-9).
        AccessContext::requireAny(FeesPermission::DEPOSIT_RECORD, FeesPermission::DEPOSIT_APPROVE);
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.deposit.release.void.reason_required'));

        Transactions::run(function () use ($release, $reason): void {
            $locked = self::lockRelease($release);
            $refused = self::refusal($locked->status);
            if ($refused !== null) {
                throw $refused;
            }
            $userId = AccessContext::require($this->permissionFor($locked))->userId;
            if ($locked->status !== DepositReleaseStatus::Requested) {
                $this->undo($locked, $reason, $userId);
            }

            $locked->markVoided($userId, $reason)->forceFill(['status' => DepositReleaseStatus::Void])->withAuditReason($reason)->save();
            self::syncFrom($release, $locked);
        });
    }

    /** Every journal an approved or paid $locked made reversed, and its payment from the deposit voided, in one pass. */
    private function undo(FeeDepositRelease $locked, string $reason, string $userId): void
    {
        $own = [];
        if ($locked->status === DepositReleaseStatus::Paid) {
            $own[] = ['sourceType' => DepositRefundPaid::SOURCE_TYPE, 'sourceId' => $locked->id, 'event' => DepositRefundPaid::EVENT, 'reversalEvent' => self::REFUND_VOIDED];
        }
        if ($locked->damages_amount->isPositive()) {
            $own[] = ['sourceType' => DepositKept::SOURCE_TYPE, 'sourceId' => $locked->id, 'event' => DepositKept::EVENT, 'reversalEvent' => self::KEPT_VOIDED];
        }
        if ($locked->fee_payment_id === null) {
            $this->payments->reverseWithin($own, $reason, $userId);

            return;
        }

        $payment = FeePayment::query()->whereKey($locked->fee_payment_id)->lockForUpdate()->firstOrFail();
        if ($payment->voided_at !== null) {
            throw new LogicException("The payment from the deposit of release {$locked->id} is voided, and the release is not.");
        }
        $lineIds = array_values(FeePaymentLine::query()->where('fee_payment_id', $payment->id)->get(['id'])->map(fn (FeePaymentLine $line): string => $line->id)->all());
        if (VoidPayment::refundHeld($lineIds)) {
            throw new FieldError('release', 'fees.deposit.release.void.refund_held');
        }
        $this->payments->voidWithin($payment, $reason, $userId, $own);
    }

    /**
     * fees.deposit.record while it waits; once approved, the same-day rule (D20) on the day it was decided, and once
     * paid on the earlier of the day it was decided and the day it was marked paid (`paid_at`): fees.deposit.record on
     * that school day, for one who has it, and fees.deposit.approve otherwise (B2.5 review F1, ruling C-8: what the
     * principal approved is undone after its day only by an approver). Ruling C-15 (final review A, I1): a paid release
     * is the accountant's to void only when it was both approved and marked paid today, else marking an old approval
     * paid would let her undo it alone.
     */
    private function permissionFor(FeeDepositRelease $release): string
    {
        $decided = fn () => $release->decided_at ?? throw new LogicException('An approved or paid release has the time it was decided.');
        $since = match ($release->status) {
            DepositReleaseStatus::Paid => min($decided(), $release->paid_at ?? throw new LogicException('A paid release has the time it was marked paid.')),
            DepositReleaseStatus::Approved => $decided(),
            default => null,
        };

        return $since === null ? FeesPermission::DEPOSIT_RECORD : $this->sameDay->permission($since, FeesPermission::DEPOSIT_RECORD, FeesPermission::DEPOSIT_APPROVE);
    }
}
