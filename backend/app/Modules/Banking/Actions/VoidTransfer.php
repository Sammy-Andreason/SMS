<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\Actions\Concerns\LocksBanking;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SameDayRule;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use LogicException;

/**
 * Voids a transfer (design 3.14; plan F1, A4; D20, as a fee payment), with a reason, in one transaction: its P15 journal
 * reversed under `voided`, then the three void columns set together (`void_complete`), and `banking.transfer.voided`
 * written with the reason. The money goes back where it came from.
 *
 * Who (D20, allows(); Platform\Authorization\SameDayRule): on the school day it was recorded, banking.transfer.create
 * (the accountant who noticed a mistake at once); otherwise, or for anyone without that, banking.transfer.void (the
 * principal). The reason is required (`reason|banking.transfer.void.reason_required`), and a transfer is voided once
 * (`transfer|banking.transfer.void.already_voided`, found under the lock).
 *
 * Locks (Concerns\LocksBanking): the transfer FOR UPDATE (step 4); the balance lock of each petty cash float it moved,
 * in id order (step 5); the reversal's month (step 6, Periods::lockReversalDay(): the original's entry date while its
 * month is open, else today). A void takes the money back out of the account it reached: when that is a float, the
 * reversal may not take any day from the reversal's date on below nothing (`transfer|banking.transfer.void.float_overdrawn`;
 * the ruling over plan note M7: a top-up already spent is not voided). Then Poster::reverseSource(), which holds the
 * same day.
 */
final readonly class VoidTransfer
{
    use LocksBanking;

    public const string AUDIT = 'banking.transfer.voided';

    /** The source event of a void's reversal. */
    public const string EVENT = TransferRecorded::VOID_EVENT;

    public function __construct(
        private CurrentSchool $current,
        private SameDayRule $sameDay,
        private MoneyAccounts $accounts,
        private Periods $periods,
        private Poster $poster,
        private AuditWriter $audit,
    ) {}

    /** Whether the signed-in user may void $transfer now (D20), and it still stands: the list asks this before offering Void. */
    public function allows(MoneyTransfer $transfer): bool
    {
        return $transfer->voided_at === null && AccessContext::currentCan($this->permissionFor($transfer));
    }

    public function handle(MoneyTransfer $transfer, ?string $reason): MoneyTransfer
    {
        $this->current->require();
        $userId = AccessContext::require($this->permissionFor($transfer))->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'banking.transfer.void.reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($transfer, $reason, $userId): MoneyTransfer {
            $locked = MoneyTransfer::query()->whereKey($transfer->id)->lockForUpdate()->firstOrFail();
            if ($locked->voided_at !== null) {
                throw new FieldError('transfer', 'banking.transfer.void.already_voided');
            }

            $guarded = self::lockCash($this->accounts, [$locked->from_account_id, $locked->to_account_id]);
            $day = null;
            if (isset($guarded[$locked->to_account_id])) {
                $day = $this->periods->lockReversalDay($locked->entry_date);
                if ($guarded[$locked->to_account_id]) {
                    $this->accounts->assertHolds($locked->to_account_id, $day, $locked->amount, new FieldError('transfer', 'banking.transfer.void.float_overdrawn'));
                } else {
                    // Cash on hand the transfer went into (the cash guard: full test walk 2, Major 1).
                    $available = $this->accounts->canLeave($locked->to_account_id, $day);
                    if ($locked->amount->compare($available) > 0) {
                        throw new FieldError('transfer', 'banking.transfer.void.cash_overdrawn', ['available' => $available->format()]);
                    }
                }
            }

            $on = $this->poster->reverseSource(TransferRecorded::SOURCE_TYPE, $locked->id, TransferRecorded::EVENT, $reason, self::EVENT)->entryDate;
            if ($day !== null && ! $on->isSameDay($day)) {
                throw new LogicException("Transfer {$locked->id} was checked for {$day->toDateString()} but reversed on {$on->toDateString()}.");
            }

            $locked->markVoided($userId, $reason)->save();
            $this->audit->record(self::AUDIT, $locked, after: ['amount' => $locked->amount->chhetrum, 'reversed_on' => $on->toDateString()], reason: $reason);
            $transfer->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }

    /** banking.transfer.create on the school day $transfer was recorded, for one who has it; banking.transfer.void otherwise (D20). */
    private function permissionFor(MoneyTransfer $transfer): string
    {
        return $this->sameDay->permission($transfer->recorded_at, BankingPermission::TRANSFER, BankingPermission::VOID);
    }
}
