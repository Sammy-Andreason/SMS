<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\Actions\Concerns\LocksBanking;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Confirms a match the matcher proposed (design 3.10, D45; plan F3a): banking.reconcile. Under the match's row FOR
 * UPDATE (step 4), then its bank's details row (step 5, LocksBanking): refused unless it still stands as a proposal
 * (`match|banking.match.not_proposed`) and its journal line is not now cancelled (`match|banking.match.stale`: void it
 * instead). Confirmed by the signed-in user, now; audited `banking.match.confirmed`.
 */
final readonly class ConfirmMatch
{
    use LocksBanking;

    public const string AUDIT = 'banking.match.confirmed';

    public function __construct(private CurrentSchool $current, private EnsureBankAccounts $details, private MoneyLines $moneyLines, private AuditWriter $audit) {}

    public function handle(BankMatch $match): BankMatch
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::RECONCILE)->userId;

        return Transactions::run(function () use ($match, $userId): BankMatch {
            $locked = self::lockMatch($this->details, $match);
            if ($locked->voided_at !== null || $locked->status !== MatchStatus::Proposed) {
                throw new FieldError('match', 'banking.match.not_proposed');
            }
            $line = $this->moneyLines->byIds([$locked->journal_line_id])[$locked->journal_line_id] ?? null;
            if ($line === null || $line->cancelled) {
                throw new FieldError('match', 'banking.match.stale');
            }

            $locked->fill(['status' => MatchStatus::Confirmed, 'confirmed_by_user_id' => $userId, 'confirmed_at' => now()])->save();
            $this->audit->record(self::AUDIT, $locked, after: ['method' => $locked->method->value, 'amount' => $locked->amount->chhetrum, 'bank_statement_line_id' => $locked->bank_statement_line_id, 'journal_line_id' => $locked->journal_line_id]);
            $match->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
