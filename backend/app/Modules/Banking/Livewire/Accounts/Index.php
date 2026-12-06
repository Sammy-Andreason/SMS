<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Accounts;

use App\Modules\Banking\Actions\EnsureBankAccounts;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\RouteAccess;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/banking/accounts` (design 7.2 "Bank accounts"; plan F1, M12): the school's banks, each with its bank's name, branch
 * and the ending of its account number (the number itself is never shown), opening its details. Opening the screen
 * makes the details row of a bank added to the chart since (EnsureBankAccounts). A bank is added in the chart of
 * accounts (the Ledger's Add bank account), which the screen links for whoever may open it. banking.account.manage.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission, WithDataTable;

    public function mount(): void
    {
        $this->requirePermission(BankingPermission::ACCOUNT);
        app(EnsureBankAccounts::class)->handle();
    }

    /** @return Builder<BankAccount> */
    protected function query(): Builder
    {
        // The banks of the chart that are live: an archived bank's details stay, unlisted.
        return BankAccount::query()->whereIn('ledger_account_id', array_keys($this->banks()));
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        $school = app(CurrentSchool::class)->require();

        return [
            Column::make('bank_name', 'banking.accounts.bank_name')->sortable()->searchable('branch')
                ->link(fn (BankAccount $row): string => route('banking.accounts.edit', ['school' => $school, 'account' => $row])),
            Column::make('ledger_account_id', 'banking.accounts.ledger_account')->format(fn (BankAccount $row): string => $this->banks()[$row->ledger_account_id] ?? ''),
            Column::make('branch', 'banking.accounts.branch')->format(fn (BankAccount $row): string => $row->branch ?? ''),
            // Only the end of the account number: the number itself is never shown.
            Column::make('account_no_last4', 'banking.accounts.account_no')
                ->format(fn (BankAccount $row): string => $row->account_no_last4 === null ? '' : (string) __('banking.accounts.ending', ['last4' => $row->account_no_last4])),
        ];
    }

    /** @var array<string, string>|null the live banks, read once a request */
    private ?array $banks = null;

    /** @return array<string, string> */
    private function banks(): array
    {
        return $this->banks ??= app(BankingAccounts::class)->banks();
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::ACCOUNT);
        $addBank = app(RouteAccess::class)->mayOpen('ledger.accounts') ? route('ledger.accounts', ['school' => app(CurrentSchool::class)->require()]) : null;

        return view('banking::livewire.accounts.index', ['table' => $this->table(), 'addBankUrl' => $addBank])->title(__('banking.accounts.title'));
    }
}
