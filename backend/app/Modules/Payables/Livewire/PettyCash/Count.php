<?php

declare(strict_types=1);

namespace App\Modules\Payables\Livewire\PettyCash;

use App\Modules\Payables\Actions\RecordCashCount;
use App\Modules\Payables\Models\CashCount;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\PettyCashReads;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/payables/petty-cash/count` (design 3.15, 7.2 "Petty cash"; plan E4, M6): the cash counted in a petty cash float or
 * the cash box at the end of a day (today by default), beside the ledger's balance as of that day, and a note. Save
 * records it (RecordCashCount; it posts nothing) and opens the float's page. The month close checks the count on the
 * month's last day. payables.pettycash.spend: the accountant's.
 */
#[Layout('ui::layouts.school')]
class Count extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['money_account_id' => 'account', 'counted_amount' => 'counted'];

    /** The account counted (an id, chosen from those offered; the Action checks it). */
    public string $account = '';

    public string $countedOn = '';

    public string $counted = '';

    public string $note = '';

    public function mount(): void
    {
        $this->requirePermission(PayablesPermission::PETTY_CASH);
        $this->countedOn = app(SchoolClock::class)->today()->toDateString();
    }

    public function save(): void
    {
        $this->requirePermission(PayablesPermission::PETTY_CASH);

        $count = $this->handleFieldErrors(fn (): CashCount => app(RecordCashCount::class)->handle(
            $this->account,
            CarbonImmutable::parse(FieldInput::requiredDate($this->countedOn, new FieldError('countedOn', 'payables.cash_count.date_invalid'))),
            $this->money('counted'),
            $this->note,
        ), fields: self::FIELDS);

        if ($count !== null) {
            $this->finishSave(__('payables.cash_count.saved'), 'payables.petty_cash');
        }
    }

    public function render(): View
    {
        $this->requirePermission(PayablesPermission::PETTY_CASH);
        $accounts = app(PaymentAccounts::class)->counted();
        // The first account offered (the petty cash float) until one is chosen.
        if (! array_key_exists($this->account, $accounts)) {
            $this->account = (string) array_key_first($accounts);
        }
        $ledger = $this->account !== '' && FieldInput::isDate($this->countedOn)
            ? app(PettyCashReads::class)->balance($this->account, CarbonImmutable::parse($this->countedOn))->format()
            : null;

        return view('payables::livewire.petty-cash.count', [
            'accounts' => $accounts,
            'ledger' => $ledger,
            'backUrl' => route('payables.petty_cash', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('payables.cash_count.title'));
    }
}
