<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Accounts;

use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\RestoreAccount;
use App\Modules\Ledger\Actions\SaveAccount;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\ChartReads;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/books/accounts`: the chart of accounts as a tree by code (design 7.2), each account with its type, whether it
 * takes entries or is a group, its money kind and its balance today (ChartReads::tree); an archived one struck
 * through. Archive and Restore on each row (ArchiveAccount, RestoreAccount) and "Add bank account" (AddBankAccount)
 * each after a confirm dialog (AsksToConfirm); Add account opens the form. A refusal shows above the chart.
 * ledger.setup.manage, re-checked on every write.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    /** The questions the confirm dialog asks. */
    private const array QUESTIONS = ['archive', 'restore', 'add_bank'];

    /** The new bank account's name, typed in the Add bank account dialog. */
    public string $bankName = '';

    public function mount(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
    }

    /**
     * Opens the confirm dialog for $question: `archive` or `restore` about the account $id, or `add_bank`. Any other
     * question is a 404, as is an account that is not the school's.
     */
    public function askAbout(string $question, string $id = ''): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);

        abort_unless(in_array($question, self::QUESTIONS, true), 404);
        $this->ask($question, $question === 'add_bank' ? '' : self::accountOf($id)->id);
    }

    /** The open dialog's confirm: archives, restores or adds the bank account it was opened for. */
    public function confirm(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);

        if ($this->asking === 'add_bank') {
            $this->addBank();
        } elseif ($this->asking === 'archive' || $this->asking === 'restore') {
            $this->archiveOrRestore($this->asking);
        }
    }

    protected function seedAsking(string $question): void
    {
        $this->bankName = '';
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $rows = [];
        $askedLabel = '';
        foreach (ChartReads::tree() as $row) {
            $account = $row['account'];
            $rows[] = [
                ...$row,
                'label' => $account->label(),
                'type' => __('ledger.account_type.'.$account->type->value),
                'money' => $account->money_kind === null ? '' : __('ledger.money_kind.'.$account->money_kind->value),
            ];
            if ($account->id === $this->askingAbout) {
                $askedLabel = $account->label();
            }
        }

        return view('ledger::livewire.accounts', [
            'rows' => $rows,
            'askedLabel' => $askedLabel,
            'school' => $school,
            'addUrl' => route('ledger.accounts.create', ['school' => $school]),
        ])->title(__('ledger.accounts.title'));
    }

    /** Adds the bank account named in the dialog (AddBankAccount); a refusal of the name shows in the dialog. */
    private function addBank(): void
    {
        $bank = $this->handleFieldErrors(fn (): LedgerAccount => app(AddBankAccount::class)->handle($this->bankName), fields: ['name' => 'bankName']);

        if ($bank === null) {
            // A refusal of the name shows in the dialog; any other above the chart.
            if ($this->refusedField !== 'bankName') {
                $this->closeKeepingErrors();
            }

            return;
        }

        $this->stopAsking();
        $this->showSaved(__('ledger.accounts.bank_added', ['account' => $bank->label()]));
    }

    /**
     * Archives or restores ($question) the account the dialog was opened about, then closes it; a refusal shows
     * above the chart.
     */
    private function archiveOrRestore(string $question): void
    {
        $account = self::accountOf($this->askingAbout);

        $done = $this->attempt(fn () => $question === 'archive'
            ? app(ArchiveAccount::class)->handle($account)
            : app(RestoreAccount::class)->handle($account));

        if ($done) {
            $this->stopAsking();
            $this->showSaved($question === 'archive' ? __('ledger.accounts.archived', ['account' => $account->label()]) : __('ledger.accounts.restored', ['account' => $account->label()]));

            return;
        }

        $this->closeKeepingErrors();
    }

    /** The current school's account $id; another school's, or no account, is a 404. */
    private static function accountOf(string $id): LedgerAccount
    {
        return Str::isUuid($id) ? LedgerAccount::query()->findOrFail($id) : abort(404);
    }
}
