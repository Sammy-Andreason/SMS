<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\JournalDrafts;

use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\SaveJournalDraft;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\PartyLabels;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/books/manual-journals/new` and `/books/manual-journals/{draft}/edit` (design 3.11, 7.2; D42): a manual journal's
 * date, description and line grid (account, side, amount, the party a control account needs, a note), with the
 * running debit and credit totals and their difference; Post is disabled until they agree. Save keeps the draft as it
 * is (work in progress, SaveJournalDraft); Post saves it, then posts it (PostManualJournal) and opens its journal.
 * With the school's approval switched on, the draft is submitted instead (SubmitJournalDraft) and posted once the
 * principal has approved it. Once it is no longer a draft it is shown read only: waiting, approved (Post), rejected
 * with the principal's reason (Copy to a new draft), or posted (a link to its journal). Control accounts (receivable,
 * advance, payable) and the override reason are offered only to a holder of ledger.control.override (D42), and a
 * control line's party is picked from the parties the account holds a balance for. ledger.journal.post.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $draftId = '';

    public string $entryDate = '';

    public string $description = '';

    public string $overrideReason = '';

    /**
     * The grid: each line's account id, side (`debit` or `credit`), amount as typed, party id (a control line's) and
     * note. Named without `Id`: picked, not a record this screen is bound to.
     *
     * @var list<array{account: string, side: string, amount: string, party: string, memo: string}>
     */
    public array $lines = [];

    public function mount(?JournalDraft $draft = null): void
    {
        $this->requirePermission(SaveJournalDraft::POST_PERMISSION);

        if ($draft?->exists) {
            $this->draftId = $draft->id;
            $this->entryDate = $draft->entry_date->toDateString();
            $this->description = $draft->description;
            $this->overrideReason = $draft->override_reason ?? '';
            $this->lines = array_values($draft->lines()->get()->map(fn (JournalDraftLine $line): array => [
                'account' => $line->account_id,
                'side' => $line->debit_amount->isPositive() ? 'debit' : 'credit',
                'amount' => $line->amount()->formatShort(),
                'party' => $line->party_id ?? '',
                'memo' => $line->memo ?? '',
            ])->all());

            return;
        }

        $this->entryDate = app(SchoolClock::class)->today()->toDateString();
        $this->lines = [self::blankLine('debit'), self::blankLine('credit')];
    }

    public function addLine(): void
    {
        $this->requirePermission(SaveJournalDraft::POST_PERMISSION);
        $this->lines[] = self::blankLine('debit');
    }

    public function removeLine(int $index): void
    {
        $this->requirePermission(SaveJournalDraft::POST_PERMISSION);
        $this->lines = array_values(array_filter($this->lines, fn (int $at): bool => $at !== $index, ARRAY_FILTER_USE_KEY));
    }

    /**
     * A line's account changed for another: its party no longer fits. The browser may send the whole grid at once
     * ($key null), and then the Actions check each party against its account.
     */
    public function updatedLines(mixed $value, ?string $key = null): void
    {
        if ($key !== null && str_ends_with($key, '.account')) {
            $this->lines[(int) explode('.', $key)[0]]['party'] = '';
        }
    }

    /** Saves the draft as it is; a new one then opens on its own page. */
    public function save(): void
    {
        $this->requirePermission(SaveJournalDraft::POST_PERMISSION);
        $wasNew = $this->draftId === '';

        $draft = $this->saveDraft();
        if ($draft === null) {
            return;
        }

        if ($wasNew) {
            $this->finishSave(__('ledger.manual.saved'), 'ledger.manual.edit', ['draft' => $draft->id]);

            return;
        }
        $this->showSaved(__('ledger.manual.saved'));
    }

    /** Saves the draft, then posts it (an approved one as it is) and opens its journal. */
    public function post(): void
    {
        $this->requirePermission(SaveJournalDraft::POST_PERMISSION);

        $draft = $this->current();
        if ($draft === null || $draft->status === JournalDraftStatus::Draft) {
            $draft = $this->saveDraft();
        }
        if ($draft === null) {
            return;
        }

        $ref = $this->handleFieldErrors(fn (): JournalRef => app(PostManualJournal::class)->handle($draft));
        if ($ref !== null) {
            $this->finishSave(__('ledger.manual.posted', ['journal' => $ref->journalNo]), 'ledger.journals.show', ['journal' => $ref->id]);
        }
    }

    /** Saves the draft, then submits it for the principal's decision (with the school's approval switched on). */
    public function submit(): void
    {
        $this->requirePermission(SaveJournalDraft::POST_PERMISSION);

        $draft = $this->saveDraft();
        if ($draft !== null && $this->attempt(fn () => app(SubmitJournalDraft::class)->handle($draft))) {
            $this->finishSave(__('ledger.manual.submitted'), 'ledger.manual.edit', ['draft' => $draft->id]);
        }
    }

    /** A rejected draft copied to a new draft (plan M8), which then opens. */
    public function copy(): void
    {
        $this->requirePermission(SaveJournalDraft::POST_PERMISSION);
        $rejected = $this->current() ?? abort(404);

        $copy = $this->handleFieldErrors(fn (): JournalDraft => app(SaveJournalDraft::class)->handle(null, $rejected->entry_date, $rejected->description, [], null, copyOf: $rejected));
        if ($copy !== null) {
            $this->finishSave(__('ledger.manual.copied'), 'ledger.manual.edit', ['draft' => $copy->id]);
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $draft = $this->current();
        $accounts = $this->accounts($draft);
        $status = $draft === null ? JournalDraftStatus::Draft : $draft->status;
        $journal = $draft?->status === JournalDraftStatus::Posted
            ? Journal::query()->where('source_type', PostManualJournal::SOURCE_TYPE)->where('source_id', $draft->id)->where('source_event', PostManualJournal::EVENT)->first(['id', 'journal_no'])
            : null;
        $needsApproval = app(Settings::class)->bool(SaveJournalDraft::NEEDS_APPROVAL);
        $title = $draft === null ? __('ledger.manual.new') : $draft->description;

        return view('ledger::livewire.journal-drafts.form', [
            'school' => $school,
            'title' => $title,
            'status' => $status,
            'editable' => $status === JournalDraftStatus::Draft,
            'draft' => $draft,
            'journal' => $journal,
            'accountOptions' => array_map(fn (LedgerAccount $account): string => $account->label(), $accounts),
            'partyOptions' => $this->partyOptions($accounts),
            'sideOptions' => ['debit' => __('ledger.trial.debit'), 'credit' => __('ledger.trial.credit')],
            'totals' => $this->totals(),
            'mayOverride' => $this->may(SaveJournalDraft::OVERRIDE_PERMISSION),
            'offerPost' => $status === JournalDraftStatus::Approved || ($status === JournalDraftStatus::Draft && ! $needsApproval),
            'offerSubmit' => $status === JournalDraftStatus::Draft && $needsApproval,
            'readLines' => $draft === null || $status === JournalDraftStatus::Draft ? [] : $this->readLines($draft->lines()->with('account')->get()),
            'date' => $draft === null ? '' : LedgerText::day($draft->entry_date),
            'backUrl' => route('ledger.manual', ['school' => $school]),
        ])->title($title);
    }

    /** The draft this page is bound to, read again; null on a new one. */
    private function current(): ?JournalDraft
    {
        return $this->draftId === '' ? null : JournalDraft::query()->findOrFail($this->draftId);
    }

    /** Saves the grid (SaveJournalDraft); a refusal shows under its field, and the result is null. */
    private function saveDraft(): ?JournalDraft
    {
        $draft = $this->handleFieldErrors(fn (): JournalDraft => app(SaveJournalDraft::class)->handle(
            $this->current(),
            $this->dateTyped(),
            $this->description,
            $this->linesTyped(),
            $this->overrideReason,
        ));
        if ($draft !== null) {
            $this->draftId = $draft->id;
        }

        return $draft;
    }

    private function dateTyped(): CarbonImmutable
    {
        return CarbonImmutable::parse(FieldInput::requiredDate($this->entryDate, new FieldError('entryDate', 'ledger.manual.date_invalid')));
    }

    /**
     * The grid's lines as SaveJournalDraft takes them, leaving out a line left wholly blank. An amount that is not
     * one, a missing account or side, is refused under its line.
     *
     * @return list<array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}>
     */
    private function linesTyped(): array
    {
        $kinds = [];
        foreach (LedgerAccount::query()->whereKey(self::accountIds($this->lines))->get(['id', 'party_kind']) as $account) {
            $kinds[$account->id] = $account->party_kind;
        }
        $typed = [];
        foreach ($this->lines as $index => $line) {
            if (trim($line['account']) === '' && trim($line['amount']) === '' && trim($line['memo']) === '') {
                continue;
            }
            if (trim($line['account']) === '') {
                throw new FieldError("lines.{$index}.account", 'ledger.manual.account_required');
            }
            $kind = $kinds[$line['account']] ?? null;
            $typed[] = [
                'account_id' => $line['account'],
                'side' => $line['side'] === 'credit' ? Side::Credit : Side::Debit,
                'amount' => $this->money("lines.{$index}.amount"),
                'party' => $kind !== null && $line['party'] !== '' ? new PartyRef($kind, $line['party']) : null,
                'memo' => $line['memo'],
            ];
        }

        return $typed;
    }

    /**
     * The running totals of the grid, read leniently (an amount not yet readable counts as nothing), formatted.
     *
     * @return array{debit: string, credit: string, difference: string, balanced: bool}
     */
    private function totals(): array
    {
        $debit = $credit = Money::zero();
        $lines = 0;
        foreach ($this->lines as $line) {
            try {
                $amount = trim($line['amount']) === '' ? Money::zero() : Money::parse(trim($line['amount']));
            } catch (InvalidAmount) {
                $amount = Money::zero();
            }
            if ($amount->isPositive() && $line['account'] !== '') {
                $lines++;
            }
            $line['side'] === 'credit' ? $credit = $credit->plus($amount) : $debit = $debit->plus($amount);
        }

        return [
            'debit' => $debit->format(),
            'credit' => $credit->format(),
            'difference' => $debit->max($credit)->minus($debit->min($credit))->format(),
            'balanced' => $lines >= 2 && $debit->isPositive() && $debit->equals($credit),
        ];
    }

    /**
     * The accounts a line may pick: live and postable, never accumulated surplus (the opening journal's only), and a
     * control account only for a holder of the override; with any the draft already uses, so it shows as saved.
     *
     * @return array<string, LedgerAccount>
     */
    private function accounts(?JournalDraft $draft): array
    {
        $used = self::accountIds($this->lines);
        $query = LedgerAccount::query()->where(function ($query) use ($used): void {
            $query->where(function ($live): void {
                $live->live()->where('is_postable', true)->where(fn ($key) => $key->whereNull('system_key')->orWhere('system_key', '!=', JournalTriggers::ACCUMULATED_SURPLUS));
                if (! $this->may(SaveJournalDraft::OVERRIDE_PERMISSION)) {
                    $live->where('is_control', false);
                }
            })->orWhereKey($used);
        });

        $accounts = [];
        foreach ($query->orderBy('code')->get() as $account) {
            $accounts[$account->id] = $account;
        }

        return $accounts;
    }

    /**
     * Each control line's party choices: the parties its account holds a balance for today, by name, with the one
     * already chosen.
     *
     * @param  array<string, LedgerAccount>  $accounts
     * @return array<int, array<string, string>>
     */
    private function partyOptions(array $accounts): array
    {
        $options = [];
        $today = app(SchoolClock::class)->today();
        foreach ($this->lines as $index => $line) {
            $account = $accounts[$line['account']] ?? null;
            if ($account?->party_kind === null) {
                continue;
            }
            $ids = array_keys(BalanceReads::parties($account, $today));
            if ($line['party'] !== '' && ! in_array($line['party'], $ids, true)) {
                $ids[] = $line['party'];
            }
            $names = app(PartyLabels::class)->for($account->party_kind->value, $ids);
            $options[$index] = [];
            foreach ($ids as $id) {
                $options[$index][$id] = $names[$id] ?? __('ledger.manual.party_unnamed');
            }
        }

        return $options;
    }

    /**
     * A draft's lines, read only.
     *
     * @param  Collection<int, JournalDraftLine>  $lines
     * @return list<array{account: string, party: string, memo: string, debit: string, credit: string}>
     */
    private function readLines(Collection $lines): array
    {
        $names = [];
        foreach ($lines as $line) {
            if ($line->party_kind !== null && $line->party_id !== null) {
                $names += app(PartyLabels::class)->for($line->party_kind->value, [$line->party_id]);
            }
        }

        return array_values($lines->map(fn (JournalDraftLine $line): array => [
            'account' => $line->account->label(),
            'party' => $line->party_id === null ? '' : ($names[$line->party_id] ?? ''),
            'memo' => $line->memo ?? '',
            'debit' => $line->debit_amount->isZero() ? '' : $line->debit_amount->format(),
            'credit' => $line->credit_amount->isZero() ? '' : $line->credit_amount->format(),
        ])->all());
    }

    /**
     * The account ids the grid's lines name (a picked value that is no id is left out).
     *
     * @param  list<array{account: string, side: string, amount: string, party: string, memo: string}>  $lines
     * @return list<string>
     */
    private static function accountIds(array $lines): array
    {
        return array_values(array_filter(array_column($lines, 'account'), Str::isUuid(...)));
    }

    /** @return array{account: string, side: string, amount: string, party: string, memo: string} */
    private static function blankLine(string $side): array
    {
        return ['account' => '', 'side' => $side, 'amount' => '', 'party' => '', 'memo' => ''];
    }
}
