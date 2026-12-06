<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Transfers;

use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\MoneyTransfer;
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
 * `/banking/transfers` (design 7.2 "Transfers and bank adjustments"; plan F1): the school's transfers, newest first,
 * in the kit's report table: the day, from and to, the amount, the reference, what for, and a voided one struck through
 * with its note. Void (with a reason, in the kit's dialog) on each row whoever VoidTransfer::allows() (D20: the
 * accountant on the school day it was recorded, the principal after). `?transfer=<id>` shows one transfer (a journal's
 * source link). Read by whoever holds banking.report.view (its route); New transfer for banking.transfer.create.
 */
#[Layout('ui::layouts.school')]
class Index extends Component
{
    use HandlesFieldErrors, RequiresPermission, VoidsFromDialog, WithPages;

    private const int PER_PAGE = 25;

    /** One transfer only (a journal's source link), or '' for all. */
    #[Url]
    public string $transfer = '';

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
        $transfer = Str::isUuid($about) ? MoneyTransfer::query()->find($about) : null;

        return $transfer !== null && app(VoidTransfer::class)->allows($transfer);
    }

    protected function voidWith(string $reason): string
    {
        $transfer = MoneyTransfer::query()->findOrFail((string) $this->asked('void'));
        app(VoidTransfer::class)->handle($transfer, $reason);

        return (string) __('banking.transfers.voided', ['amount' => $transfer->amount->format()]);
    }

    /** @return array<string, string> */
    protected function voidFields(): array
    {
        return ['transfer' => 'formError'];
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        $school = app(CurrentSchool::class)->require();
        $clock = app(SchoolClock::class);
        $query = MoneyTransfer::query()->with('voidedBy')->orderByDesc('transferred_on')->orderByDesc('recorded_at')->orderByDesc('id');
        if ($this->transfer !== '') {
            $query->whereKey(Str::isUuid($this->transfer) ? [$this->transfer] : []);
        }
        [$transfers, $more] = $this->pageOf($query->cursor(), self::PER_PAGE);
        $names = app(BankingAccounts::class)->labels(array_merge(...array_map(fn (MoneyTransfer $t): array => [$t->from_account_id, $t->to_account_id], $transfers)));
        $void = app(VoidTransfer::class);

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
            if ($void->allows($transfer)) {
                $actions[$i] = [['label' => __('banking.transfers.void'), 'method' => 'askVoidOf', 'argument' => $transfer->id, 'danger' => true]];
            }
        }
        $voiding = $this->asked('void');
        $voided = $voiding === null ? null : MoneyTransfer::query()->find($voiding);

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
            'rowActions' => $actions,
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
