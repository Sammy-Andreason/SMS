<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Statements;

use App\Modules\Banking\Actions\DismissStatementImport;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\StatementImportStatus;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Authorization\AccessContext;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithPages;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/banking/statements` (design 7.2; plan F2): the statements imported, newest first (the bank, the period, the
 * opening and closing balances, how many lines were new of how many), each opening its page; and above them the
 * signed-in user's statements still being imported in the background or refused there, with why, and Dismiss on a
 * refused one (the page refreshes itself while one is waiting). banking.statement.import, checked on every request.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use HandlesFieldErrors, RequiresPermission, WithPages;

    /** How many of the user's background imports are shown. */
    public const int IMPORTS_SHOWN = 10;

    public function boot(): void
    {
        $this->requirePermission(BankingPermission::STATEMENT);
    }

    /** Clears a refused background import of the signed-in user's from the list (DismissStatementImport). */
    public function dismiss(string $importId): void
    {
        $import = Str::isUuid($importId) ? BankStatementImport::query()->find($importId) : null;
        $this->handleFieldErrors(fn () => app(DismissStatementImport::class)->handle($import ?? abort(404)), fields: ['import' => 'formError']);
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $names = app(BankingAccounts::class)->labels(array_values(array_filter(BankAccount::query()->pluck('ledger_account_id')->all(), is_string(...))));

        $bankName = fn (?BankAccount $bank): string => $bank === null ? '' : ($names[$bank->ledger_account_id] ?? $bank->bank_name);

        [$statements, $more] = $this->pageOfQuery(BankStatement::query()->with('bankAccount')
            ->orderByDesc('period_to')->orderByDesc('imported_at')->orderByDesc('id'));
        $rows = [];
        $links = [];
        foreach ($statements as $i => $statement) {
            $rows[] = [
                'bank' => $bankName($statement->bankAccount),
                'period' => ReportDates::rangeText($statement->period_from, $statement->period_to, 'banking.statement.period'),
                'opening' => $statement->openingShown(),
                'closing' => $statement->closingShown(),
                'lines' => (string) __('banking.statements.lines_cell', ['new' => $statement->new_line_count, 'count' => $statement->line_count]),
            ];
            $links[$i] = ['column' => 'period', 'url' => route('banking.statements.show', ['school' => $school, 'statement' => $statement->id])];
        }

        $imports = BankStatementImport::query()->with('bankAccount')
            ->where('uploaded_by_user_id', AccessContext::require(BankingPermission::STATEMENT)->userId)
            ->whereIn('status', [StatementImportStatus::Queued, StatementImportStatus::Failed])->whereNull('dismissed_at')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::IMPORTS_SHOWN)->get();
        $waiting = [];
        foreach ($imports as $import) {
            $waiting[] = [
                'id' => $import->id,
                'bank' => $bankName($import->bankAccount),
                'at' => ReportDates::dayText($import->created_at->toImmutable()),
                'queued' => $import->status->inProgress(),
                'messages' => $import->errorLines(),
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
