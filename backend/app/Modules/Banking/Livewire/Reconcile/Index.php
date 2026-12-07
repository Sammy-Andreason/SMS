<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Reconcile;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/banking/reconcile` (design 7.2 "Reconcile"; plan F3b): each live bank of the school, opening its Reconcile screen,
 * with how many of its statement lines are not yet matched, how many proposals wait to be confirmed, how many matches
 * point to an entry voided since, and its last completed reconciliation (none until F4 records them). Only the banks
 * whose details row exists are listed: the screen writes nothing, so a bank added to the chart since shows once the
 * accountant opens the bank accounts (EnsureBankAccounts). Read by whoever holds banking.report.view.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use RequiresPermission;

    public function mount(): void
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $banks = app(BankingAccounts::class)->banks();
        $reads = app(MatchReads::class);

        $rows = [];
        $links = [];
        foreach (BankAccount::query()->whereIn('ledger_account_id', array_keys($banks))->orderBy('bank_name')->orderBy('id')->get() as $i => $bank) {
            $rows[] = [
                'bank' => $bank->bank_name,
                'account' => $banks[$bank->ledger_account_id],
                ...$reads->counts($bank),
                // F4 records completed reconciliations; until then no bank has one.
                'last' => (string) __('banking.reconcile.never'),
            ];
            $links[$i] = ['column' => 'bank', 'url' => route('banking.reconcile', ['school' => $school, 'account' => $bank])];
        }

        return view('banking::livewire.reconcile.index', [
            'columns' => [
                Column::make('bank', 'banking.reconcile.bank'),
                Column::make('account', 'banking.reconcile.ledger_account'),
                Column::make('unmatched', 'banking.reconcile.unmatched_count'),
                Column::make('proposed', 'banking.reconcile.proposed_count'),
                Column::make('stale', 'banking.reconcile.stale_count'),
                Column::make('last', 'banking.reconcile.last'),
            ],
            'rows' => $rows,
            'links' => $links,
        ])->title(__('banking.reconcile.index_title'));
    }
}
