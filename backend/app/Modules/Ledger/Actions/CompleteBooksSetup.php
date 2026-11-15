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
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Books setup (design 7.1, B6), as the accountant confirms it: in one transaction, the financial year that holds the
 * switch-over date (D35, CreateFiscalYear), the standard chart (ApplyChartTemplate), the bank accounts (the first
 * names the template's bank, NameMoneyAccount; each other one is added, AddBankAccount; D44), and last the
 * switch-over date (D46, `ledger.switch_over_date`), which is what makes setup complete (LedgerBooksSetup). Then,
 * after it commits, the ledger is switched on (SwitchModule, as its setup permission may the first time, R2) unless
 * the ledger has a school_modules row already: on, there is nothing to do; switched off by the school admin, only
 * they switch it back on.
 *
 * Needs ledger.setup.manage. Refuses a second run (`form`, `ledger.books.already_set_up`), also when another run
 * commits first (they meet at the financial years' no-overlap constraint); a switch-over date that is not a first
 * of month; a year start that is not a first of month or a year that does not hold the switch-over date; and a
 * blank or missing bank account name (`bank_accounts.<n>`). There is no way to redo setup: years are never deleted
 * (O12). Until the accountant confirms, nothing is written, so the start month is freely changed until then.
 */
final readonly class CompleteBooksSetup
{
    public const string PERMISSION = 'ledger.setup.manage';

    public function __construct(
        private CurrentSchool $current,
        private BooksSetup $books,
        private CreateFiscalYear $createYear,
        private ApplyChartTemplate $applyChart,
        private NameMoneyAccount $nameAccount,
        private AddBankAccount $addBank,
        private SaveSetting $saveSetting,
        private SchoolModules $modules,
        private SwitchModule $switchModule,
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

        self::checkDates($yearStartsOn, $switchOverDate);
        $names = self::bankNames($bankAccountNames);

        Transactions::run(function () use ($yearStartsOn, $switchOverDate, $names): void {
            // Another run committed meanwhile: the year's no-overlap constraint (or "not next") refuses this one.
            try {
                $this->createYear->handle($yearStartsOn);
            } catch (FiscalYearAlreadyMade) {
                throw self::alreadySetUp();
            }

            $this->applyChart->handle();

            $bank = LedgerAccount::query()->where('money_kind', MoneyKind::Bank)->orderBy('code')->firstOrFail();
            $this->nameAccount->handle($bank, array_shift($names));
            foreach ($names as $name) {
                $this->addBank->handle($name);
            }

            $this->saveSetting->handle(LedgerBooksSetup::SWITCH_OVER_DATE, $switchOverDate->toDateString());
        });

        $this->modules->forget();
        if ($this->modules->row('ledger') === null) {
            $this->switchModule->handle('ledger', true);
        }
    }

    /**
     * The dates' own rules, writing nothing (the setup screen's first step runs it): the switch-over date is a first
     * of month (D46), and so is the year's start, and the year holds the switch-over date.
     */
    public static function checkDates(CarbonImmutable $yearStartsOn, CarbonImmutable $switchOverDate): void
    {
        if ($switchOverDate->day !== 1) {
            throw new FieldError('switch_over_date', 'ledger.books.switch_over_not_first');
        }

        $start = $yearStartsOn->startOfDay();
        $switchOver = $switchOverDate->startOfDay();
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
     * @param  list<string>  $names
     * @return non-empty-list<string>
     */
    private static function bankNames(array $names): array
    {
        if ($names === []) {
            throw new FieldError('bank_accounts.0', 'ledger.account.name_required');
        }

        $parsed = [];
        foreach ($names as $index => $name) {
            try {
                $parsed[] = AccountName::parse($name);
            } catch (FieldError) { // AccountName's one refusal: blank or too long
                throw new FieldError("bank_accounts.{$index}", 'ledger.account.name_required');
            }
        }

        return $parsed;
    }

    private static function alreadySetUp(): FieldError
    {
        return new FieldError('form', 'ledger.books.already_set_up');
    }
}
