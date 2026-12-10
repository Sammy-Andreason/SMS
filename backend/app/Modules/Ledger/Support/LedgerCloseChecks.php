<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Support;

use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\CashCounts;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportDates;
use Carbon\CarbonImmutable;

/**
 * The Ledger's own items of a month's close checklist (design 3.15; plan G4), asked first by CloseChecklist:
 * - `ledger.verified` (blocks): ledger:verify passes for the month (LedgerVerifier::run($period); the subledger ties
 *   run whole). What it found is shown in words, without the check's name.
 * - `ledger.no_drafts` (blocks): no manual journal draft dated in the month is a draft, submitted or approved. A
 *   rejected or discarded one is final and a posted one is done, so none of those holds the month.
 * - `ledger.earlier_closed` (blocks): every earlier month from the switch-over month on is closed. Months before the
 *   switch-over month hold nothing (the Poster refuses a date before it) and are not asked. ClosePeriod reads them
 *   FOR SHARE first, so a reopen of the month before cannot commit under the close.
 * - `ledger.opening_settled` (blocks; the switch-over month only): the opening check is settled, every account's typed
 *   figure agreeing and Opening balance equity at nothing (OpeningReads::settled(), L4 ruling).
 * - `ledger.cash_counted` (a warning; G4 ruling, Phase G fix wave A): every live cash on hand account that moved in the
 *   month, or holds anything at its end, was counted on the month's last day and the count agrees with its balance in
 *   the books then. The Ledger keeps no count of its own: it asks the CashCounts of the modules that are on (Payables'
 *   counts on its petty cash screen). No count, or one that differs (both figures named), stays a warning the
 *   accountant closes over with a reason; with no module keeping counts, the warning stands as before.
 */
final readonly class LedgerCloseChecks
{
    public const string VERIFIED = 'ledger.verified';

    public const string NO_DRAFTS = 'ledger.no_drafts';

    public const string EARLIER_CLOSED = 'ledger.earlier_closed';

    public const string OPENING_SETTLED = 'ledger.opening_settled';

    public const string CASH_COUNTED = 'ledger.cash_counted';

    /** The statuses of a draft that still waits to be posted or decided. */
    private const array WAITING = [JournalDraftStatus::Draft, JournalDraftStatus::Submitted, JournalDraftStatus::Approved];

    public function __construct(private LedgerVerifier $verifier, private BooksSetup $books, private MoneyAccounts $accounts, private AccountTotals $totals, private TaggedOnModules $tagged) {}

    /** @return list<CloseCheckResult> */
    public function forPeriod(FiscalPeriod $period): array
    {
        $switchOver = $this->books->switchOverDate();
        $results = [$this->verified($period), $this->noDrafts($period), $this->earlierClosed($period)];
        if ($switchOver !== null && $period->starts_on->lte($switchOver) && $period->ends_on->gte($switchOver)) {
            $settled = OpeningReads::settled();
            $results[] = new CloseCheckResult(self::OPENING_SETTLED, $settled, true, $settled ? null : (string) __('ledger.close.opening_not_settled'));
        }
        $results[] = $this->cashCounted($period);

        return $results;
    }

    /** The earliest month to ask from: the switch-over month (D46: switch-over is a month's first day), or none. */
    public static function firstMonth(?CarbonImmutable $switchOver): ?string
    {
        return $switchOver?->startOfMonth()->toDateString();
    }

    private function verified(FiscalPeriod $period): CloseCheckResult
    {
        $result = $this->verifier->run($period);

        // Each finding's words only: the check's internal name (`[payables.owed_per_supplier]`) is for ledger:verify's
        // output, never the person closing the month (live re-test N3).
        return new CloseCheckResult(self::VERIFIED, $result->passed(), true, $result->passed() ? null : implode(' ', array_map(fn (Finding $finding): string => $finding->message, $result->findings())));
    }

    private function noDrafts(FiscalPeriod $period): CloseCheckResult
    {
        $waiting = JournalDraft::query()->whereIn('status', self::WAITING)
            ->whereBetween('entry_date', [$period->starts_on->toDateString(), $period->ends_on->toDateString()])->count();

        return new CloseCheckResult(self::NO_DRAFTS, $waiting === 0, true, $waiting === 0 ? null : trans_choice('ledger.close.drafts_waiting', $waiting, ['count' => $waiting]));
    }

    private function earlierClosed(FiscalPeriod $period): CloseCheckResult
    {
        $from = self::firstMonth($this->books->switchOverDate());
        $open = FiscalPeriod::query()->where('status', PeriodStatus::Open)
            ->where('starts_on', '<', $period->starts_on->toDateString())
            ->when($from !== null, fn ($query) => $query->where('starts_on', '>=', $from))
            ->orderBy('starts_on')->first();

        return new CloseCheckResult(self::EARLIER_CLOSED, $open === null, true, $open === null ? null : (string) __('ledger.close.earlier_open', ['month' => LedgerText::month($open->starts_on)]));
    }

    private function cashCounted(FiscalPeriod $period): CloseCheckResult
    {
        $lastDay = ReportDates::calendarDay($period->ends_on);
        $counts = $this->tagged->of(CashCounts::TAG, CashCounts::class);
        $problems = [];
        foreach ($this->accounts->list(MoneyKind::Cash) as $cash) {
            $movements = $this->totals->dailyMovements($cash->id, ReportDates::calendarDay($period->starts_on), $lastDay);
            $balance = $movements->closing();
            if ($movements->days === [] && $balance->isZero()) {
                continue;
            }
            $counted = self::countOn($counts, $cash->id, $lastDay);
            if ($counted === null) {
                $problems[] = __('ledger.close.cash_not_counted', ['account' => $cash->name, 'amount' => $balance->format(), 'day' => ReportDates::dayText($lastDay)]);
            } elseif (! $counted->equals($balance)) {
                $problems[] = __('ledger.close.cash_differs', ['account' => $cash->name, 'counted' => $counted->format(), 'ledger' => $balance->format(), 'day' => ReportDates::dayText($lastDay)]);
            }
        }

        return new CloseCheckResult(self::CASH_COUNTED, $problems === [], false, $problems === [] ? null : implode(' ', array_map(strval(...), $problems)));
    }

    /**
     * The count of $accountId on $day in the first module that keeps one, or null.
     *
     * @param  list<CashCounts>  $counts
     */
    private static function countOn(array $counts, string $accountId, CarbonImmutable $day): ?Money
    {
        foreach ($counts as $source) {
            $counted = $source->countedOn($accountId, $day);
            if ($counted !== null) {
                return $counted;
            }
        }

        return null;
    }
}
