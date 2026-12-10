<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Budgets;

use App\Modules\Ledger\Actions\CopyBudget;
use App\Modules\Ledger\Actions\SaveBudget;
use App\Modules\Ledger\Actions\SubmitBudget;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Reports\BudgetAgainstActual;
use App\Platform\Http\FieldError;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/books/budgets/new` and `/books/budgets/{budget}/edit` (design 3.13, 7.2; D49; plan G3): a budget's financial year,
 * name and grid: every income and expense account that takes postings, by code, with a Year column and one column per
 * month of the year (an account takes a figure for the year, spread evenly over the months, or figures by month, not
 * both; a deduction such as fee concessions is typed with a minus), each row's total, each column's total and the
 * budget's total. Save keeps it (SaveBudget); Submit saves it, then sends it to the principal (SubmitBudget). Once it is
 * no longer a draft it is shown read only, with its status: waiting, approved (in force, or replaced by a revision),
 * rejected with the principal's reason; a rejected or approved one offers Copy to a new draft (CopyBudget).
 * ledger.budget.manage.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $budgetId = '';

    /** The financial year's id (chosen, not a bound record: SaveBudget checks it is one of the school's). */
    public string $budgetYear = '';

    public string $name = '';

    /**
     * The grid: each account's figures as typed, by account id, then `year` or a month of the chosen year by its place
     * (`m1` its first month to `m12`). Keyed by place, not by a month's id, so a figure stays with the column it was
     * typed in when another year is chosen (live test I1: an input bound to the old year's month id kept writing there).
     * Named without `Id`: typed, not a bound record; SaveBudget checks every account and month.
     *
     * @var array<string, array<string, string>>
     */
    public array $cells = [];

    /** This request's read of the budget (false: not read yet); private, so never kept between requests. */
    private Budget|false|null $budget = false;

    /** @var EloquentCollection<int, FiscalPeriod>|null this request's months of the chosen year */
    private ?EloquentCollection $months = null;

    /** @var list<LedgerAccount>|null this request's accounts of the grid */
    private ?array $accounts = null;

    public function mount(?Budget $budget = null): void
    {
        $this->requirePermission(LedgerPermission::BUDGET_MANAGE);

        if ($budget?->exists) {
            $this->budgetId = $budget->id;
            $this->budgetYear = $budget->fiscal_year_id;
            $this->name = $budget->name;
            $keys = $this->months()->values()->map(fn (FiscalPeriod $month): string => $month->id)->flip()->all();
            foreach ($budget->lines()->get() as $line) {
                $key = $line->fiscal_period_id === null ? 'year' : 'm'.(($keys[$line->fiscal_period_id] ?? -1) + 1);
                $this->cells[$line->account_id][$key] = $line->figure()->formatShort();
            }

            return;
        }

        $this->budgetYear = BudgetAgainstActual::fiscalYear([])->id ?? FiscalYear::query()->orderByDesc('starts_on')->first()->id ?? '';
    }

    /**
     * A cell as the person types or leaves it (live test M11): a figure that is not one says so under it at once. The
     * browser sends one cell, or a whole row or the whole grid when the edit adds a row or a cell it had not sent before
     * (live re-test N2: then only the first cell typed in an empty grid was marked); every cell it carries is checked.
     */
    public function updatedCells(mixed $value, ?string $key = null): void
    {
        $this->checkCells($key === null ? 'cells' : "cells.{$key}", $value);
    }

    /** Each cell under $field (one cell, a row or the grid, as $value holds it) marked or cleared. */
    private function checkCells(string $field, mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                $this->checkCells("{$field}.{$key}", $inner);
            }

            return;
        }
        if (! is_string($value) || substr_count($field, '.') !== 2) {
            return;
        }
        $this->resetErrorBag($field);
        try {
            self::figure($value, $field);
        } catch (FieldError $e) {
            $this->addError($field, $e->message());
        }
    }

    /** Saves the budget as it is, and opens it on its own page. */
    public function save(): void
    {
        $this->requirePermission(LedgerPermission::BUDGET_MANAGE);

        $budget = $this->saveBudget();
        if ($budget !== null) {
            $this->finishSave(__('ledger.budget.saved'), 'ledger.budgets.edit', ['budget' => $budget->id]);
        }
    }

    /** Saves the budget, then sends it for the principal's decision. */
    public function submit(): void
    {
        $this->requirePermission(LedgerPermission::BUDGET_MANAGE);

        $budget = $this->saveBudget();
        if ($budget !== null && $this->attempt(fn () => app(SubmitBudget::class)->handle($budget))) {
            $this->finishSave(__('ledger.budget.submitted'), 'ledger.budgets.edit', ['budget' => $budget->id]);
        }
    }

    /** A rejected or approved budget copied to a new draft (plan M8), which then opens. */
    public function copy(): void
    {
        $this->requirePermission(LedgerPermission::BUDGET_MANAGE);
        $source = $this->current() ?? abort(404);

        $copy = $this->handleFieldErrors(fn (): Budget => app(CopyBudget::class)->handle($source));
        if ($copy !== null) {
            $this->finishSave(__('ledger.budget.copied'), 'ledger.budgets.edit', ['budget' => $copy->id]);
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $budget = $this->current();
        $status = $budget->status ?? BudgetStatus::Draft;
        $title = $budget === null ? __('ledger.budget.new') : $budget->name;
        $months = $this->months();

        return view('ledger::livewire.budgets.form', [
            'title' => $title,
            'budget' => $budget,
            'status' => $budget?->displayStatus(),
            'statusLabel' => $budget === null ? null : (string) __('ledger.budget.status.'.$budget->displayStatus()),
            'editable' => $status->isEditable(),
            'offerCopy' => $budget !== null && $status->isCopyable(),
            'years' => FiscalYear::query()->orderBy('starts_on')->pluck('name', 'id')->all(),
            'accounts' => $this->accounts(),
            'columns' => ['year' => (string) __('ledger.budget.column.year'), ...$months->values()->mapWithKeys(fn (FiscalPeriod $month, int $place): array => ['m'.($place + 1) => $month->starts_on->format('M')])->all()],
            'totals' => $this->totals(),
            'backUrl' => route('ledger.budgets', ['school' => $school]),
        ])->title($title);
    }

    /**
     * The chosen year's months in order (none while no year is chosen), read once a request.
     *
     * @return EloquentCollection<int, FiscalPeriod>
     */
    private function months(): EloquentCollection
    {
        return $this->months ??= Str::isUuid($this->budgetYear)
            ? FiscalPeriod::query()->where('fiscal_year_id', $this->budgetYear)->orderBy('starts_on')->get()
            : new EloquentCollection;
    }

    /** The budget this page is bound to, read once a request; null on a new one. */
    private function current(): ?Budget
    {
        if ($this->budget === false) {
            $this->budget = $this->budgetId === '' ? null : Budget::query()->findOrFail($this->budgetId);
        }

        return $this->budget;
    }

    /** Saves the grid (SaveBudget); a refusal shows under its figure or field, or above the grid. */
    private function saveBudget(): ?Budget
    {
        $budget = $this->handleFieldErrors(fn (): Budget => app(SaveBudget::class)->handle($this->current(), $this->budgetYear, $this->name, $this->typed()), fields: function (): array {
            $fields = ['lines' => 'formError', 'form' => 'formError', 'fiscal_year_id' => 'budgetYear', 'name' => 'name'];
            foreach ($this->cells as $accountId => $row) {
                foreach (array_keys($row) as $key) {
                    $fields["cells.{$accountId}.{$key}"] = "cells.{$accountId}.{$key}";
                }
            }

            return $fields;
        });
        if ($budget !== null) {
            $this->budgetId = $budget->id;
            $this->budget = $budget;
        }

        return $budget;
    }

    /**
     * The grid's figures as SaveBudget takes them, leaving out a cell left blank, each month cell resolved to the
     * chosen year's month in its place (a place the year does not have goes on as typed, which SaveBudget refuses). A
     * figure that is not one is refused under it.
     *
     * @return list<array{account_id: string, fiscal_period_id: ?string, amount: Money}>
     */
    private function typed(): array
    {
        $typed = [];
        $months = $this->months()->values();
        foreach ($this->cells as $accountId => $row) {
            foreach ($row as $key => $text) {
                $figure = self::figure($text, "cells.{$accountId}.{$key}");
                if ($figure === null) {
                    continue;
                }
                $place = preg_match('/^m([1-9]\d?)$/', (string) $key, $match) === 1 ? (int) $match[1] - 1 : null;
                $month = $key === 'year' ? null : ($place === null ? (string) $key : ($months->get($place)->id ?? (string) $key));
                $typed[] = ['account_id' => (string) $accountId, 'fiscal_period_id' => $month, 'amount' => $figure];
            }
        }

        return $typed;
    }

    /**
     * A typed figure: blank is none, a leading minus is below nothing (a deduction). Text that is not an amount is a
     * FieldError on $field when it is given, else nothing (the running totals read leniently).
     */
    private static function figure(string $text, ?string $field = null): ?Money
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $negative = str_starts_with($text, '-');
        try {
            $amount = Money::parse(ltrim($negative ? substr($text, 1) : $text));
        } catch (InvalidAmount) {
            return $field === null ? null : throw new FieldError($field, 'ui.money.invalid');
        }

        return $negative ? Money::zero()->minusAllowingNegative($amount) : $amount;
    }

    /**
     * The grid's totals, read leniently (a figure not yet readable counts as nothing, and `unreadable` says one is left
     * out: live test M11), formatted: each row's (its year figure and its months), each column's, and the budget's.
     *
     * @return array{rows: array<string, string>, columns: array<string, string>, all: string, unreadable: bool}
     */
    private function totals(): array
    {
        $rows = $columns = [];
        $all = Money::zero();
        $unreadable = false;
        foreach ($this->cells as $accountId => $row) {
            $sum = Money::zero();
            foreach ($row as $key => $text) {
                $figure = self::figure($text);
                $unreadable = $unreadable || ($figure === null && trim($text) !== '');
                $figure ??= Money::zero();
                $sum = $sum->plus($figure);
                $columns[$key] = ($columns[$key] ?? Money::zero())->plus($figure);
            }
            $rows[(string) $accountId] = $sum->formatShort();
            $all = $all->plus($sum);
        }

        return ['rows' => $rows, 'columns' => array_map(fn (Money $total): string => $total->formatShort(), $columns), 'all' => $all->formatShort(), 'unreadable' => $unreadable];
    }

    /**
     * The grid's accounts, read once a request: every income and expense account that takes postings, with any the
     * grid already names (archived since, shown as saved), by code.
     *
     * @return list<LedgerAccount>
     */
    private function accounts(): array
    {
        /** @var Collection<int, string> $named */
        $named = collect(array_keys($this->cells))->map(fn (int|string $id): string => (string) $id);

        return $this->accounts ??= array_values(LedgerAccount::query()
            ->whereIn('type', [AccountType::Income, AccountType::Expense])
            ->where(fn ($query) => $query->postable()->orWhereIn('id', $named->filter(fn (string $id): bool => Str::isUuid($id))->values()->all()))
            ->orderBy('code')->get()->all());
    }
}
