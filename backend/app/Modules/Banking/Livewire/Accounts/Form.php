<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Accounts;

use App\Modules\Banking\Actions\SaveBankAccount;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/banking/accounts/{account}/edit` (design 7.2 "Bank accounts"; plan F1): a bank account's details, the bank's name,
 * the branch and the account number, saved through SaveBankAccount (banking.account.manage, re-checked on save); from
 * F2 a link to its statement format (Accounts\Format). The number held is never sent to the browser: the form shows its ending, a blank field
 * keeps it, and a tick removes it (as a supplier's, Payables).
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** Action fields shown under another name here. */
    private const array FIELDS = ['bank_name' => 'bankName', 'account_no' => 'accountNo', 'account_no_clear' => 'clearAccountNo'];

    #[Locked]
    public string $recordId = '';

    /** The chart's name for the account, shown above the form. */
    #[Locked]
    public string $ledgerName = '';

    public string $bankName = '';

    public string $branch = '';

    /** A new number as typed; never filled from the record (the number stays out of the browser), blank keeps it. */
    public string $accountNo = '';

    /** Ticked: the number held is removed. */
    public bool $clearAccountNo = false;

    /** The ending of the number held, for "ending 5678"; null when none. */
    #[Locked]
    public ?string $accountNoLast4 = null;

    /** Whether the bank's statement format is saved, for the link to it. */
    #[Locked]
    public bool $formatSaved = false;

    public function mount(BankAccount $account): void
    {
        $this->requirePermission(BankingPermission::ACCOUNT);
        // A bank archived in the chart is off the list, and its details are not opened either.
        $this->ledgerName = app(BankingAccounts::class)->banks()[$account->ledger_account_id] ?? abort(404);
        $this->recordId = $account->id;
        $this->bankName = $account->bank_name;
        $this->branch = $account->branch ?? '';
        $this->accountNoLast4 = $account->account_no_last4;
        $this->formatSaved = $account->hasFormat();
    }

    public function save(): void
    {
        $this->requirePermission(BankingPermission::ACCOUNT);
        $account = BankAccount::query()->findOrFail($this->recordId);
        // Archived in the chart since the form opened: refused as mount() refuses it (F1 re-review m3).
        abort_unless(array_key_exists($account->ledger_account_id, app(BankingAccounts::class)->banks()), 404);

        $saved = $this->handleFieldErrors(fn (): BankAccount => app(SaveBankAccount::class)->handle($account, [
            'bank_name' => $this->bankName,
            'branch' => $this->branch,
            'account_no' => $this->accountNo,
            'account_no_clear' => $this->clearAccountNo,
        ]), fields: self::FIELDS);

        if ($saved !== null) {
            $this->finishSave(__('banking.accounts.saved', ['name' => $saved->bank_name]), 'banking.accounts');
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();

        return view('banking::livewire.accounts.form', [
            'backUrl' => route('banking.accounts', ['school' => $school]),
            'formatUrl' => route('banking.accounts.format', ['school' => $school, 'account' => $this->recordId]),
        ])->title(__('banking.accounts.edit', ['name' => $this->ledgerName]));
    }
}
