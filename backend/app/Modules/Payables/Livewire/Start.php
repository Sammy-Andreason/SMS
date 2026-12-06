<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire;

use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Support\PayablesReady;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/payables/start`: the page that switches Payables on (switch.startRoute), linked from Books setup's done page.
 * Until Books setup is complete it says so and links there. Then one button switches Payables on (SwitchPayablesOn);
 * once on, it links the suppliers, the bills, the suppliers' opening bills (E2b), Pay bills and the payments (E3), and petty cash (E4). Switched off by the school admin, it says only they switch it back on.
 * payables.supplier.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Start extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::SUPPLIER);
    }

    public function save(): void
    {
        $this->requirePermission(PayablesPermission::SUPPLIER);

        if ($this->attempt(fn () => app(SwitchPayablesOn::class)->handle())) {
            $this->finishSave(__('payables.start.saved'), 'payables.start');
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $modules = app(SchoolModules::class);

        return view('payables::livewire.start', [
            'booksReady' => app(PayablesReady::class)->booksComplete(),
            'booksUrl' => $this->may('ledger.setup.manage') ? route('ledger.books.setup', ['school' => $school]) : null,
            'on' => $modules->isOn('payables'),
            // Switched on once and off since (a school_modules row with no date): only the school admin switches back.
            'switchedOff' => $modules->row('payables') !== null && ! $modules->isOn('payables'),
            'ledgerOn' => $modules->isOn('ledger'),
            'suppliersUrl' => route('payables.suppliers', ['school' => $school]),
            'billsUrl' => $this->may('payables.bill.manage') ? route('payables.bills', ['school' => $school]) : null,
            'openingUrl' => $this->may('payables.bill.manage') ? route('payables.opening', ['school' => $school]) : null,
            'payUrl' => $this->may('payables.bill.pay') ? route('payables.pay', ['school' => $school]) : null,
            'paymentsUrl' => $this->may('payables.bill.pay') ? route('payables.payments', ['school' => $school]) : null,
            'pettyCashUrl' => $this->may('payables.pettycash.spend') ? route('payables.petty_cash', ['school' => $school]) : null,
        ])->title(__('payables.start.title'));
    }
}
