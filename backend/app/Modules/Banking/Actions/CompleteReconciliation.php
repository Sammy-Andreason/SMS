<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Completes the reconciliation of a bank (its details row) as of a day (design 3.10; plan F4, D43; Review Focus 3):
 * the books' balance as of the day, less the receipts not yet on the statement, plus the payments not yet on it, equals
 * the statement's closing balance, less its money in and plus its money out not yet in the books as of the day
 * (Queries\ReconciliationReads, every figure as of the day). banking.reconcile.
 *
 * Under the bank's details row FOR UPDATE (EnsureBankAccounts::lockOne(), lock order step 5, as every matching
 * Action, so no match changes while the figures are read). Refused:
 * - no statement's period ends on the day (`as_of|banking.reconcile.no_statement`): its closing balance is the
 *   statement's figure;
 * - the day already reconciled, unless the reconciliation that stands is in doubt
 *   (`form|banking.reconcile.already_completed`; MatchReads::inDoubt());
 * - a statement line dated up to the day with something not matched (`form|banking.reconcile.unmatched`);
 * - a proposal, or a stale match, on a statement line dated up to the day (`form|banking.reconcile.unsettled`);
 * - any difference left (`form|banking.reconcile.difference`).
 * Writes one insert-only row and audits `banking.reconciliation.completed` with its figures. Posts nothing.
 */
final readonly class CompleteReconciliation
{
    public const string AUDIT = 'banking.reconciliation.completed';

    public function __construct(
        private CurrentSchool $current,
        private EnsureBankAccounts $details,
        private MatchReads $matches,
        private ReconciliationReads $reads,
        private AuditWriter $audit,
    ) {}

    public function handle(BankAccount $account, CarbonImmutable $asOf): BankReconciliation
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::RECONCILE)->userId;
        $day = CarbonImmutable::parse($asOf->toDateString(), 'UTC');

        return Transactions::run(function () use ($account, $day, $userId): BankReconciliation {
            $bank = $this->details->lockOne($account->ledger_account_id);
            $statement = $this->reads->endingOn($bank, $day) ?? throw new FieldError('as_of', 'banking.reconcile.no_statement');
            // The stale matches up to the day, read once for the three questions that ask them (phase F cleanup 2).
            $stale = $this->matches->staleMatches($bank, $day);
            $standing = $this->reads->standing($bank, $day);
            if ($standing !== null && ! $this->matches->inDoubt($standing, $stale)) {
                throw new FieldError('form', 'banking.reconcile.already_completed');
            }
            if ($this->reads->anyUnmatched($bank, $day)) {
                throw new FieldError('form', 'banking.reconcile.unmatched');
            }
            if ($this->reads->anyProposed($bank, $day) || $stale !== []) {
                throw new FieldError('form', 'banking.reconcile.unsettled');
            }
            $figures = $this->reads->figures($bank, $day, $statement->closing_sign->signed($statement->closing_balance_amount), $this->reads->items($bank, $day, $stale));
            if (! $figures['difference']->isZero()) {
                throw new FieldError('form', 'banking.reconcile.difference');
            }

            $done = BankReconciliation::query()->create([
                'bank_account_id' => $bank->id,
                'as_of' => $day->toDateString(),
                'statement_balance_amount' => $statement->closing_balance_amount,
                'statement_sign' => $statement->closing_sign,
                'ledger_balance_amount' => $figures['ledger']->abs(),
                'ledger_sign' => BalanceSign::of($figures['ledger']),
                'uncleared_in_amount' => $figures['uncleared_in'],
                'uncleared_out_amount' => $figures['uncleared_out'],
                'unmatched_in_amount' => $figures['unmatched_in'],
                'unmatched_out_amount' => $figures['unmatched_out'],
                'difference_amount' => $figures['difference'],
                'completed_by_user_id' => $userId,
                'completed_at' => now(),
            ]);
            $this->audit->record(self::AUDIT, $done, after: $done->auditFacts());

            return $done;
        });
    }
}
