<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Adjustments;

use App\Modules\Banking\Actions\VoidBankAdjustment;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Livewire\Concerns\ListsVoidableDocuments;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Support\BankingAccounts;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/banking/adjustments` (design 7.2 "Transfers and bank adjustments"; plan F1): the bank adjustments, newest first, in
 * the kit's report table: the bank's day, the bank, money in or out, the account on the other side, the amount, what
 * for, and a voided one struck through with its note (one posted on another day says so). Void on each row whoever
 * VoidBankAdjustment::allows() (D20). `?adjustment=<id>` shows one (a journal's source link). Read by whoever holds
 * banking.report.view (Concerns\ListsVoidableDocuments); New adjustment for banking.transfer.create.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use ListsVoidableDocuments;

    /** One adjustment only (a journal's source link), or '' for all. */
    #[Url]
    public string $adjustment = '';

    protected function document(string $id): ?Model
    {
        return BankAdjustment::query()->find($id);
    }

    protected function mayVoid(Model $document): bool
    {
        return $document instanceof BankAdjustment && app(VoidBankAdjustment::class)->allows($document);
    }

    protected function voidDocument(Model $document, string $reason): string
    {
        $adjustment = $document instanceof BankAdjustment ? $document : abort(404);
        app(VoidBankAdjustment::class)->handle($adjustment, $reason);

        return (string) __('banking.adjustments.voided', ['amount' => $adjustment->amount->format()]);
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $clock = app(SchoolClock::class);
        [$adjustments, $more] = $this->documentsPage(self::onlyOne(BankAdjustment::query()->with('voidedBy'), $this->adjustment)
            ->orderByDesc('adjusted_on')->orderByDesc('recorded_at')->orderByDesc('id'));
        $names = app(BankingAccounts::class)->labels(array_merge(...array_map(fn (BankAdjustment $a): array => [$a->bank_ledger_account_id, $a->counter_account_id], $adjustments)));

        $rows = [];
        $actions = [];
        foreach ($adjustments as $i => $adjustment) {
            $rows[] = [
                'date' => $adjustment->adjusted_on->format(Column::DATE_FORMAT),
                'bank' => $names[$adjustment->bank_ledger_account_id] ?? '',
                'direction' => __($adjustment->direction->labelKey()),
                'counter' => $names[$adjustment->counter_account_id] ?? '',
                'amount' => $adjustment->amount,
                'description' => $adjustment->description,
                'state' => $adjustment->voidedNote($clock) ?? ($adjustment->entry_date->equalTo($adjustment->adjusted_on) ? '' : __('banking.posted_on', ['date' => $adjustment->entry_date->format(Column::DATE_FORMAT)])),
                'voided' => $adjustment->voided_at !== null,
            ];
            $actions[$i] = $this->voidButton($adjustment, __('banking.adjustments.void'));
        }
        $voided = ($voiding = $this->asked('void')) === null ? null : BankAdjustment::query()->find($voiding);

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
            'rowActions' => array_filter($actions),
            'more' => $more,
            'one' => $this->adjustment !== '',
            'allUrl' => route('banking.adjustments', ['school' => $school]),
            'addUrl' => $this->addUrlFor(BankingPermission::TRANSFER, 'banking.adjustments.create'),
            'addLabel' => __('banking.adjustment.title'),
            'otherUrl' => route('banking.transfers', ['school' => $school]),
            'otherLabel' => __('banking.transfers.title'),
            'empty' => __('banking.adjustments.empty'),
            'voidConfirm' => $voided === null ? '' : __('banking.adjustments.void_confirm', ['amount' => $voided->amount->format(), 'date' => $voided->adjusted_on->format(Column::DATE_FORMAT)]),
            'voidLabel' => __('banking.adjustments.void'),
        ])->title(__('banking.adjustments.title'));
    }
}
