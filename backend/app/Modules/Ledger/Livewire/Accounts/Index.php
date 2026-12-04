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

    /** The new bank account's name, typed in the Add bank account dialog. */
    public string $bankName = '';

    public function mount(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
    }

    public function askArchive(string $id): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
        $this->ask('archive', self::accountOf($id)->id);
    }

    public function archive(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
        $this->confirmed('archive');
    }

    public function askRestore(string $id): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
        $this->ask('restore', self::accountOf($id)->id);
    }

    public function restore(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
        $this->confirmed('restore');
    }

    public function askAddBank(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
        $this->ask('add_bank');
    }

    public function addBank(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);

        if ($this->asked('add_bank') === null) {
            return;
        }

        $bank = $this->handleFieldErrors(fn (): LedgerAccount => app(AddBankAccount::class)->handle($this->bankName), fields: ['name' => 'bankName']);

        if ($bank === null) {
            // A refusal of the name shows in the dialog; any other above the chart.
            if ($this->refusedField !== 'bankName') {
                $this->closeKeepingErrors();
            }

            return;
        }

        $this->stopAsking();
        $this->showSaved(__('ledger.accounts.bank_added', ['account' => $bank->code.' '.$bank->name]));
    }

    protected function seedAsking(string $question): void
    {
        $this->bankName = '';
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $asked = $this->asking === 'archive' || $this->asking === 'restore' ? LedgerAccount::query()->find($this->askingAbout) : null;

        return view('ledger::livewire.accounts', [
            'rows' => array_map(fn (array $row): array => [
                ...$row,
                'type' => __('ledger.account_type.'.$row['account']->type->value),
                'money' => $row['account']->money_kind === null ? '' : __('ledger.money_kind.'.$row['account']->money_kind->value),
            ], ChartReads::tree()),
            'askedLabel' => $asked === null ? '' : $asked->code.' '.$asked->name,
            'tabUrls' => self::tabUrls(),
            'school' => $school,
            'addUrl' => route('ledger.accounts.create', ['school' => $school]),
        ])->title(__('ledger.accounts.title'));
    }

    /**
     * Archives or restores ($question) the account the dialog was opened about, then closes it; a refusal shows
     * above the chart.
     */
    private function confirmed(string $question): void
    {
        $id = $this->asked($question);
        if ($id === null) {
            return;
        }
        $account = self::accountOf($id);

        $done = $this->attempt(fn () => $question === 'archive'
            ? app(ArchiveAccount::class)->handle($account)
            : app(RestoreAccount::class)->handle($account));

        if ($done) {
            $this->stopAsking();
            $label = $account->code.' '.$account->name;
            $this->showSaved($question === 'archive' ? __('ledger.accounts.archived', ['account' => $label]) : __('ledger.accounts.restored', ['account' => $label]));

            return;
        }

        $this->closeKeepingErrors();
    }

    /**
     * The chart's two tabs, the accounts and the mappings, each a link.
     *
     * @return array<string, string>
     */
    public static function tabUrls(): array
    {
        $school = app(CurrentSchool::class)->require();

        return ['accounts' => route('ledger.accounts', ['school' => $school]), 'mappings' => route('ledger.mappings', ['school' => $school])];
    }

    /** The current school's account $id; another school's, or no account, is a 404. */
    private static function accountOf(string $id): LedgerAccount
    {
        return Str::isUuid($id) ? LedgerAccount::query()->findOrFail($id) : abort(404);
    }
}
