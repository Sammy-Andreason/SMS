<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Approvals;

use App\Modules\Ledger\Actions\ApproveJournalDraft;
use App\Modules\Ledger\Actions\RejectJournalDraft;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Platform\Authorization\AccessContext;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Table\Column;
use App\Platform\Ui\Table\RowAction;
use App\Platform\Ui\Table\WithDataTable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/books/approvals/journals` (design 6.3; D42): the manual journals submitted for this user's decision, while the
 * school wants approval or for a line on a control account (ruling R1: the approval is the override;
 * ledger.control.override, never one they wrote, edited or submitted: D34, review m2, re-review I1b): the date, the description, the lines as
 * `code name Dr/Cr amount`, the override reason and who asked; each with Approve and Reject (with a reason) through
 * ApproveJournalDraft and RejectJournalDraft, which ask ApprovalGuard again. The principal holds no
 * ledger.journal.post, so the lines are shown here rather than on the draft's page. As the Fees approvals screens:
 * the route holds ledger.control.override, each row action asks it again, and the list is empty without it.
 */
#[Layout('ui::layouts.school')]
class Journals extends Component
{
    use RequiresPermission, WithDataTable;

    /** @return Builder<JournalDraft> */
    protected function query(): Builder
    {
        $query = JournalDraft::query()->where('journal_drafts.status', JournalDraftStatus::Submitted)->with(['lines.account', 'maker']);
        $access = AccessContext::current();

        if ($access === null || ! AccessContext::currentCan(LedgerPermission::CONTROL_OVERRIDE)) {
            return $query->whereKey([]);
        }

        // Never one this user made, as JournalDraft::makers(): its submitter, its author, its last editor or any of
        // its editors (D34; review m2, re-review I1b, fix round 4).
        return $query->where('journal_drafts.submitted_by_user_id', '!=', $access->userId)
            ->where(fn (Builder $mine) => $mine->whereNull('journal_drafts.created_by_user_id')->orWhere('journal_drafts.created_by_user_id', '!=', $access->userId))
            ->where(fn (Builder $mine) => $mine->whereNull('journal_drafts.updated_by_user_id')->orWhere('journal_drafts.updated_by_user_id', '!=', $access->userId))
            ->whereJsonDoesntContain('journal_drafts.editor_user_ids', $access->userId);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::date('entry_date', 'ledger.general.date')->sortable(),
            Column::make('description', 'ledger.manual.description'),
            Column::make('lines', 'ledger.manual.lines')->format(fn (JournalDraft $row): string => implode('; ', $row->lines->map(fn (JournalDraftLine $line): string => (string) __(
                $line->debit_amount->isPositive() ? 'ledger.manual.line_debit' : 'ledger.manual.line_credit',
                ['account' => $line->account->label(), 'amount' => $line->amount()->format()],
            ))->all())),
            Column::make('override_reason', 'ledger.manual.override_reason'),
            Column::make('maker', 'ledger.manual.asked_by')->format(fn (JournalDraft $row): string => $row->maker->display_name ?? ''),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('approve_journal', 'ledger.manual.approve')->permission(LedgerPermission::CONTROL_OVERRIDE)
                ->confirm('ledger.manual.approve_confirm')
                ->handle(fn (JournalDraft $row) => app(ApproveJournalDraft::class)->handle($row)),
            RowAction::make('reject_journal', 'ledger.manual.reject')->permission(LedgerPermission::CONTROL_OVERRIDE)
                ->confirm('ledger.manual.reject_confirm', reason: true)->tone('danger')
                ->handle(fn (JournalDraft $row, ?string $reason) => app(RejectJournalDraft::class)->handle($row, $reason)),
        ];
    }

    /** @return array{string, 'asc'|'desc'} */
    protected function defaultSort(): array
    {
        return ['entry_date', 'asc'];
    }

    public function render(): View
    {
        return view('ui::livewire.table-screen', [
            'eyebrow' => 'ledger.books.eyebrow',
            'title' => 'ledger.manual.approvals.title',
            'subtitle' => 'ledger.manual.approvals.intro',
            'table' => $this->table(),
        ])->title(__('ledger.manual.approvals.title'));
    }
}
