<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\Actions\Concerns\LocksBanking;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankMatch;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Voids a match (design 3.14; plan F3a, A4): a wrong match undone, a proposal turned down ("Not this"), or a stale
 * match cleared away after its document was voided (M3). banking.reconcile, with a reason
 * (`reason|banking.match.void.reason_required`). Under the match's row FOR UPDATE (step 4), then its bank's details
 * row (step 5): voided once (`match|banking.match.void.already_voided`). Both sides are free again; the matcher never
 * makes the pair again (D45), a match by hand still can. A match posts nothing, so its void reverses nothing. Audited
 * `banking.match.voided` with the reason.
 */
final readonly class VoidMatch
{
    use LocksBanking;

    public const string AUDIT = 'banking.match.voided';

    public function __construct(private CurrentSchool $current, private EnsureBankAccounts $details, private AuditWriter $audit) {}

    public function handle(BankMatch $match, ?string $reason): BankMatch
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::RECONCILE)->userId;
        $reason = FieldInput::requiredText($reason, new FieldError('reason', 'banking.match.void.reason_required'), FieldInput::MAX_LONG_TEXT);

        return Transactions::run(function () use ($match, $userId, $reason): BankMatch {
            $locked = self::lockMatch($this->details, $match);
            if ($locked->voided_at !== null) {
                throw new FieldError('match', 'banking.match.void.already_voided');
            }

            $locked->markVoided($userId, $reason)->save();
            $this->audit->record(self::AUDIT, $locked, after: ['status' => $locked->status->value, 'amount' => $locked->amount->chhetrum, 'bank_statement_line_id' => $locked->bank_statement_line_id, 'journal_line_id' => $locked->journal_line_id], reason: $reason);
            $match->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
