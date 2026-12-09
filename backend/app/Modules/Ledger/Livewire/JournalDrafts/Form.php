<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire\JournalDrafts;

use App\Modules\Ledger\Actions\CopyJournalDraft;
use App\Modules\Ledger\Actions\DiscardJournalDraft;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\SaveJournalDraft;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalDraftStatus;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\JournalDraftLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Queries\Schema\JournalTriggers;
use App\Modules\Ledger\Support\LedgerText;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\PartyLabels;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * `/books/manual-journals/new` and `/books/manual-journals/{draft}/edit` (design 3.11, 7.2; D42): a manual journal's
 * date, description and line grid (account, side, amount, the party a control account needs, found by name or number
 * in its find box, a note), with the
 * running debit and credit totals and their difference; Post is disabled until they agree. Save keeps the draft as it
 * is (SaveJournalDraft); Post saves it, then posts it (PostManualJournal) and opens its journal. While the school
 * wants approval, or when a line is on a control account (ruling R1: with the reason for it), the draft is sent to the
 * principal instead (SubmitJournalDraft) and posted once approved. Once it is no longer a draft it is shown read only:
 * waiting, approved (Post), rejected with the principal's reason (Copy to a new draft), posted (its journal) or
 * discarded. A draft, a waiting or an approved one offers Discard, with a reason (DiscardJournalDraft; phase L review
 * I2b). ledger.journal.post.
 */
#[Layout('ui::layouts.school')]
class Form extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    #[Locked]
    public string $draftId = '';

    public string $entryDate = '';

    public string $description = '';

    public string $overrideReason = '';

    /** At most this many parties a control line's find box offers. */
    public const int PARTY_FIND_LIMIT = 20;

    /**
     * The grid: each line's own key (stable across removals, for wire:key), account id, side (`debit` or `credit`),
     * amount as typed, party id (a control line's), what is typed in its party find box, and note. Named without
     * `Id`: picked, not a bound record.
     *
     * @var list<array{key: string, account: string, side: string, amount: string, party: string, find: string, memo: string}>
     */
    public array $lines = [];

    /** This request's read of the draft (false: not read yet); private, so never kept between requests. */
    private JournalDraft|false|null $draft = false;

    /** @var array<string, LedgerAccount>|null this request's accounts the lines may pick */
    private ?array $accounts = null;

    public function mount(?JournalDraft $draft = null): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);

        if ($draft?->exists) {
            $this->draftId = $draft->id;
            $this->entryDate = $draft->entry_date->toDateString();
            $this->description = $draft->description;
            $this->overrideReason = $draft->override_reason ?? '';
            $this->lines = array_values($draft->lines()->get()->map(fn (JournalDraftLine $line): array => [
                ...self::blankLine($line->side() === Side::Debit ? 'debit' : 'credit'),
                'account' => $line->account_id,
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
        $this->requirePermission(LedgerPermission::JOURNAL_POST);
        $this->lines[] = self::blankLine('debit');
    }

    public function removeLine(int $index): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);
        $this->lines = array_values(array_filter($this->lines, fn (int $at): bool => $at !== $index, ARRAY_FILTER_USE_KEY));
    }

    /**
     * A line's amount was left: one that is not an amount says so under it. A line's account changed for another: its
     * party no longer fits. The browser may send the whole grid at once
     * ($key null), and then the Actions check each party against its account.
     */
    public function updatedLines(mixed $value, ?string $key = null): void
    {
        // An amount that is not one says so as the person leaves it (live test M11).
        if ($key !== null && str_ends_with($key, '.amount')) {
            $this->checkAmountTyped("lines.{$key}");
        }
        if ($key !== null && str_ends_with($key, '.account')) {
            $index = (int) explode('.', $key)[0];
            if (isset($this->lines[$index])) {
                $this->lines[$index] = [...$this->lines[$index], 'party' => '', 'find' => ''];
            }
        }
    }

    /** Saves the draft as it is, and opens it on its own page. */
    public function save(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);

        $draft = $this->saveDraft();
        if ($draft !== null) {
            $this->finishSave(__('ledger.manual.saved'), 'ledger.manual.edit', ['draft' => $draft->id]);
        }
    }

    /** Saves a draft, then posts it (an approved one as it is) and opens its journal. */
    public function post(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);

        $draft = $this->current();
        if ($draft === null) {
            // A new journal is saved and posted in one transaction: a refused post rolls the draft and its audit back, and
            // the page stays a new journal with its refusal shown (live test M10). A saved draft keeps its edits instead.
            $ref = $this->handleFieldErrors(fn (): JournalRef => Transactions::run(fn (): JournalRef => app(PostManualJournal::class)->handle($this->saveTyped())));
            if ($ref !== null) {
                $this->finishSave(__('ledger.manual.posted', ['journal' => $ref->journalNo]), 'ledger.journals.show', ['journal' => $ref->id]);
            }

            return;
        }
        if ($draft->status->isEditable()) {
            $draft = $this->saveDraft();
        }
        if ($draft === null) {
            return;
        }

        // Once it is no longer a draft the page shows no fields: a refusal of its date or lines (a month closed since it
        // was approved) shows above its buttons (phase L carry), never on a field the page does not draw.
        $fields = $draft->status->isEditable() ? [] : ['entry_date' => 'formError', 'lines' => 'formError'];
        $ref = $this->handleFieldErrors(fn (): JournalRef => app(PostManualJournal::class)->handle($draft), fields: $fields);
        if ($ref !== null) {
            $this->finishSave(__('ledger.manual.posted', ['journal' => $ref->journalNo]), 'ledger.journals.show', ['journal' => $ref->id]);
        }
    }

    /** Saves the draft, then sends it for the principal's decision. */
    public function submit(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);

        if ($this->current() === null) {
            // A new journal is saved and sent as one: a refused submit leaves no draft behind (live test M10).
            $draft = $this->handleFieldErrors(fn (): JournalDraft => Transactions::run(fn (): JournalDraft => app(SubmitJournalDraft::class)->handle($this->saveTyped())));
        } else {
            $draft = $this->saveDraft();
            $draft = $draft !== null && $this->attempt(fn () => app(SubmitJournalDraft::class)->handle($draft)) ? $draft : null;
        }
        if ($draft !== null) {
            $this->finishSave(__('ledger.manual.submitted'), 'ledger.manual.edit', ['draft' => $draft->id]);
        }
    }

    /** A rejected draft copied to a new draft (plan M8), which then opens. */
    public function copy(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);
        $rejected = $this->current() ?? abort(404);

        $copy = $this->handleFieldErrors(fn (): JournalDraft => app(CopyJournalDraft::class)->handle($rejected));
        if ($copy !== null) {
            $this->finishSave(__('ledger.manual.copied'), 'ledger.manual.edit', ['draft' => $copy->id]);
        }
    }

    /** Opens the Discard dialog for this draft. */
    public function askDiscard(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);
        $draft = $this->current() ?? abort(404);
        $this->ask('discard', $draft->id);
    }

    /** The dialog's confirm: discards the draft with the reason typed, and shows it again, read only. */
    public function confirmDiscard(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);
        $draft = $this->asked('discard') === null ? null : $this->current();
        if ($draft === null) {
            return;
        }

        if ($this->attempt(fn () => app(DiscardJournalDraft::class)->handle($draft, $this->reason))) {
            $this->finishSave(__('ledger.manual.discarded'), 'ledger.manual.edit', ['draft' => $draft->id]);
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $draft = $this->current();
        $status = $draft->status ?? JournalDraftStatus::Draft;
        $control = LedgerAccount::anyControl(self::accountIds($this->lines));
        $needsApproval = $control || app(Settings::class)->bool(JournalDraft::NEEDS_APPROVAL_SETTING);
        $title = $draft === null ? __('ledger.manual.new') : $draft->description;

        return view('ledger::livewire.journal-drafts.form', [
            'school' => $school,
            'title' => $title,
            'status' => $status,
            'editable' => $status->isEditable(),
            'draft' => $draft,
            'control' => $control,
            // A line on an account tied to a module's own records (a student's fees, a supplier's bills): the nightly
            // check reports what such a line moves until it is matched or reversed (phase L review I4).
            'tied' => array_any(self::accountIds($this->lines), fn (string $id): bool => in_array($this->accounts()[$id]->party_kind ?? null, [PartyKind::Student, PartyKind::Supplier], true)),
            // A discarded draft's reason is kept on its audit event (DiscardJournalDraft), the only place it is written.
            'discardReason' => $draft?->status === JournalDraftStatus::Discarded
                ? AuditEvent::query()->where('subject_id', $draft->id)->where('action', 'ledger.journal_draft.discarded')->latest('occurred_at')->value('reason')
                : null,
            'journal' => $draft?->status === JournalDraftStatus::Posted
                ? Journal::query()->where('source_type', PostManualJournal::SOURCE_TYPE)->where('source_id', $draft->id)->where('source_event', PostManualJournal::EVENT)->first(['id', 'journal_no'])
                : null,
            'accountOptions' => array_map(fn (LedgerAccount $account): string => $account->label(), $this->accounts()),
            'partyOptions' => $this->partyOptions(),
            'sideOptions' => ['debit' => __('ledger.trial.debit'), 'credit' => __('ledger.trial.credit')],
            'totals' => $this->totals(),
            'offerPost' => $status === JournalDraftStatus::Approved || ($status->isEditable() && ! $needsApproval),
            'offerSubmit' => $status->isEditable() && $needsApproval,
            'offerDiscard' => $draft !== null && $status->isDiscardable(),
            'readLines' => $draft === null || $status->isEditable() ? [] : self::readLines($draft),
            'date' => $draft === null ? '' : LedgerText::day($draft->entry_date),
            'backUrl' => route('ledger.manual', ['school' => $school]),
        ])->title($title);
    }

    /** The draft this page is bound to, read once a request; null on a new one. */
    private function current(): ?JournalDraft
    {
        if ($this->draft === false) {
            $this->draft = $this->draftId === '' ? null : JournalDraft::query()->findOrFail($this->draftId);
        }

        return $this->draft;
    }

    /** Saves the grid (SaveJournalDraft); a refusal shows under its field, and the result is null. */
    private function saveDraft(): ?JournalDraft
    {
        $draft = $this->handleFieldErrors(fn (): JournalDraft => $this->saveTyped());
        if ($draft !== null) {
            $this->draftId = $draft->id;
            $this->draft = $draft;
        }

        return $draft;
    }

    /** The grid saved as the page's draft (SaveJournalDraft), or a new one; a refusal is thrown. */
    private function saveTyped(): JournalDraft
    {
        return app(SaveJournalDraft::class)->handle(
            $this->current(),
            CarbonImmutable::parse(FieldInput::requiredDate($this->entryDate, new FieldError('entryDate', 'ledger.manual.date_invalid'))),
            $this->description,
            $this->linesTyped(),
            $this->overrideReason,
        );
    }

    /**
     * The grid's lines as SaveJournalDraft takes them, leaving out a line left wholly blank. A missing account, or an
     * amount that is not one, is refused under its line.
     *
     * @return list<array{account_id: string, side: Side, amount: Money, party: ?PartyRef, memo: ?string}>
     */
    private function linesTyped(): array
    {
        $accounts = $this->accounts();
        $typed = [];
        foreach ($this->lines as $index => $line) {
            if (trim($line['account']) === '' && trim($line['amount']) === '' && trim($line['memo']) === '') {
                continue;
            }
            if (trim($line['account']) === '') {
                throw new FieldError("lines.{$index}.account", 'ledger.manual.account_required');
            }
            $kind = ($accounts[$line['account']] ?? null)?->party_kind;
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
     * @return array{debit: string, credit: string, difference: string, balanced: bool, empty: bool, unreadable: bool}
     */
    private function totals(): array
    {
        $debit = $credit = Money::zero();
        $lines = 0;
        $unreadable = false;
        foreach ($this->lines as $line) {
            try {
                $amount = trim($line['amount']) === '' ? Money::zero() : Money::parse(trim($line['amount']));
            } catch (InvalidAmount) {
                $amount = Money::zero();
                $unreadable = true;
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
            'balanced' => ! $unreadable && $lines >= 2 && $debit->isPositive() && $debit->equals($credit),
            // Nothing to weigh yet (live test M13): no line has an amount, so no difference is shown.
            'empty' => ! $unreadable && $debit->isZero() && $credit->isZero(),
            'unreadable' => $unreadable,
        ];
    }

    /**
     * The accounts a line may pick, read once a request: live and postable, never accumulated surplus (the opening
     * journal's only); with any the grid already names, so it shows as saved.
     *
     * @return array<string, LedgerAccount>
     */
    private function accounts(): array
    {
        if ($this->accounts === null) {
            $used = self::accountIds($this->lines);
            $this->accounts = [];
            foreach (LedgerAccount::query()->where(fn ($query) => $query
                ->where(fn ($live) => $live->live()->where('is_postable', true)->where(fn ($key) => $key->whereNull('system_key')->orWhere('system_key', '!=', JournalTriggers::ACCUMULATED_SURPLUS)))
                ->orWhereKey($used))->orderBy('code')->get() as $account) {
                $this->accounts[$account->id] = $account;
            }
        }

        return $this->accounts;
    }

    /**
     * Each control line's party choices, by line: with nothing typed in its find box, the parties its account holds a
     * balance for today (read once per account); with a name or number typed, the parties of the account's kind the
     * modules find by it (PartyLabels::search, at most PARTY_FIND_LIMIT), so one with no balance yet can be picked
     * (phase L review I1: staff on salaries payable at the switch-over); by name, with the one already chosen.
     *
     * @return array<int, array<string, string>>
     */
    private function partyOptions(): array
    {
        $today = app(SchoolClock::class)->today();
        $labels = app(PartyLabels::class);
        $held = [];
        $options = [];
        foreach ($this->lines as $index => $line) {
            $account = $this->accounts()[$line['account']] ?? null;
            if ($account?->party_kind === null) {
                continue;
            }
            $kind = $account->party_kind->value;
            $find = trim($line['find']);
            $found = $find === '' ? $labels->for($kind, $held[$account->id] ??= array_keys(BalanceReads::parties($account, $today))) : $labels->search($kind, $find, self::PARTY_FIND_LIMIT);
            if ($line['party'] !== '' && ! isset($found[$line['party']])) {
                $found += $labels->for($kind, [$line['party']]);
            }
            $options[$index] = $found;
        }

        return $options;
    }

    /**
     * A draft's lines, read only.
     *
     * @return list<array{account: string, party: string, memo: string, debit: string, credit: string}>
     */
    private static function readLines(JournalDraft $draft): array
    {
        $lines = $draft->lines()->with('account')->get();
        $names = LedgerText::partyNames($lines->map(fn (JournalDraftLine $line): ?PartyRef => $line->party()));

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
     * @param  list<array{key: string, account: string, side: string, amount: string, party: string, find: string, memo: string}>  $lines
     * @return list<string>
     */
    private static function accountIds(array $lines): array
    {
        return array_values(array_filter(array_column($lines, 'account'), Str::isUuid(...)));
    }

    /** @return array{key: string, account: string, side: string, amount: string, party: string, find: string, memo: string} */
    private static function blankLine(string $side): array
    {
        return ['key' => (string) Str::uuid7(), 'account' => '', 'side' => $side, 'amount' => '', 'party' => '', 'find' => '', 'memo' => ''];
    }
}
