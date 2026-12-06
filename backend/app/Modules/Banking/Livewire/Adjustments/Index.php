<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Adjustments;

use App\Modules\Banking\Actions\VoidBankAdjustment;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Forms\VoidsFromDialog;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\WithPages;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/banking/adjustments` (design 7.2 "Transfers and bank adjustments"; plan F1): the bank adjustments, newest first, in
 * the kit's report table: the day, the bank, money in or out, the account on the other side, the amount, what for, and a
 * voided one struck through with its note. Void on each row whoever VoidBankAdjustment::allows() (D20).
 * `?adjustment=<id>` shows one (a journal's source link). Read by whoever holds banking.report.view (its route); New
 * adjustment for banking.transfer.create.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use HandlesFieldErrors, RequiresPermission, VoidsFromDialog, WithPages;

    private const int PER_PAGE = 25;

    /** One adjustment only (a journal's source link), or '' for all. */
    #[Url]
    public string $adjustment = '';

    public function mount(): void
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
    }

    protected function requireVoidPage(): void
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
    }

    /** The list voids a row, never itself. */
    protected function mayAskVoid(): bool
    {
        return false;
    }

    protected function mayAskVoidOf(string $about): bool
    {
        $adjustment = Str::isUuid($about) ? BankAdjustment::query()->find($about) : null;

        return $adjustment !== null && app(VoidBankAdjustment::class)->allows($adjustment);
    }

    protected function voidWith(string $reason): string
    {
        $adjustment = BankAdjustment::query()->findOrFail((string) $this->asked('void'));
        app(VoidBankAdjustment::class)->handle($adjustment, $reason);

        return (string) __('banking.adjustments.voided', ['amount' => $adjustment->amount->format()]);
    }

    /** @return array<string, string> */
    protected function voidFields(): array
    {
        return ['adjustment' => 'formError'];
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $clock = app(SchoolClock::class);
        $query = BankAdjustment::query()->with('voidedBy')->orderByDesc('entry_date')->orderByDesc('recorded_at')->orderByDesc('id');
        if ($this->adjustment !== '') {
            $query->whereKey(Str::isUuid($this->adjustment) ? [$this->adjustment] : []);
        }
        [$adjustments, $more] = $this->pageOf($query->cursor(), self::PER_PAGE);
        $names = app(BankingAccounts::class)->labels(array_merge(...array_map(fn (BankAdjustment $a): array => [$a->bank_ledger_account_id, $a->counter_account_id], $adjustments)));
        $void = app(VoidBankAdjustment::class);

        $rows = [];
        $actions = [];
        foreach ($adjustments as $i => $adjustment) {
            $rows[] = [
                'date' => $adjustment->entry_date->format(Column::DATE_FORMAT),
                'bank' => $names[$adjustment->bank_ledger_account_id] ?? '',
                'direction' => __($adjustment->direction->labelKey()),
                'counter' => $names[$adjustment->counter_account_id] ?? '',
                'amount' => $adjustment->amount,
                'description' => $adjustment->description,
                'state' => $adjustment->voidedNote($clock) ?? '',
                'voided' => $adjustment->voided_at !== null,
            ];
            if ($void->allows($adjustment)) {
                $actions[$i] = [['label' => __('banking.adjustments.void'), 'method' => 'askVoidOf', 'argument' => $adjustment->id, 'danger' => true]];
            }
        }
        $voiding = $this->asked('void');
        $voided = $voiding === null ? null : BankAdjustment::query()->find($voiding);

        return view('banking::livewire.documents', [
            'title' => __('banking.adjustments.title'),
            'subtitle' => __('banking.adjustments.intro'),
            'columns' => [
                Column::make('date', 'banking.adjustment.date'),
                Column::make('bank', 'banking.adjustment.bank'),
                Column::make('direction', 'banking.adjustment.direction'),
                Column::make('counter', 'banking.adjustment.counter'),
                Column::make('amount', 'banking.adjustment.amount'),
                Column::make('description', 'banking.adjustment.description'),
                Column::make('state', 'banking.state'),
            ],
            'rows' => $rows,
            'rowActions' => $actions,
            'more' => $more,
            'one' => $this->adjustment !== '',
            'allUrl' => route('banking.adjustments', ['school' => $school]),
            'addUrl' => $this->addUrlFor(BankingPermission::TRANSFER, 'banking.adjustments.create'),
            'addLabel' => __('banking.adjustment.title'),
            'otherUrl' => route('banking.transfers', ['school' => $school]),
            'otherLabel' => __('banking.transfers.title'),
            'empty' => __('banking.adjustments.empty'),
            'voidConfirm' => $voided === null ? '' : __('banking.adjustments.void_confirm', ['amount' => $voided->amount->format(), 'date' => $voided->entry_date->format(Column::DATE_FORMAT)]),
            'voidLabel' => __('banking.adjustments.void'),
        ])->title(__('banking.adjustments.title'));
    }
}
