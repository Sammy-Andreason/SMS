<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Actions\SaveAccount;
use App\Modules\Ledger\Actions\SetMapping;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\ChartReads;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/books/mappings`: each mapping key the chart template declares, in words, with the account it posts to (design
 * 3.11, 7.2), and Change: a picker of the live postable accounts of the key's type and party kind, saved by
 * SetMapping. A key whose account has journal lines shows as fixed, with no Change. ledger.setup.manage, re-checked
 * on every write.
 *
 * @property-read array<string, array{id: string, label: string, fixed: bool}> $mappings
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
        $mapping = $this->mappings[$key] ?? null;

        // A key not in the template, or one whose account has lines (shown fixed, with no Change), opens nothing.
        if (! array_key_exists($key, SetMapping::keys()) || ($mapping['fixed'] ?? false)) {
            $this->changing = '';

            return;
        }

        $this->changing = $key;
        $this->account = $mapping['id'] ?? '';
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
            unset($this->mappings); // read again for this render: the key points elsewhere now
            $this->showSaved(__('ledger.mappings.saved', ['key' => __('ledger.mapping_key.'.$key)]));
        }
    }

    public function render(): View
    {
        $rows = [];
        foreach (array_keys(SetMapping::keys()) as $key) {
            $rows[$key] = [
                'label' => __('ledger.mapping_key.'.$key),
                'account' => $this->mappings[$key]['label'] ?? null,
                'fixed' => $this->mappings[$key]['fixed'] ?? false,
            ];
        }

        return view('ledger::livewire.mappings', [
            'rows' => $rows,
            'options' => $this->changing === '' ? [] : self::options($this->changing),
        ])->title(__('ledger.mappings.title'));
    }

    /**
     * Each mapping of the school by key: its account's id and label, and whether that account has journal lines
     * (then the mapping is fixed). Read once per request.
     *
     * @return array<string, array{id: string, label: string, fixed: bool}>
     */
    #[Computed]
    public function mappings(): array
    {
        $accounts = [];
        foreach (AccountMapping::query()->with('account')->get() as $mapping) {
            $accounts[$mapping->mapping_key] = $mapping->account;
        }
        $withLines = ChartReads::withLines(array_values(array_map(fn (LedgerAccount $account): string => $account->id, $accounts)));

        $mappings = [];
        foreach ($accounts as $key => $account) {
            $mappings[$key] = ['id' => $account->id, 'label' => $account->label(), 'fixed' => in_array($account->id, $withLines, true)];
        }

        return $mappings;
    }

    /**
     * The accounts $key may point at, by SetMapping's own rules: fits(), and for a per-party key none another such key
     * points at (sharedWith()).
     *
     * @return array<string, string>
     */
    private static function options(string $key): array
    {
        [$type, $partyKind, $systemKey] = SetMapping::keys()[$key];
        $options = [];
        foreach (LedgerAccount::query()->postable()->where('type', $type)->orderBy('code')->get() as $account) {
            if (SetMapping::fits($account, $type, $partyKind, $systemKey) && ($partyKind === null || SetMapping::sharedWith($key, $account->id) === null)) {
                $options[$account->id] = $account->label();
            }
        }

        return $options;
    }
}
