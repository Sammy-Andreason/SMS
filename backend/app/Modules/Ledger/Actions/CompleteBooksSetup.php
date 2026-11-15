<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\AccountName;
use App\Modules\Ledger\Support\LedgerBooksSetup;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Books setup (design 7.1, B6), as the accountant confirms it: in one transaction, the financial year that holds the
 * switch-over date (D35, CreateFiscalYear) and each next one until one ends more than sixty days after today
 * (CreateFiscalYear::ensureAhead, as the nightly job keeps it), so today has its month at once; the standard chart (ApplyChartTemplate), the bank accounts (the first
 * names the template's bank, NameMoneyAccount; each other one is added, AddBankAccount; D44), and last the
 * switch-over date (D46, `ledger.switch_over_date`), which is what makes setup complete (LedgerBooksSetup). Then,
 * after it commits, the ledger is switched on if it was never switched (SwitchModule::switchOnAtSetup, R2): one
 * already on needs nothing, and one the school admin switched off stays off for them to switch back on.
 *
 * Needs ledger.setup.manage. Refuses a second run (`form`, `ledger.books.already_set_up`), also when another run
 * commits first (they meet at the financial years' no-overlap constraint, or at the chart's unique code); a
 * switch-over date that is not a first of month, or is before last financial year or more than twelve months ahead; a year start that is not a first of month or a year that does
 * not hold the switch-over date; a blank or missing bank account name (`bank_accounts.<n>`); and more than
 * MAX_BANKS banks. The school cannot redo setup; only the platform owner's ledger:reset-books (ResetBooksSetup), while
 * nothing is posted, takes it back to before setup. Until the accountant confirms,
 * nothing is written, so the start month is freely changed until then.
 */
final readonly class CompleteBooksSetup
{
    public const string PERMISSION = 'ledger.setup.manage';

    /** At most this many bank accounts at setup; more are added later. */
    public const int MAX_BANKS = 10;

    public function __construct(
        private CurrentSchool $current,
        private BooksSetup $books,
        private CreateFiscalYear $createYear,
        private ApplyChartTemplate $applyChart,
        private NameMoneyAccount $nameAccount,
        private AddBankAccount $addBank,
        private SaveSetting $saveSetting,
        private SwitchModule $switchModule,
        private SchoolClock $clock,
    ) {}

    /**
     * @param  list<string>  $bankAccountNames  the template's bank's new name first, then each bank to add
     */
    public function handle(CarbonImmutable $yearStartsOn, CarbonImmutable $switchOverDate, array $bankAccountNames): void
    {
        $this->current->require();
        AccessContext::require(self::PERMISSION);

        if ($this->books->isComplete()) {
            throw self::alreadySetUp();
        }

        $today = $this->clock->today();
        self::checkDates($yearStartsOn, $switchOverDate, $today);
        $names = self::bankNames($bankAccountNames);

        Transactions::run(function () use ($yearStartsOn, $switchOverDate, $names, $today): void {
            // Another setup committed meanwhile: its year (the no-overlap constraint, or "not next") or its chart
            // (the unique code index) refuses this one, with the second run's message.
            try {
                $this->createYear->handle($yearStartsOn);
                $this->createYear->ensureAhead($today);
                $this->applyChart->handle();
            } catch (FiscalYearAlreadyMade) {
                throw self::alreadySetUp();
            } catch (FieldError $e) {
                throw $e->messageKey === 'ledger.chart.already_applied' ? self::alreadySetUp() : $e;
            }

            $bank = LedgerAccount::query()->where('money_kind', MoneyKind::Bank)->orderBy('code')->firstOrFail();
            $this->nameAccount->handle($bank, array_shift($names));
            foreach ($names as $name) {
                $this->addBank->handle($name);
            }

            $this->saveSetting->handle(LedgerBooksSetup::SWITCH_OVER_DATE, $switchOverDate->toDateString());
        });

        // The books are set up whatever happens here: a ledger the school admin switched off stays off (the setup
        // page then says so), and so does one a refusal leaves off.
        try {
            $this->switchModule->switchOnAtSetup('ledger');
        } catch (AuthorizationException|FieldError) {
            // Nothing to undo; the done page shows "Ledger off".
        }
    }

    /**
     * The dates' own rules, writing nothing (the setup screen's first step runs it): the switch-over date is a first
     * of month (D46), no earlier than the start of the financial year before $today's and no later than twelve
     * months after this month (`ledger.books.switch_over_out_of_range`), and the year's start is a first of month
     * too and holds the switch-over date.
     */
    public static function checkDates(CarbonImmutable $yearStartsOn, CarbonImmutable $switchOverDate, CarbonImmutable $today): void
    {
        if ($switchOverDate->day !== 1) {
            throw new FieldError('switch_over_date', 'ledger.books.switch_over_not_first');
        }

        $start = $yearStartsOn->startOfDay();
        $switchOver = $switchOverDate->startOfDay();
        // Compared as dates: today is the school's local day, the switch-over date a plain one.
        $earliest = self::yearContaining($start->month, $today)->subYear()->toDateString();
        $latest = $today->startOfMonth()->addYear()->toDateString();
        if ($switchOver->toDateString() < $earliest || $switchOver->toDateString() > $latest) {
            throw new FieldError('switch_over_date', 'ledger.books.switch_over_out_of_range');
        }
        if ($start->day !== 1 || $switchOver->lessThan($start) || $switchOver->greaterThanOrEqualTo($start->addYear())) {
            throw new FieldError('year_starts_on', 'ledger.books.year_must_hold_switch_over');
        }
    }

    /** The first of $startMonth on or before $date: the start of the financial year that holds $date. */
    public static function yearContaining(int $startMonth, CarbonImmutable $date): CarbonImmutable
    {
        $start = $date->startOfDay()->setDate($date->year, $startMonth, 1);

        return $start->greaterThan($date) ? $start->subYear() : $start;
    }

    /**
     * Each name parsed (none at all is a blank first name), and at most MAX_BANKS of them.
     *
     * @param  list<string>  $names
     * @return non-empty-list<string>
     */
    private static function bankNames(array $names): array
    {
        if (count($names) > self::MAX_BANKS) {
            throw new FieldError('bank_accounts.'.self::MAX_BANKS, 'ledger.books.too_many_banks');
        }

        $parsed = [];
        foreach ($names === [] ? [''] : $names as $index => $name) {
            $parsed[] = AccountName::parse($name, "bank_accounts.{$index}");
        }

        return $parsed;
    }

    private static function alreadySetUp(): FieldError
    {
        return new FieldError('form', 'ledger.books.already_set_up');
    }
}
