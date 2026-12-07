<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\Actions\Concerns\LocksBanking;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankLineSetAside;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Undoes a line set aside (Phase F review I-4) by voiding it: the line is back in matching, in the unmatched reads and
 * in the figures; a completed reconciliation of a day on or after its date is then in doubt (MatchReads::inDoubt(): an
 * unmatched line up to its day). banking.reconcile, with a reason (`reason|banking.set_aside.void.reason_required`).
 * Under the set-aside row FOR UPDATE (step 4), then its bank's details row (step 5), as VoidMatch: voided once
 * (`aside|banking.set_aside.void.already_voided`). Audited `banking.line.set_aside_voided` with the reason.
 */
final readonly class VoidLineSetAside
{
    use LocksBanking;

    public const string AUDIT = 'banking.line.set_aside_voided';

    public function __construct(private CurrentSchool $current, private EnsureBankAccounts $details, private AuditWriter $audit) {}

    public function handle(BankLineSetAside $aside, ?string $reason): BankLineSetAside
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::RECONCILE)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'banking.set_aside.void.reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($aside, $userId, $reason): BankLineSetAside {
            $locked = self::lockSetAside($this->details, $aside);
            if ($locked->voided_at !== null) {
                throw new FieldError('aside', 'banking.set_aside.void.already_voided');
            }

            $locked->markVoided($userId, $reason)->save();
            $this->audit->record(self::AUDIT, $locked, after: $locked->auditFacts(), reason: $reason);
            $aside->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
