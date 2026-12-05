<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Payables\Actions\Concerns\LocksBills;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Posting\BillApproved;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use LogicException;

/**
 * Voids a supplier's bill, with a reason (design 3.14; plan E2b, A4). Who, by what the bill is when it is locked:
 * - approved (posted): a holder of payables.bill.approve who is none of its makers (Bill::makers(): its author, every
 *   editor, its submitter; `decision|approvals.refused.maker`), since a void moves money as an approval does. Its P11
 *   (or P12) journal is reversed under `voided`, dated the journal's day while its month is open, else today
 *   (design 3.14, as VoidPayment); today's month closed too is `entry_date|ledger.period_closed`. An opening bill is
 *   voided only while the switch-over month is open, on the switch-over date (`form|payables.opening.locked`
 *   otherwise), as the ledger's own opening journal is reversed (ReverseJournal).
 * - waiting for the principal, or a draft (nothing posted): withdrawn by one of its own makers holding
 *   payables.bill.manage (`form|payables.bill.not_your_bill` for anyone else); nothing posts.
 * - rejected or void already: never (`form|payables.bill.not_voidable`).
 * A reason is required (`reason|payables.bill.void_reason_required`). The status and the three void columns are set in
 * one UPDATE (`void_complete`); Auditable writes `payables.bill.voided` with the reason. A paid bill's refusal comes with
 * payments (E3).
 *
 * Locks (plan lock order): the supplier FOR UPDATE, the bill FOR UPDATE, the reversal's month, then the Poster's.
 */
final readonly class VoidBill
{
    use LocksBills;

    /** The source event of a void's reversal. */
    public const string EVENT = 'voided';

    public function __construct(
        private CurrentSchool $current,
        private SchoolClock $clock,
        private Periods $periods,
        private Poster $poster,
        private BooksSetup $books,
    ) {}

    /** Whether the signed-in user may void $bill as it stands now: the bill page asks before it offers Void. */
    public function allows(Bill $bill): bool
    {
        $access = AccessContext::current();
        if ($access === null) {
            return false;
        }
        $maker = in_array($access->userId, $bill->makers(), true);

        return match ($bill->status) {
            BillStatus::Approved => $access->can(PayablesPermission::BILL_APPROVE) && ! $maker,
            BillStatus::Draft, BillStatus::Submitted => $access->can(PayablesPermission::BILL_MANAGE) && $maker,
            BillStatus::Rejected, BillStatus::Void => false,
        };
    }

    public function handle(Bill $bill, ?string $reason): Bill
    {
        $access = AccessContext::requireAny(PayablesPermission::BILL_MANAGE, PayablesPermission::BILL_APPROVE);
        $this->current->require();
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'payables.bill.void_reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($bill, $access, $reason): Bill {
            $locked = self::lockBill($bill);
            $maker = in_array($access->userId, $locked->makers(), true);

            switch ($locked->status) {
                case BillStatus::Approved:
                    if (! $access->can(PayablesPermission::BILL_APPROVE)) {
                        throw new AuthorizationException;
                    }
                    if ($maker) {
                        throw new ApprovalRefused(ApprovalRefused::MAKER);
                    }
                    $this->reverse($locked, $reason);
                    break;
                case BillStatus::Draft:
                case BillStatus::Submitted:
                    if (! $access->can(PayablesPermission::BILL_MANAGE)) {
                        throw new AuthorizationException;
                    }
                    if (! $maker) {
                        throw new FieldError('form', 'payables.bill.not_your_bill');
                    }
                    break;
                default:
                    throw new FieldError('form', 'payables.bill.not_voidable');
            }

            $locked->forceFill([
                'status' => BillStatus::Void,
                'voided_at' => now(),
                'voided_by_user_id' => $access->userId,
                'void_reason' => $reason,
            ])->withAuditReason($reason)->save();
            self::sync($bill, $locked);

            return $locked;
        });
    }

    /**
     * Reverses $locked's approval journal (step 6, then 8): on its day while that month is open, else today; an opening
     * bill's only while the switch-over month is open.
     */
    private function reverse(Bill $locked, string $reason): void
    {
        $journal = $this->poster->posted(BillApproved::SOURCE_TYPE, $locked->id, BillApproved::EVENT)
            ?? throw new LogicException("The journal of payables.bill {$locked->id} approved is missing.");
        $original = CarbonImmutable::parse($journal->entryDate->toDateString());

        if ($locked->is_opening) {
            $switchOver = $this->books->switchOverDate();
            if ($switchOver === null || ! $this->periods->isOpen($switchOver)) {
                throw new FieldError('form', 'payables.opening.locked');
            }
            $on = $original;
        } else {
            $on = $this->periods->isOpen($original) ? $original : CarbonImmutable::parse($this->clock->today()->toDateString());
        }

        $this->periods->lockOpen($on);
        $this->poster->reverse($journal, $on, $reason, self::EVENT);
    }
}
