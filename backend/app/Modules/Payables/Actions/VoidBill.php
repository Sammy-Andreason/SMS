<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Payables\Actions\Concerns\LocksBills;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

/**
 * Voids a supplier's bill, with a reason (design 3.14; plan E2b, A4). Who, by what the bill is when it is locked
 * (decide(), the one rule, which allows() asks too):
 * - approved (posted; an opening bill too): a holder of its tier's permission (payables.bill.approve, or
 *   payables.bill.approve_high for a high bill: pilot plan B1.1, asked under the bill's lock) who is none of its makers
 *   (Bill::makers(): its author, every editor, its submitter; `decision|approvals.refused.maker`), since a void moves
 *   money as an approval does. Its P11 (or P12) journal is reversed under `voided`, dated the journal's day while its
 *   month is open, else today (design 3.14, A4, as VoidPayment; for an opening bill once the switch-over month is
 *   closed too, ruling I1); today's month closed too is `entry_date|ledger.period_closed`.
 * - waiting for the principal, or a draft (nothing posted): withdrawn by one of its own makers holding
 *   payables.bill.manage (`form|payables.bill.not_your_bill` for anyone else); nothing posts.
 * - rejected or void already: never (`form|payables.bill.not_voidable`).
 * An approved bill a payment that stands is allocated to is refused (`bill|payables.bill.void.paid`, E3): that payment
 * is voided first (VoidBillPayment), so Void is not offered on a paid bill.
 * A reason is required (`reason|payables.bill.void_reason_required`). The status and the three void columns are set in
 * one UPDATE (`void_complete`); Auditable writes `payables.bill.voided` with the reason.
 *
 * Locks (plan lock order, Concerns\LocksBills): the supplier FOR UPDATE (so no payment of theirs is recorded or voided
 * meanwhile), the bill FOR UPDATE, then the Poster's (the reversal's month, held by Poster::reverseSource()).
 */
final readonly class VoidBill
{
    use LocksBills;

    /** The source event of a void's reversal. */
    public const string EVENT = BillApproved::VOID_EVENT;

    public function __construct(private CurrentSchool $current, private Periods $periods, private Poster $poster, private SourceJournals $journals) {}

    /**
     * Whether the signed-in user may void $bill as it stands now, and it would go through (review m4): decide() lets
     * them, and an approved bill's reversal has an open month to land in. The bill page asks before it offers Void.
     */
    public function allows(Bill $bill): bool
    {
        $access = AccessContext::current();
        if ($access === null) {
            return false;
        }
        try {
            $reverses = self::decide($bill, $access);
        } catch (FieldError|AuthorizationException) {
            return false;
        }

        return ! $reverses || $this->periods->isOpen($this->reversalDay($bill));
    }

    public function handle(Bill $bill, ?string $reason): Bill
    {
        // The door takes a decider of either tier (pilot plan B1.1): the bill's own tier is asked under its lock (decide()).
        $access = AccessContext::requireAny(PayablesPermission::BILL_MANAGE, ...BillApprovalTier::permissions());
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'payables.bill.void_reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($bill, $access, $reason): Bill {
            $locked = self::lockBill($bill);
            if (self::decide($locked, $access)) {
                $this->poster->reverseSource(BillApproved::SOURCE_TYPE, $locked->id, BillApproved::EVENT, $reason, self::EVENT);
            }

            $locked->markVoided($access->userId, $reason)->forceFill(['status' => BillStatus::Void])->withAuditReason($reason)->save();
            self::sync($bill, $locked);

            return $locked;
        });
    }

    /**
     * Whether $access may void $bill as it stands, and how: true for a void that reverses its journal (an approved
     * bill), false for a withdrawal that posts nothing (a draft, or one waiting); refused otherwise.
     *
     * @throws FieldError|AuthorizationException
     */
    private static function decide(Bill $bill, AccessContext $access): bool
    {
        $maker = in_array($access->userId, $bill->makers(), true);

        switch ($bill->status) {
            case BillStatus::Approved:
                if (! $access->can($bill->approval_tier->permission())) {
                    throw new AuthorizationException;
                }
                if ($maker) {
                    throw new ApprovalRefused(ApprovalRefused::MAKER);
                }
                // A payment that stands on it is voided first (E3): the bill is paid, and voiding it would leave the
                // supplier's payable debited for a bill no longer owed (BillTriggers::voidUnpaid is the backstop).
                if (BillReads::isPaid($bill)) {
                    throw new FieldError('bill', 'payables.bill.void.paid');
                }

                return true;
            case BillStatus::Draft:
            case BillStatus::Submitted:
                if (! $access->can(PayablesPermission::BILL_MANAGE)) {
                    throw new AuthorizationException;
                }
                if (! $maker) {
                    throw new FieldError('form', 'payables.bill.not_your_bill');
                }

                return false;
            default:
                throw new FieldError('form', 'payables.bill.not_voidable');
        }
    }

    /**
     * The day $bill's reversal would land if voided now (a plain read, for the page's question): its journal's day while
     * that month is open, else the school's today (design 3.14). handle() leaves the day to Poster::reverseSource().
     */
    private function reversalDay(Bill $bill): CarbonImmutable
    {
        $journal = $this->journals->journal(BillApproved::SOURCE_TYPE, $bill->id, BillApproved::EVENT)
            ?? throw new LogicException("The journal of payables.bill {$bill->id} approved is missing.");

        return $this->periods->reversalDay($journal->entryDate);
    }
}
