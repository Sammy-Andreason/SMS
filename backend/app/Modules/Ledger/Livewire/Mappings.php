<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Actions\SaveAccount;
use App\Modules\Ledger\Actions\SetMapping;
use App\Modules\Ledger\Livewire\Accounts\Index as AccountIndex;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\ChartReads;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/books/mappings`: each mapping key the chart template declares, in words, with the account it posts to (design
 * 3.11, 7.2), and Change: a picker of the live postable accounts of the key's type and party kind, saved by
 * SetMapping. A key whose account has journal lines shows as fixed, with no Change. ledger.setup.manage, re-checked
 * on every write.
 */
#[Layout('ui::layouts.school')]
class Mappings extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    /** The key being changed ('' when none). Set only by change(). */
    #[Locked]
    public string $changing = '';

    /** The account picked for it. An account picked, so not named `...Id`. */
    public string $account = '';

    public function mount(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
    }

    public function change(string $key): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);
        $this->resetErrorBag();

        $current = AccountMapping::query()->where('mapping_key', $key)->first()->account_id ?? '';

        // A key not in the template, or one whose account has lines (shown fixed, with no Change), opens nothing.
        if (! array_key_exists($key, SetMapping::keys()) || ($current !== '' && ChartReads::withLines([$current]) !== [])) {
            $this->changing = '';

            return;
        }

        $this->changing = $key;
        $this->account = $current;
    }

    public function cancel(): void
    {
        $this->changing = '';
        $this->account = '';
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->requirePermission(SaveAccount::PERMISSION);

        if ($this->changing === '') {
            return;
        }
        $key = $this->changing;

        if ($this->attempt(fn () => app(SetMapping::class)->handle($key, $this->account))) {
            $this->cancel();
            $this->showSaved(__('ledger.mappings.saved', ['key' => __('ledger.mapping_key.'.$key)]));
        }
    }

    public function render(): View
    {
        $mapped = [];
        foreach (AccountMapping::query()->with('account')->get() as $mapping) {
            $mapped[$mapping->mapping_key] = $mapping->account;
        }
        $withLines = ChartReads::withLines(array_values(array_map(fn (LedgerAccount $account): string => $account->id, $mapped)));

        $rows = [];
        foreach (array_keys(SetMapping::keys()) as $key) {
            $account = $mapped[$key] ?? null;
            $rows[$key] = [
                'label' => __('ledger.mapping_key.'.$key),
                'account' => $account === null ? null : $account->code.' '.$account->name,
                'fixed' => $account !== null && in_array($account->id, $withLines, true),
            ];
        }

        return view('ledger::livewire.mappings', [
            'rows' => $rows,
            'options' => $this->changing === '' ? [] : self::options($this->changing),
            'tabUrls' => AccountIndex::tabUrls(),
        ])->title(__('ledger.mappings.title'));
    }

    /**
     * The accounts $key may point at, by SetMapping's own rule (fits()).
     *
     * @return array<string, string>
     */
    private static function options(string $key): array
    {
        [$type, $partyKind, $systemKey] = SetMapping::keys()[$key];
        $options = [];
        foreach (LedgerAccount::query()->postable()->where('type', $type)->orderBy('code')->get() as $account) {
            if (SetMapping::fits($account, $type, $partyKind, $systemKey)) {
                $options[$account->id] = $account->code.' '.$account->name;
            }
        }

        return $options;
    }
}
