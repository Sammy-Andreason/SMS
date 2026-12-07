<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\LinesInBooks;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Matches a statement line to journal lines of its bank by hand (design 3.10; plan F3a): one deposit to several
 * receipts, or part of a line. banking.reconcile. Each match is confirmed at once (method manual) by the signed-in
 * user and audited `banking.match.confirmed`.
 *
 * $journalLineAmounts is journal line id => how much of the statement line it takes, each above nothing
 * (`entries|banking.match.nothing`, also for none at all). Under the bank's details row FOR UPDATE
 * (EnsureBankAccounts::lockOne(), step 5): refused for a line dated before the books began (`line|banking.match.before_books`,
 * LinesInBooks: the opening balance holds it) or set aside (`line|banking.match.set_aside`); refused while the line has
 * a stale match (`line|banking.match.stale_first`,
 * M3: void that match first); each journal line must be on the bank's ledger account and not of the opening journal
 * (`entries|banking.match.not_matchable`; a cancelled one may be matched here, as only a person does: a bounced
 * cheque's deposit to the voided receipt, its bounce to the reversal, plan F3b), on the line's side, a debit for money in
 * (`entries|banking.match.wrong_way`), not already standing matched to this line
 * (`entries|banking.match.already_matched`); the line's unvoided matches and these add up to no more than the line
 * (`amount|banking.match.over_line`), nor a journal line's unvoided matches and its share to more than it
 * (`amount|banking.match.over_entry`). The database's triggers hold the same totals for any writer.
 */
final readonly class MatchByHand
{
    public const string AUDIT = BankMatch::CONFIRMED;

    public function __construct(private CurrentSchool $current, private EnsureBankAccounts $details, private MoneyLines $moneyLines, private MatchReads $reads, private AuditWriter $audit, private LinesInBooks $inBooks) {}

    /**
     * @param  array<string, Money>  $journalLineAmounts
     * @return list<BankMatch>
     */
    public function handle(BankStatementLine $line, array $journalLineAmounts): array
    {
        $this->current->require();
        $userId = AccessContext::require(BankingPermission::RECONCILE)->userId;
        if ($journalLineAmounts === [] || array_any($journalLineAmounts, fn (Money $amount): bool => ! $amount->isPositive())) {
            throw new FieldError('entries', 'banking.match.nothing');
        }

        return Transactions::run(function () use ($line, $journalLineAmounts, $userId): array {
            $bank = $this->details->lockOne($line->bankAccount()->firstOrFail()->ledger_account_id);
            if ($this->inBooks->beforeBooks($line)) {
                throw new FieldError('line', 'banking.match.before_books');
            }
            if ($this->inBooks->setAside($line)) {
                throw new FieldError('line', 'banking.match.set_aside');
            }
            if ($this->reads->staleLines([$line->id]) !== []) {
                throw new FieldError('line', 'banking.match.stale_first');
            }

            $side = Side::from($line->side());
            $entries = $this->moneyLines->byIds(array_map(strval(...), array_keys($journalLineAmounts)));
            foreach (array_keys($journalLineAmounts) as $id) {
                $entry = $entries[(string) $id] ?? null;
                if ($entry === null || $entry->accountId !== $bank->ledger_account_id || $entry->opening) {
                    throw new FieldError('entries', 'banking.match.not_matchable');
                }
                if ($entry->side !== $side) {
                    throw new FieldError('entries', 'banking.match.wrong_way');
                }
                if ($this->reads->standing($line->id, $entry->id)) {
                    throw new FieldError('entries', 'banking.match.already_matched');
                }
            }

            $lineTaken = $this->reads->matchedAmount([$line->id])[$line->id] ?? Money::zero();
            if ($lineTaken->plus(Money::sum($journalLineAmounts))->compare($line->amount()) > 0) {
                throw new FieldError('amount', 'banking.match.over_line');
            }
            $taken = $this->reads->takenAmount(array_keys($entries));
            foreach ($journalLineAmounts as $id => $amount) {
                $entry = $entries[(string) $id];
                if (($taken[$entry->id] ?? Money::zero())->plus($amount)->compare($entry->amount) > 0) {
                    throw new FieldError('amount', 'banking.match.over_entry');
                }
            }

            $made = [];
            foreach ($journalLineAmounts as $id => $amount) {
                $match = BankMatch::pairing($bank, $line->id, $side->value, (string) $id, $amount, MatchMethod::Manual, MatchStatus::Confirmed, $userId);
                $match->save();
                $this->audit->record(self::AUDIT, $match, after: $match->auditFacts());
                $made[] = $match;
            }

            return $made;
        });
    }
}
