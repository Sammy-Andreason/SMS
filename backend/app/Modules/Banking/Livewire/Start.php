<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire;

use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Support\BankingReady;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/banking/start`: the page that switches Banking on (switch.startRoute), linked from Books setup's done page, as
 * Payables' start page. Until Books setup is complete it says so and links there. Then one button switches Banking on
 * (SwitchBankingOn); once on, it links the bank accounts, the transfers and the adjustments. Switched off by the school
 * admin, it says only they switch it back on. banking.account.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Start extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    public function mount(): void
    {
        $this->requirePermission(BankingPermission::ACCOUNT);
    }

    public function save(): void
    {
        $this->requirePermission(BankingPermission::ACCOUNT);

        if ($this->attempt(fn () => app(SwitchBankingOn::class)->handle())) {
            $this->finishSave(__('banking.start.saved'), 'banking.start');
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $modules = app(SchoolModules::class);
        $records = $this->may(BankingPermission::TRANSFER);

        return view('banking::livewire.start', [
            'booksReady' => app(BankingReady::class)->booksComplete(),
            'booksUrl' => $this->may('ledger.setup.manage') ? route('ledger.books.setup', ['school' => $school]) : null,
            'on' => $modules->isOn('banking'),
            // Switched on once and off since (a school_modules row with no date): only the school admin switches back.
            'switchedOff' => $modules->row('banking') !== null && ! $modules->isOn('banking'),
            'ledgerOn' => $modules->isOn('ledger'),
            'accountsUrl' => route('banking.accounts', ['school' => $school]),
            'transferUrl' => $records ? route('banking.transfers.create', ['school' => $school]) : null,
            'adjustmentUrl' => $records ? route('banking.adjustments.create', ['school' => $school]) : null,
            'transfersUrl' => route('banking.transfers', ['school' => $school]),
            'adjustmentsUrl' => route('banking.adjustments', ['school' => $school]),
        ])->title(__('banking.start.title'));
    }
}
