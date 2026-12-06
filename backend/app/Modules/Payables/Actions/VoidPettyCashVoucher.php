<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SameDayRule;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use LogicException;

/**
 * Voids a petty cash voucher (design 3.14, 5.2; plan E4, A4; D20, as a fee payment and a bill payment), with a reason,
 * in one transaction: its P14 journal reversed under `voided`, then the three void columns set together (the
 * `void_complete` CHECK), and `payables.petty_cash.voided` written with the reason. The money goes back to the float;
 * the voucher number is kept.
 *
 * Who (D20, allows(); Platform\Authorization\SameDayRule): on the school day it was recorded, payables.pettycash.spend
 * (the accountant who noticed a mistake at once); otherwise, or for anyone without that, payables.bill.approve (the
 * principal). The reason is required (`reason|payables.petty_cash.void.reason_required`), and a voucher is voided once
 * (`voucher|payables.petty_cash.void.already_voided`, found under the lock).
 *
 * A void puts money back, so it is never refused for the float's balance and takes no petty cash lock (a voucher
 * racing it reads the balance before the money came back, which is only ever too careful). Locks (the payables lock
 * order, Concerns\LocksBills): the voucher FOR UPDATE (step 4), the reversal's month (step 6), then the Poster's. The
 * reversal is dated by the rule (Periods::reversalDay(): the original's entry date while its month is open, else today).
 */
final readonly class VoidPettyCashVoucher
{
    public const string AUDIT = 'payables.petty_cash.voided';

    /** The source event of a void's reversal. */
    public const string EVENT = PettyCashSpent::VOID_EVENT;

    public function __construct(private CurrentSchool $current, private SameDayRule $sameDay, private Periods $periods, private Poster $poster, private SourceJournals $journals, private AuditWriter $audit) {}

    /** Whether the signed-in user may void $voucher now (D20), and it still stands: the pages ask this before offering Void. */
    public function allows(PettyCashVoucher $voucher): bool
    {
        return $voucher->voided_at === null && AccessContext::currentCan($this->permissionFor($voucher));
    }

    public function handle(PettyCashVoucher $voucher, ?string $reason): PettyCashVoucher
    {
        $this->current->require();
        $userId = AccessContext::require($this->permissionFor($voucher))->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'payables.petty_cash.void.reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($voucher, $reason, $userId): PettyCashVoucher {
            $locked = PettyCashVoucher::query()->whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if ($locked->voided_at !== null) {
                throw new FieldError('voucher', 'payables.petty_cash.void.already_voided');
            }

            $journal = $this->journals->journal(PettyCashSpent::SOURCE_TYPE, $locked->id, PettyCashSpent::EVENT)
                ?? throw new LogicException("The journal of payables.petty_cash_voucher {$locked->id} recorded is missing.");
            $on = $this->periods->reversalDay($journal->entryDate);
            $this->periods->lockOpen($on);
            $this->poster->reverse($journal, $on, $reason, self::EVENT);

            $locked->forceFill(['voided_at' => now(), 'voided_by_user_id' => $userId, 'void_reason' => $reason])->save();
            $this->audit->record(self::AUDIT, $locked, after: [
                'voucher_no' => $locked->voucher_no, 'amount' => $locked->amount->chhetrum, 'reversed_on' => $on->toDateString(),
            ], reason: $reason);
            $voucher->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }

    /** payables.pettycash.spend on the school day $voucher was recorded, for one who has it; payables.bill.approve otherwise (D20). */
    private function permissionFor(PettyCashVoucher $voucher): string
    {
        return $this->sameDay->permission($voucher->recorded_at, PayablesPermission::PETTY_CASH, PayablesPermission::BILL_APPROVE);
    }
}
