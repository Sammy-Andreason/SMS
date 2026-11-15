<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\CompleteBooksSetup;
use App\Modules\Ledger\Contracts\BooksSetup as BooksSetupState;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Modules\ModuleList;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/books/setup`: the ledger's first run (design 7.1), the page that switches the ledger on. Three steps: the
 * financial year's start month (D35, January by default) and the switch-over date (D46, the first of this month by
 * default); the chart the template will create; the bank account's name (D44), more banks if any, beside Cash on
 * hand and Petty cash. Next checks the dates (CompleteBooksSetup::checkDates); nothing is written until the last
 * step's confirm (CompleteBooksSetup, one transaction, then the ledger switched on). Once setup is complete the page
 * shows what was set, read-only, and links the start page of each module that needs the ledger (its manifest's
 * `switch.startRoute`, for whoever holds its setup permission; Fees' `/fees/start`, plan note N1), without knowing
 * the modules. ledger.setup.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class BooksSetup extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    public const string PERMISSION = 'ledger.setup.manage';

    /** The steps, in order. */
    public const array STEPS = ['year', 'chart', 'banks'];

    /** Action fields shown under another name here. */
    private const array FIELDS = ['year_starts_on' => 'startMonth'];

    /** The step open (one of STEPS). Moved only by next() and back(). */
    #[Locked]
    public string $step = 'year';

    /** The financial year's first month, 1 to 12, as the select sends it. */
    public string $startMonth = '1';

    /** The switch-over date as typed (Y-m-d). */
    public string $switchOverDate = '';

    /** @var array<array-key, mixed> the template bank's new name, then each bank to add (text, unless a client sends otherwise) */
    public array $bankAccounts = [];

    public function mount(): void
    {
        $this->requirePermission(self::PERMISSION);

        $this->switchOverDate = app(SchoolClock::class)->today()->startOfMonth()->toDateString();
        $this->bankAccounts = [self::templateMoneyAccounts()[MoneyKind::Bank->value][0] ?? ''];
    }

    public function next(): void
    {
        $this->requirePermission(self::PERMISSION);

        if ($this->step === 'year' && ! $this->attempt(fn () => CompleteBooksSetup::checkDates(...[...$this->dates(), app(SchoolClock::class)->today()]), fields: self::FIELDS)) {
            return;
        }

        $this->step = self::STEPS[min(self::index($this->step) + 1, count(self::STEPS) - 1)];
    }

    public function back(): void
    {
        $this->step = self::STEPS[max(0, self::index($this->step) - 1)];
        $this->resetErrorBag();
    }

    public function addBank(): void
    {
        if (count($this->bankAccounts) < CompleteBooksSetup::MAX_BANKS) {
            $this->bankAccounts[] = '';
        }
    }

    /** Removes a bank to add (the first, the template's bank, stays). */
    public function removeBank(int $index): void
    {
        if ($index > 0 && array_key_exists($index, $this->bankAccounts)) {
            array_splice($this->bankAccounts, $index, 1);
        }
    }

    /** The last step's confirm. */
    public function save(): void
    {
        $this->requirePermission(self::PERMISSION);

        $done = $this->attempt(function (): void {
            [$yearStartsOn, $switchOverDate] = $this->dates();
            app(CompleteBooksSetup::class)->handle($yearStartsOn, $switchOverDate, $this->bankNames());
        }, fields: self::FIELDS);

        if ($done) {
            $this->finishSave(__('ledger.books.saved'), 'ledger.books.setup');
        }
    }

    public function render(): View
    {
        $complete = app(BooksSetupState::class)->isComplete();
        $open = $complete ? null : $this->step;

        return view('ledger::livewire.books-setup', [
            'complete' => $complete,
            'steps' => self::STEPS,
            'index' => self::index($this->step),
            'months' => $open === 'year' ? self::months() : [],
            'template' => $open === 'chart' ? self::templateRows() : [],
            'moneyAccounts' => $open === 'banks' ? self::templateMoneyAccounts() : [],
            'yearPreview' => $open === 'banks' ? $this->yearPreview() : null,
            'canAddBank' => count($this->bankAccounts) < CompleteBooksSetup::MAX_BANKS,
            'done' => $complete ? $this->done() : null,
        ])->title(__('ledger.books.title'));
    }

    /** $step's place in STEPS (a step not among them, which #[Locked] keeps out, is the first). */
    private static function index(string $step): int
    {
        $index = array_search($step, self::STEPS, true);

        return is_int($index) ? $index : 0;
    }

    /**
     * The bank names as typed; anything that is not text is refused under its field.
     *
     * @return list<string>
     */
    private function bankNames(): array
    {
        $names = [];
        foreach (array_values($this->bankAccounts) as $index => $name) {
            $names[] = is_string($name) ? $name : throw new FieldError("bank_accounts.{$index}", 'ledger.account.name_required');
        }

        return $names;
    }

    /**
     * The year's start (the start month on or before the switch-over date) and the switch-over date, as typed.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function dates(): array
    {
        if (! FieldInput::isDate($this->switchOverDate)) {
            throw new FieldError('switch_over_date', 'ledger.books.switch_over_required');
        }

        $month = filter_var($this->startMonth, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
        if (! is_int($month)) {
            throw new FieldError('year_starts_on', 'ledger.books.start_month_required');
        }

        $switchOver = CarbonImmutable::parse($this->switchOverDate);

        return [CompleteBooksSetup::yearContaining($month, $switchOver), $switchOver];
    }

    /** @return array{from: string, to: string, date: string}|null the year the choices make, and the switch-over date, for the last step */
    private function yearPreview(): ?array
    {
        try {
            [$start, $switchOver] = $this->dates();
        } catch (FieldError) {
            return null;
        }

        return ['from' => $start->translatedFormat('j F Y'), 'to' => $start->addYear()->subDay()->translatedFormat('j F Y'), 'date' => $switchOver->translatedFormat('j F Y')];
    }

    /**
     * What setup made, read back.
     *
     * @return array{switchOver: string, years: list<array{name: string, from: string, to: string}>, accounts: int, money: list<array{code: string, name: string}>, ledger: 'on'|'off', next: list<array{label: string, url: string, on: bool}>}
     */
    private function done(): array
    {
        $years = [];
        foreach (FiscalYear::query()->orderBy('starts_on')->get() as $year) {
            $years[] = ['name' => $year->name, 'from' => $year->starts_on->translatedFormat('j F Y'), 'to' => $year->ends_on->translatedFormat('j F Y')];
        }
        $money = [];
        foreach (LedgerAccount::query()->whereNotNull('money_kind')->whereNull('archived_at')->orderBy('code')->get() as $account) {
            $money[] = ['code' => $account->code, 'name' => $account->name];
        }

        return [
            'switchOver' => app(BooksSetupState::class)->switchOverDate()?->translatedFormat('j F Y') ?? '',
            'years' => $years,
            'accounts' => LedgerAccount::query()->count(),
            'money' => $money,
            'ledger' => app(SchoolModules::class)->isOn('ledger') ? 'on' : 'off',
            'next' => $this->nextModules(),
        ];
    }

    /**
     * The modules that need the ledger and have a start page the user may open, from the manifests: each one's name
     * (`<key>.module.name`), the link to its start route, and whether it is on.
     *
     * @return list<array{label: string, url: string, on: bool}>
     */
    private function nextModules(): array
    {
        $school = app(CurrentSchool::class)->require();
        $next = [];
        foreach (app(ModuleList::class)->switchable() as $manifest) {
            $switch = $manifest->switch;
            if ($switch === null || $switch->startRoute === null || ! in_array('ledger', $switch->requires, true)
                || ($switch->setupPermission !== null && ! $this->may($switch->setupPermission))) {
                continue;
            }
            $next[] = ['label' => __("{$manifest->key}.module.name"), 'url' => route($switch->startRoute, ['school' => $school]), 'on' => app(SchoolModules::class)->isOn($manifest->key)];
        }

        return $next;
    }

    /** @return array<int, string> month number => its name (the select sends the number as a string) */
    private static function months(): array
    {
        $months = [];
        foreach (range(1, 12) as $month) {
            $months[$month] = CarbonImmutable::createStrict(2000, $month, 1)->translatedFormat('F');
        }

        return $months;
    }

    /** @return list<array{code: string, name: string, type: string, group: bool, child: bool}> the template's accounts */
    private static function templateRows(): array
    {
        $rows = [];
        foreach (ApplyChartTemplate::template()['accounts'] as [$code, $name, $type, $parent, $postable]) {
            $rows[] = ['code' => $code, 'name' => $name, 'type' => (string) __("ledger.account_type.{$type->value}"), 'group' => ! $postable, 'child' => $parent !== null];
        }

        return $rows;
    }

    /** @return array<string, list<string>> money kind => the template's account names of that kind */
    private static function templateMoneyAccounts(): array
    {
        $names = [];
        foreach (ApplyChartTemplate::template()['accounts'] as [, $name, , , , , , $money]) {
            if ($money !== null) {
                $names[$money->value][] = $name;
            }
        }

        return $names;
    }
}
