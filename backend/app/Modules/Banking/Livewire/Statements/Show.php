<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Statements;

use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Livewire\Accounts\Format;
use App\Modules\Banking\Livewire\Concerns\PagesByOffset;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\OpensFiles;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/banking/statements/{statement}` (design 7.2; plan F2): one imported statement: the bank, the period, the opening
 * and closing balances, who imported it and when, how many of its lines were new and how many were already imported
 * with an earlier statement, its new lines a page at a time in the file's order, and the file itself (opened through
 * a short-lived link, OpensFiles). banking.statement.import, checked on every request.
 */
#[Layout('ui::layouts.school')]
class Show extends Component
{
    use OpensFiles, PagesByOffset, RequiresPermission;

    public const int PER_PAGE = 100;

    #[Locked]
    public string $statementId = '';

    public function boot(): void
    {
        $this->requirePermission(BankingPermission::STATEMENT);
    }

    public function mount(BankStatement $statement): void
    {
        $this->statementId = $statement->id;
    }

    public function openStatementFile(): void
    {
        $this->openFile($this->statement()->file()->firstOrFail());
    }

    private function statement(): BankStatement
    {
        return BankStatement::query()->with(['bankAccount', 'importedBy'])->findOrFail($this->statementId);
    }

    public function render(): View
    {
        $statement = $this->statement();
        $bank = $statement->bankAccount;
        [$lines, $more] = $this->documentsPage(BankStatementLine::query()->where('bank_statement_id', $statement->id)->orderBy('line_no')->orderBy('id'), self::PER_PAGE);
        $balance = fn (Money $amount, BalanceSign $sign): string => (string) __('banking.balance.shown', ['amount' => $amount->format(), 'sign' => __($sign->labelKey())]);

        return view('banking::livewire.statements.show', [
            'bank' => $bank === null ? '' : (app(BankingAccounts::class)->labels([$bank->ledger_account_id])[$bank->ledger_account_id] ?? $bank->bank_name),
            'period' => ReportDates::rangeText($statement->period_from, $statement->period_to, 'banking.statement.period'),
            'opening' => $balance($statement->opening_balance_amount, $statement->opening_sign),
            'closing' => $balance($statement->closing_balance_amount, $statement->closing_sign),
            'importedBy' => $statement->importedBy->display_name ?? '',
            'importedOn' => ReportDates::dayText(ReportDates::calendarDay($statement->imported_at)),
            'counts' => __('banking.statement.counts', ['new' => $statement->new_line_count, 'known' => $statement->knownLineCount()]),
            'columns' => Format::lineColumns(),
            'rows' => array_map(fn (BankStatementLine $line): array => [
                'date' => ReportDates::dayText($line->txn_date),
                'description' => $line->description,
                'reference' => $line->reference,
                'in' => $line->money_in_amount->isZero() ? null : $line->money_in_amount,
                'out' => $line->money_out_amount->isZero() ? null : $line->money_out_amount,
                'balance' => $line->balance_amount === null || $line->balance_sign === null ? null : $line->balance_sign->signed($line->balance_amount),
            ], $lines),
            'more' => $more,
            'backUrl' => route('banking.statements', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('banking.statement.title', ['bank' => $bank->bank_name ?? '']));
    }
}
