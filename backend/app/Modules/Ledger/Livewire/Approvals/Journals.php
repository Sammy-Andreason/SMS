<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\Approvals;

use App\Modules\Ledger\Actions\ApproveJournalDraft;
use App\Modules\Ledger\Actions\RejectJournalDraft;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Authorization\AccessContext;
use App\Platform\Identity\Models\User;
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
 * `code name Dr/Cr amount`, for whom (a control line's party, by name) and with its note, the override reason, who
 * asked and everyone who made it (phase L review I3); each with Approve and Reject (with a reason) through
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
        $query = JournalDraft::query()->with(['lines.account', 'maker']);
        $access = AccessContext::current();

        if ($access === null || ! AccessContext::currentCan(LedgerPermission::CONTROL_OVERRIDE)) {
            return $query->whereKey([]);
        }

        // Waiting, and never one this user made (JournalDraft::awaitingDecisionBy, the one rule: review m4).
        return $query->awaitingDecisionBy($access->userId);
    }

    /** @return list<Column> */
    protected function columns(): array
    {
        return [
            Column::date('entry_date', 'ledger.general.date')->sortable(),
            Column::make('description', 'ledger.manual.description'),
            Column::make('lines', 'ledger.manual.lines')->format(fn (JournalDraft $row): string => implode('; ', self::lines($row))),
            Column::make('override_reason', 'ledger.manual.override_reason'),
            Column::make('maker', 'ledger.manual.asked_by')->format(fn (JournalDraft $row): string => $row->maker->display_name ?? ''),
            Column::make('makers', 'ledger.manual.made_by')->format(fn (JournalDraft $row): string => implode(', ', self::makerNames($row))),
        ];
    }

    /** @return list<RowAction> */
    protected function rowActions(): array
    {
        return [
            RowAction::make('approve_journal', 'ledger.manual.approve')->permission(LedgerPermission::CONTROL_OVERRIDE)
                ->confirm('ledger.manual.approve_confirm')
                // Approving a line on a student's or supplier's balance: what the nightly check will then say (review I4).
                ->warning(fn (JournalDraft $row): ?string => $row->lines->contains(fn (JournalDraftLine $line): bool => in_array($line->account->party_kind, [PartyKind::Student, PartyKind::Supplier], true)) ? (string) __('ledger.manual.tied_warning') : null)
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

    /**
     * Each line of $row as the approver reads it (phase L review I3): its account, side and amount, whose balance it
     * moves (a control line's party, by name) and its note.
     *
     * @return list<string>
     */
    private static function lines(JournalDraft $row): array
    {
        $names = LedgerText::partyNames($row->lines->map(fn (JournalDraftLine $line): ?PartyRef => $line->party()));

        return array_values($row->lines->map(function (JournalDraftLine $line) use ($names): string {
            $text = (string) __($line->debit_amount->isPositive() ? 'ledger.manual.line_debit' : 'ledger.manual.line_credit', ['account' => $line->account->label(), 'amount' => $line->amount()->format()]);
            if ($line->party_id !== null) {
                $text = (string) __('ledger.manual.line_for', ['line' => $text, 'party' => $names[$line->party_id] ?? '']);
            }

            return $line->memo === null ? $text : (string) __('ledger.manual.line_note', ['line' => $text, 'memo' => $line->memo]);
        })->all());
    }

    /**
     * The names of everyone who made $row (JournalDraft::makers(): its author, editors and submitter), so the
     * approver sees who wrote what they approve, not only who sent it (phase L review I3).
     *
     * @return list<string>
     */
    private static function makerNames(JournalDraft $row): array
    {
        $names = [];
        foreach (User::query()->whereKey($row->makers())->get(['id', 'display_name']) as $user) {
            $names[$user->id] = $user->display_name;
        }

        return array_values(array_filter(array_map(fn (string $id): ?string => $names[$id] ?? null, $row->makers()), is_string(...)));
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
