<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\HandlesRefunds;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Voids a refund (design 3.14, 6.4), with a reason, in one transaction: one waiting or approved is withdrawn (nothing
 * had posted), and one paid has its journal (P10, `fees.refund`, its id, `paid`) reversed under `voided` by
 * Poster::reverseSource(), landing on the day it was paid while that month is open when the lock is taken, else today
 * (design 3.14). Its part of the line is the student's advance again. The void columns and the status go in one UPDATE
 * (`void_complete`); the voucher number is kept. fees.refund.request (the accountant's, decision C10b: the one who marks it paid corrects it; a new
 * refund of the advance returned needs the principal again). Auditable writes `fees.refund.voided` with the reason.
 *
 * Refused: a blank reason (`reason`, `fees.refund.void.reason_required`), a refund voided already (`refund`,
 * `fees.refund.void.already_voided`) and a rejected one, which holds nothing (`refund`, `fees.refund.void.rejected`),
 * both found under the lock. Locks: Concerns\HandlesRefunds::lockRefund(), then the landing month, then the journal
 * number.
 */
final readonly class VoidRefund
{
    use HandlesRefunds;

    /** The source event of a paid refund's reversal. */
    public const string EVENT = 'voided';

    public function __construct(private CurrentSchool $current, private Poster $poster) {}

    public function handle(FeeRefund $refund, string $reason): void
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::REFUND_REQUEST)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'fees.refund.void.reason_required'));

        Transactions::run(function () use ($refund, $reason, $userId): void {
            $locked = self::lockRefund($refund);
            $refused = [
                RefundStatus::Void->value => new FieldError('refund', 'fees.refund.void.already_voided'),
                RefundStatus::Rejected->value => new FieldError('refund', 'fees.refund.void.rejected'),
            ][$locked->status->value] ?? null;
            if ($refused !== null) {
                throw $refused;
            }
            if ($locked->status === RefundStatus::Paid) {
                $this->poster->reverseSource(RefundPaid::SOURCE_TYPE, $locked->id, RefundPaid::EVENT, $reason, self::EVENT);
            }

            $locked->markVoided($userId, $reason)->forceFill(['status' => RefundStatus::Void])->withAuditReason($reason)->save();
            self::syncFrom($refund, $locked);
        });
    }
}
