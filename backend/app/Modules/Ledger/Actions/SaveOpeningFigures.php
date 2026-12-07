<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\OpeningMonth;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Str;

/**
 * Saves the old books' closing trial balance as the accountant typed it (design 3.16; plan L4, M11): the figures
 * given replace the ones saved, one per account, on one side; an account given nothing, or left out, has none.
 * Any postable live account, control accounts too (compared by the check, never posted). Refused: an account that is
 * not one of the school's (`figures|ledger.opening.account_invalid`), one that takes no postings, archived or a group
 * (`figures|ledger.opening.account_not_postable`, naming it: clear it and save again), Opening balance equity itself,
 * which the system works out (`figures|ledger.opening.opening_equity_typed`), one given twice
 * (`figures|ledger.opening.account_twice`); once the switch-over month is closed (`form|ledger.opening.month_closed`),
 * and while the opening journal is in force (`form|ledger.opening.posted_locked`: reverse it, correct the figures,
 * post again; review 5a); and a change to the figure of a bank whose list of outstanding items stands
 * (`figures|ledger.outstanding.figure_fixed`, naming it: the list ties to it; void it first). Each figure written,
 * changed or removed is audited (Auditable). ledger.journal.post. Locks: the opening lock, then the switch-over month FOR SHARE.
 */
final readonly class SaveOpeningFigures
{
    public function __construct(private CurrentSchool $current, private OpeningMonth $month, private ChartAccounts $chart) {}

    /**
     * @param  list<array{account_id: string, side: Side, amount: Money}>  $figures
     */
    public function handle(array $figures): void
    {
        AccessContext::require(LedgerPermission::JOURNAL_POST);
        $school = $this->current->require();

        Transactions::run(function () use ($figures, $school): void {
            OpeningReads::lock($school->id);
            if ($this->month->lockOpen() === null) {
                throw new FieldError('form', 'ledger.opening.month_closed');
            }

            if (OpeningReads::inForce() !== null) {
                throw new FieldError('form', 'ledger.opening.posted_locked');
            }

            $wanted = [];
            foreach ($figures as $figure) {
                if (! Str::isUuid($figure['account_id'])) {
                    throw new FieldError('figures', 'ledger.opening.account_invalid');
                }
                if (isset($wanted[$figure['account_id']])) {
                    throw new FieldError('figures', 'ledger.opening.account_twice');
                }
                $wanted[$figure['account_id']] = $figure;
            }
            $accounts = LedgerAccount::query()->whereKey(array_keys($wanted))->get()->keyBy('id');
            if ($accounts->count() !== count($wanted)) {
                throw new FieldError('figures', 'ledger.opening.account_invalid');
            }
            // What is given nothing is no figure, and is removed whatever its account now is.
            $kept = array_keys(array_filter($wanted, fn (array $figure): bool => ! $figure['amount']->isZero()));
            $openingEquity = $this->chart->idForMapping(ChartAccounts::OPENING_EQUITY);
            foreach ($accounts->only($kept) as $account) {
                if ($account->id === $openingEquity) {
                    throw new FieldError('figures', 'ledger.opening.opening_equity_typed');
                }
                if (! $account->takesPostings()) {
                    throw new FieldError('figures', 'ledger.opening.account_not_postable', ['account' => $account->label()]);
                }
            }

            // A bank with a list of outstanding items standing keeps its figure: the list ties to it (Phase F review I-3).
            foreach (OutstandingList::query()->whereNull('voided_at')->with('account')->get() as $list) {
                $was = OpeningFigure::query()->where('account_id', $list->account_id)->first();
                $given = $wanted[$list->account_id] ?? null;
                $now = $given === null ? Money::zero() : ($given['side'] === Side::Debit ? $given['amount'] : Money::zero()->minusAllowingNegative($given['amount']));
                if (! $now->equals($was === null ? Money::zero() : $was->debit_amount->minusAllowingNegative($was->credit_amount))) {
                    throw new FieldError('figures', 'ledger.outstanding.figure_fixed', ['account' => $list->account->label()]);
                }
            }

            // Each removed figure deleted through its model, so it is audited.
            OpeningFigure::query()->whereNotIn('account_id', $kept)->lockForUpdate()->get()->each->delete();
            $saved = OpeningFigure::query()->whereIn('account_id', $kept)->lockForUpdate()->get()->keyBy('account_id');
            foreach ($kept as $accountId) {
                $figure = $wanted[$accountId];
                $row = $saved->get($accountId) ?? new OpeningFigure(['account_id' => $accountId]);
                $debit = $figure['side'] === Side::Debit;
                $row->fill([
                    'debit_amount' => $debit ? $figure['amount'] : Money::zero(),
                    'credit_amount' => $debit ? Money::zero() : $figure['amount'],
                ])->save();
            }
        });
    }
}
