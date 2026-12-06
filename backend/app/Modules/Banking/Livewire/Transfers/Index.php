<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Transfers;

use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Livewire\Concerns\ListsVoidableDocuments;
use App\Modules\Banking\Models\MoneyTransfer;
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
 * `/banking/transfers` (design 7.2 "Transfers and bank adjustments"; plan F1): the school's transfers, newest first,
 * in the kit's report table: the day, from and to, the amount, the reference, what for, and a voided one struck through
 * with its note (a transfer posted on another day says so). Void (with a reason, in the kit's dialog) on each row
 * whoever VoidTransfer::allows() (D20: the accountant on the school day it was recorded, the principal after).
 * `?transfer=<id>` shows one transfer (a journal's source link). Read by whoever holds banking.report.view (its route,
 * Concerns\ListsVoidableDocuments); New transfer for banking.transfer.create.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use ListsVoidableDocuments;

    /** One transfer only (a journal's source link), or '' for all. */
    #[Url]
    public string $transfer = '';

    protected function document(string $id): ?Model
    {
        return MoneyTransfer::query()->find($id);
    }

    protected function mayVoid(Model $document): bool
    {
        return $document instanceof MoneyTransfer && app(VoidTransfer::class)->allows($document);
    }

    protected function voidDocument(Model $document, string $reason): string
    {
        $transfer = $document instanceof MoneyTransfer ? $document : abort(404);
        app(VoidTransfer::class)->handle($transfer, $reason);

        return (string) __('banking.transfers.voided', ['amount' => $transfer->amount->format()]);
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $clock = app(SchoolClock::class);
        [$transfers, $more] = $this->documentsPage(self::onlyOne(MoneyTransfer::query()->with('voidedBy'), $this->transfer)
            ->orderByDesc('transferred_on')->orderByDesc('recorded_at')->orderByDesc('id'));
        $names = app(BankingAccounts::class)->labels(array_merge(...array_map(fn (MoneyTransfer $t): array => [$t->from_account_id, $t->to_account_id], $transfers)));

        $rows = [];
        $actions = [];
        foreach ($transfers as $i => $transfer) {
            $rows[] = [
                'date' => $transfer->transferred_on->format(Column::DATE_FORMAT),
                'from' => $names[$transfer->from_account_id] ?? '',
                'to' => $names[$transfer->to_account_id] ?? '',
                'amount' => $transfer->amount,
                'reference' => $transfer->reference,
                'description' => $transfer->description,
                'state' => $transfer->voidedNote($clock) ?? ($transfer->entry_date->equalTo($transfer->transferred_on) ? '' : __('banking.posted_on', ['date' => $transfer->entry_date->format(Column::DATE_FORMAT)])),
                'voided' => $transfer->voided_at !== null,
            ];
            $actions[$i] = $this->voidButton($transfer, __('banking.transfers.void'));
        }
        $voided = ($voiding = $this->asked('void')) === null ? null : MoneyTransfer::query()->find($voiding);

        return view('banking::livewire.documents', [
            'title' => __('banking.transfers.title'),
            'subtitle' => __('banking.transfers.intro'),
            'columns' => [
                Column::make('date', 'banking.transfer.date'),
                Column::make('from', 'banking.transfer.from'),
                Column::make('to', 'banking.transfer.to'),
                Column::make('amount', 'banking.transfer.amount'),
                Column::make('reference', 'banking.transfer.reference'),
                Column::make('description', 'banking.transfer.description'),
                Column::make('state', 'banking.state'),
            ],
            'rows' => $rows,
            'rowActions' => array_filter($actions),
            'more' => $more,
            'one' => $this->transfer !== '',
            'allUrl' => route('banking.transfers', ['school' => $school]),
            'addUrl' => $this->addUrlFor(BankingPermission::TRANSFER, 'banking.transfers.create'),
            'addLabel' => __('banking.transfer.title'),
            'otherUrl' => route('banking.adjustments', ['school' => $school]),
            'otherLabel' => __('banking.adjustments.title'),
            'empty' => __('banking.transfers.empty'),
            'voidConfirm' => $voided === null ? '' : __('banking.transfers.void_confirm', ['amount' => $voided->amount->format(), 'date' => $voided->transferred_on->format(Column::DATE_FORMAT)]),
            'voidLabel' => __('banking.transfers.void'),
        ])->title(__('banking.transfers.title'));
    }
}
