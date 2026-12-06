<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Ledger\Contracts\Poster;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SameDayRule;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Voids a bank adjustment (design 3.14; plan F1, A4; D20, as a transfer), with a reason, in one transaction: its journal
 * reversed under `voided` (Poster::reverseSource(): the original's entry date while its month is open, else today), the
 * void columns set together, and `banking.adjustment.voided` written with the reason.
 *
 * Who: banking.transfer.create on the school day it was recorded, banking.transfer.void after (SameDayRule). The reason
 * is required (`reason|banking.adjustment.void.reason_required`), and it is voided once
 * (`adjustment|banking.adjustment.void.already_voided`, under the lock). Only a bank is moved, which is not guarded, so
 * it takes its own row FOR UPDATE (step 4), then the Poster's locks.
 */
final readonly class VoidBankAdjustment
{
    public const string AUDIT = 'banking.adjustment.voided';

    /** The source event of a void's reversal. */
    public const string EVENT = BankAdjustmentRecorded::VOID_EVENT;

    public function __construct(private CurrentSchool $current, private SameDayRule $sameDay, private Poster $poster, private AuditWriter $audit) {}

    /** Whether the signed-in user may void $adjustment now (D20), and it still stands. */
    public function allows(BankAdjustment $adjustment): bool
    {
        return $adjustment->voided_at === null && AccessContext::currentCan($this->permissionFor($adjustment));
    }

    public function handle(BankAdjustment $adjustment, ?string $reason): BankAdjustment
    {
        $this->current->require();
        $userId = AccessContext::require($this->permissionFor($adjustment))->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'banking.adjustment.void.reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($adjustment, $reason, $userId): BankAdjustment {
            $locked = BankAdjustment::query()->whereKey($adjustment->id)->lockForUpdate()->firstOrFail();
            if ($locked->voided_at !== null) {
                throw new FieldError('adjustment', 'banking.adjustment.void.already_voided');
            }

            $on = $this->poster->reverseSource(BankAdjustmentRecorded::SOURCE_TYPE, $locked->id, BankAdjustmentRecorded::EVENT, $reason, self::EVENT)->entryDate;

            $locked->markVoided($userId, $reason)->save();
            $this->audit->record(self::AUDIT, $locked, after: ['amount' => $locked->amount->chhetrum, 'reversed_on' => $on->toDateString()], reason: $reason);
            $adjustment->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }

    /** banking.transfer.create on the school day $adjustment was recorded, for one who has it; banking.transfer.void otherwise (D20). */
    private function permissionFor(BankAdjustment $adjustment): string
    {
        return $this->sameDay->permission($adjustment->recorded_at, BankingPermission::TRANSFER, BankingPermission::VOID);
    }
}
