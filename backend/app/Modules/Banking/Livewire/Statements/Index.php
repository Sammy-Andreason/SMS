<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Statements;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Livewire\Concerns\PagesByOffset;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\StatementImportStatus;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Authorization\AccessContext;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/banking/statements` (design 7.2; plan F2): the statements imported, newest first (the bank, the period, the
 * opening and closing balances, how many lines were new of how many), each opening its page; and above them the
 * signed-in user's statements still being imported in the background or refused there, with why (the page refreshes
 * itself while one is waiting). banking.statement.import, checked on every request.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use PagesByOffset, RequiresPermission;

    /** How many of the user's background imports are shown. */
    public const int IMPORTS_SHOWN = 10;

    public function boot(): void
    {
        $this->requirePermission(BankingPermission::STATEMENT);
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $names = app(BankingAccounts::class)->labels(array_values(BankAccount::query()->get()->map(fn (BankAccount $bank): string => $bank->ledger_account_id)->all()));

        $bankName = fn (?BankAccount $bank): string => $bank === null ? '' : ($names[$bank->ledger_account_id] ?? $bank->bank_name);

        [$statements, $more] = $this->documentsPage(BankStatement::query()->with('bankAccount')
            ->orderByDesc('period_to')->orderByDesc('imported_at')->orderByDesc('id'));
        $rows = [];
        $links = [];
        foreach ($statements as $i => $statement) {
            $rows[] = [
                'bank' => $bankName($statement->bankAccount),
                'period' => ReportDates::rangeText($statement->period_from, $statement->period_to, 'banking.statement.period'),
                'opening' => $statement->opening_sign->signed($statement->opening_balance_amount),
                'closing' => $statement->closing_sign->signed($statement->closing_balance_amount),
                'lines' => (string) __('banking.statements.lines_cell', ['new' => $statement->new_line_count, 'count' => $statement->line_count]),
            ];
            $links[$i] = ['column' => 'period', 'url' => route('banking.statements.show', ['school' => $school, 'statement' => $statement->id])];
        }

        $imports = BankStatementImport::query()->with('bankAccount')
            ->where('uploaded_by_user_id', AccessContext::require(BankingPermission::STATEMENT)->userId)
            ->whereIn('status', [StatementImportStatus::Queued, StatementImportStatus::Failed])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::IMPORTS_SHOWN)->get();
        $waiting = [];
        foreach ($imports as $import) {
            $errors = $import->errors;
            ksort($errors);
            $messages = [];
            foreach ($errors as $row => $reasons) {
                foreach ($reasons as $reason) {
                    $messages[] = $row === 0 ? $reason : (string) __('banking.statement.row', ['row' => (string) $row, 'reason' => $reason]);
                }
            }
            $waiting[] = [
                'bank' => $bankName($import->bankAccount),
                'at' => ReportDates::dayText($import->created_at->toImmutable()),
                'queued' => $import->status === StatementImportStatus::Queued,
                'messages' => $messages,
            ];
        }

        return view('banking::livewire.statements.index', [
            'columns' => [
                Column::make('bank', 'banking.statements.bank'),
                Column::make('period', 'banking.statement.period_label'),
                Column::make('opening', 'banking.statement.opening'),
                Column::make('closing', 'banking.statement.closing'),
                Column::make('lines', 'banking.statements.lines'),
            ],
            'rows' => $rows,
            'links' => $links,
            'more' => $more,
            'waiting' => $waiting,
            'polling' => in_array(true, array_column($waiting, 'queued'), true),
            'importUrl' => route('banking.statements.import', ['school' => $school]),
        ])->title(__('banking.statements.title'));
    }
}
