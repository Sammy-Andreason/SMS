<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Accounts;

use App\Modules\Ledger\Actions\NameMoneyAccount;
use App\Modules\Ledger\Actions\SaveAccount;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Support\AccountInUse;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\Options;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/books/accounts/new` and `/books/accounts/{account}/edit`: an account's code, name, type, group, whether it takes
 * entries, and its cash flow activity (SaveAccount, which checks them all). An account with journal lines shows its
 * code, type, group and postability as fixed (only the name and the activity change); a money account (bank, cash,
 * petty cash) shows only its name, renamed by NameMoneyAccount. ledger.setup.manage, re-checked on save.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public ?string $recordId = null;

    /** A money account: only its name is edited here. */
    #[Locked]
    public bool $money = false;

    /** An account with journal lines: its code, type, group and postability are shown, not changed. */
    #[Locked]
    public bool $fixed = false;

    /** An account whose type and postability are shown, not changed (AccountInUse::kindFixed, as SaveAccount refuses). */
    #[Locked]
    public bool $kindFixed = false;

    public string $code = '';

    public string $name = '';

    public string $type = '';

    /** The group's id ('' at the top). An account picked, so not named `...Id` (no locked id). */
    public string $parent = '';

    public bool $isPostable = true;

    /** The cash flow activity ('' for none). */
    public string $activity = '';

    public function mount(?LedgerAccount $account = null): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);

        if ($account?->exists) {
            $this->recordId = $account->id;
            $this->money = $account->money_kind !== null;
            $inUse = app(AccountInUse::class);
            $this->fixed = $inUse->hasLines($account->id);
            $this->kindFixed = $inUse->kindFixed($account);
            $this->code = $account->code;
            $this->name = $account->name;
            $this->type = $account->type->value;
            $this->parent = $account->parent_id ?? '';
            $this->isPostable = $account->is_postable;
            $this->activity = $account->cash_flow_activity->value ?? '';
        }
    }

    public function save(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
        $account = $this->recordId === null ? null : LedgerAccount::query()->whereKey($this->recordId)->firstOrFail();

        $saved = $this->handleFieldErrors(fn (): LedgerAccount => $account !== null && $this->money
            ? app(NameMoneyAccount::class)->handle($account, $this->name)
            : app(SaveAccount::class)->handle(
                $account,
                $this->code,
                $this->name,
                FieldInput::enum($this->type, AccountType::class, new FieldError('type', 'ledger.account.type_invalid')),
                $this->parent === '' ? null : $this->parent,
                $this->isPostable,
                $this->activity === '' ? null : FieldInput::enum($this->activity, CashFlowActivity::class, new FieldError('activity', 'ledger.account.activity_invalid')),
            ));

        if ($saved !== null) {
            $this->finishSave(__('ledger.accounts.saved', ['account' => $saved->code.' '.$saved->name]), 'ledger.accounts');
        }
    }

    public function render(): View
    {
        $title = $this->recordId === null ? __('ledger.accounts.add') : __('ledger.accounts.edit', ['account' => $this->code.' '.$this->name]);

        return view('ledger::livewire.account-form', [
            'title' => $title,
            'backUrl' => route('ledger.accounts', ['school' => app(CurrentSchool::class)->require()]),
            'typeOptions' => Options::fromEnum(AccountType::class, 'ledger.account_type.'),
            'activityOptions' => Options::fromEnum(CashFlowActivity::class, 'ledger.cash_flow.'),
            'groupOptions' => $this->groupOptions(),
        ])->title($title);
    }

    /**
     * The live groups an account may sit under (SaveAccount checks the type and that it is no account under this
     * one), as `code name (type)`.
     *
     * @return array<string, string>
     */
    private function groupOptions(): array
    {
        $options = [];
        foreach (LedgerAccount::query()->live()->where('is_postable', false)->orderBy('code')->get() as $group) {
            if ($group->id !== $this->recordId) {
                $options[$group->id] = $group->code.' '.$group->name.' ('.__('ledger.account_type.'.$group->type->value).')';
            }
        }

        return $options;
    }
}
