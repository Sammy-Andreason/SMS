<?php

declare(strict_types=1);

namespace App\Modules\Banking\Livewire\Reconcile;

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\ConfirmMatch;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Actions\SetLineAside;
use App\Modules\Banking\Actions\VoidLineSetAside;
use App\Modules\Banking\Actions\VoidMatch;
use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Calculation\ReconciliationFigures;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankLineSetAside;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\LinesInBooks;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Banking\Support\BankingAccounts;
use App\Modules\Banking\Support\ReconcileLines;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\Forms\VoidsFromDialog;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * `/banking/reconcile/{account}` (design 3.10, 7.2 "Reconcile"; plan F3b, M3, M4): one bank (its details row), for a
 * date range (`from`, `to`). `to` is chosen from the days the bank's statements end on (review minor 8), the latest by
 * default, today when there is none; `from` by default the start of the month before it. Left, its statement lines of the range
 * (Support\ReconcileLines): matched (collapsed, with what they match), proposed (Confirm, or Not this), matched to a
 * voided entry (Void match), and unmatched (picked to match by hand, and "Create the missing entry": Banking's bank
 * charge or interest and transfer forms, matched after their Save, and the other modules' forms, M4). Right, the books'
 * entries on the bank not yet cleared, each with its source link, and apart the voided entries of the range not
 * cleared by their pair (a bounced cheque). Lines picked on both sides show their totals and the difference; Match
 * matches ONE statement line to the entries picked, each for what is left of it, when the totals agree, or one entry
 * for a part amount typed (MatchByHand). "Match now" runs the matcher on the bank (RunMatcher). Not this and Void match
 * undo a match with a reason in the kit's void dialog (VoidMatch). An unmatched line with nothing matched to it may be
 * set aside with a reason (SetLineAside, review I-4), and a line set aside put back (VoidLineSetAside), each in the
 * kit's confirm dialog. Under the lists, the reconciliation as of the
 * range's last day (plan F4): its figures against the statement that ends on that day, the one completed for it (and
 * whether it is in doubt), and Complete (CompleteReconciliation).
 *
 * What it reads, and when (Phase F review I-5): a tick sends nothing until something else asks; the totals bar asks
 * pickTotals() (renderless: what is left of the lines and entries picked, two short reads), so a tick never reads the
 * lists or the books again. The reconciliation (`reconciliation`) and the days `to` is chosen from (`ends`) are read on
 * mount, on a change of dates, and after each write here (Confirm, Match, Match now, Not this or Void match, Set aside
 * and its undo, Complete), in one read of the bank's stale matches and, with the right-hand list, one walk of the books;
 * a render for anything else (a dialog opened) keeps them as they were. A change of dates also drops the picks and the
 * part amount (F3b review M6), so nothing hidden is matched.
 *
 * Whoever holds banking.report.view sees it (the route, and here); every write needs banking.reconcile, checked here
 * before each one and again by each Action (RunMatcher::handle() too); without it no button or tick is shown.
 * The picks name statement lines and entries the browser may change, so each is read back from this bank on the
 * server; the bank's id is #[Locked].
 *
 * @phpstan-import-type Uncleared from ReconciliationReads
 */
#[Layout('ui::layouts.school')]
class Account extends Component
{
    use HandlesFieldErrors, RequiresPermission, VoidsFromDialog;

    /** The bank's details row. */
    #[Locked]
    public string $bankId = '';

    /** The first day of the range, `Y-m-d`. */
    #[Url]
    public string $from = '';

    /** The last day of the range, `Y-m-d`. */
    #[Url]
    public string $to = '';

    /** @var array<string, bool> statement line id => picked */
    public array $statementPicks = [];

    /** @var array<string, bool> journal line id => picked */
    public array $entryPicks = [];

    /** A part amount to match of one entry, as typed; '' to match what is left of each. */
    public string $part = '';

    /**
     * The reconciliation as of `to`, as shown (reconciliation()): read only when due ($readPanel).
     *
     * @var array{day: string, figures: array<string, string>|null, balanced: bool, standing: string|null, inDoubt: bool}
     */
    #[Locked]
    public array $reconciliation = ['day' => '', 'figures' => null, 'balanced' => false, 'standing' => null, 'inDoubt' => false];

    /**
     * The days `to` is chosen from (ends()), read with the reconciliation.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $ends = [];

    /** This request reads the reconciliation and `ends` again before it renders (not kept between requests). */
    private bool $readPanel = false;

    /**
     * The days the bank's statements end on, read once in this request (not kept between requests).
     *
     * @var list<CarbonImmutable>|null
     */
    private ?array $endDays = null;

    public function mount(BankAccount $account): void
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        // A bank archived in the chart is not reconciled here.
        abort_unless(array_key_exists($account->ledger_account_id, app(BankingAccounts::class)->banks()), 404);
        $this->bankId = $account->id;
        $this->to = FieldInput::isDate($this->to) ? $this->to : $this->defaultTo($account)->toDateString();
        $this->from = FieldInput::isDate($this->from) ? $this->from : self::defaultFrom(CarbonImmutable::parse($this->to))->toDateString();
        $this->readPanel = true;
    }

    public function updatedFrom(): void
    {
        $this->datesChanged();
    }

    public function updatedTo(): void
    {
        $this->datesChanged();
    }

    /** A new range: the picks and the part amount go (F3b review M6), and the reconciliation is read again. */
    private function datesChanged(): void
    {
        $this->reset('statementPicks', 'entryPicks', 'part');
        $this->readPanel = true;
    }

    /**
     * The totals bar's answer to a tick (renderless: nothing else is read or sent back): what is left of the statement
     * lines and of the entries picked, each read back from this bank, and their difference.
     *
     * @return array{statement: string, entries: string, difference: string, agree: bool, any: bool, several: bool}
     */
    #[Renderless]
    public function pickTotals(): array
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);

        return $this->picked($this->bank());
    }

    /** Confirms the proposal $match of this bank. */
    public function confirm(string $match): void
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $proposal = $this->matchOf($match) ?? abort(404);
        if ($this->attempt(fn () => app(ConfirmMatch::class)->handle($proposal), fields: ['match' => 'formError'])) {
            $this->readPanel = true;
            $this->showSaved(__('banking.reconcile.confirmed', ['amount' => $proposal->amount->format()]));
        }
    }

    /**
     * Completes the reconciliation of this bank as of the range's last day (`to`), the last day of a statement
     * (CompleteReconciliation, which refuses what is not settled, and any difference).
     */
    public function complete(): void
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $bank = $this->bank();
        $asOf = $this->toDay($bank);
        $done = $this->handleFieldErrors(fn () => app(CompleteReconciliation::class)->handle($bank, $asOf), fields: ['form' => 'formError', 'as_of' => 'formError']);
        if ($done !== null) {
            $this->readPanel = true;
            $this->showSaved(__('banking.reconcile.completed', ['day' => ReportDates::dayText($done->as_of)]));
        }
    }

    /** Runs the matcher on this bank now. */
    public function matchNow(): void
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $counts = app(RunMatcher::class)->handle($this->bank());
        $this->readPanel = true;
        $this->showSaved(__('banking.reconcile.matched_now', $counts));
    }

    /**
     * Matches the one statement line picked to the entries picked: each for what is left of it when the totals agree
     * (`formError|banking.reconcile.totals_differ` otherwise), or the one entry for the part amount typed
     * (`part|banking.reconcile.part_one_entry` with more than one). One line at a time
     * (`formError|banking.reconcile.one_line`).
     */
    public function match(): void
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $bank = $this->bank();
        $made = $this->handleFieldErrors(function () use ($bank): array {
            $picked = self::pickedIds($this->statementPicks);
            $lines = count($picked) === 1 ? app(ReconcileLines::class)->linesLeft($bank, $picked) : [];
            if (count($lines) !== 1) {
                throw new FieldError('picks', 'banking.reconcile.one_line');
            }
            $entryIds = self::pickedIds($this->entryPicks);
            if ($entryIds === []) {
                throw new FieldError('entries', 'banking.match.nothing');
            }
            $part = $this->moneyOrNull('part');
            if ($part !== null && count($entryIds) !== 1) {
                throw new FieldError('part', 'banking.reconcile.part_one_entry');
            }
            $left = app(ReconcileLines::class)->entriesLeft($bank, $entryIds);
            if ($part === null && (count($left) !== count($entryIds) || Money::sum($left)->compare(array_values($lines)[0]) !== 0)) {
                throw new FieldError('picks', 'banking.reconcile.totals_differ');
            }
            $line = BankStatementLine::query()->findOrFail(array_key_first($lines));

            return app(MatchByHand::class)->handle($line, $part === null ? $left : [$entryIds[0] => $part]);
        }, fields: ['picks' => 'formError', 'entries' => 'formError', 'line' => 'formError', 'amount' => 'formError']);

        if ($made !== null) {
            $this->reset('statementPicks', 'entryPicks', 'part');
            $this->readPanel = true;
            $this->showSaved(trans_choice('banking.reconcile.matched', count($made), ['count' => count($made)]));
        }
    }

    /** Opens the Set aside dialog about the statement line $line of this bank: in the books, nothing matched to it. */
    public function askSetAside(string $line): void
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $found = Str::isUuid($line) ? BankStatementLine::query()->where('bank_account_id', $this->bankId)->find($line) : null;
        $inBooks = app(LinesInBooks::class);
        abort_if($found === null || $inBooks->beforeBooks($found) || $inBooks->setAside($found)
            || BankMatch::query()->where('bank_statement_line_id', $found->id)->whereNull('voided_at')->exists(), 403);
        $this->ask('set_aside', $found->id);
    }

    /** The Set aside dialog's confirm: SetLineAside with the reason typed, only while the dialog is open. */
    public function setAside(): void
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $id = $this->asked('set_aside');
        if ($id === null) {
            return;
        }
        $line = BankStatementLine::query()->where('bank_account_id', $this->bankId)->findOrFail($id);
        $this->answer(fn () => app(SetLineAside::class)->handle($line, $this->reason), (string) __('banking.set_aside.done'));
    }

    /** Opens the Undo set aside dialog about the standing set-aside $aside of this bank. */
    public function askUndoSetAside(string $aside): void
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $found = $this->setAsideOf($aside);
        abort_if($found === null || $found->voided_at !== null, 403);
        $this->ask('undo_set_aside', $aside);
    }

    /** The Undo set aside dialog's confirm: VoidLineSetAside with the reason typed, only while the dialog is open. */
    public function undoSetAside(): void
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $id = $this->asked('undo_set_aside');
        if ($id === null) {
            return;
        }
        $aside = $this->setAsideOf($id) ?? abort(404);
        $this->answer(fn () => app(VoidLineSetAside::class)->handle($aside, $this->reason), (string) __('banking.set_aside.undone'));
    }

    /**
     * Runs a dialog's Action $run: once through, the dialog closes and $done shows; a refusal of the reason keeps the
     * dialog open under it, any other closes it and shows above the lists.
     */
    private function answer(Closure $run, string $done): void
    {
        $ran = $this->attempt($run, fields: ['line' => 'formError', 'aside' => 'formError']);
        if ($ran) {
            $this->readPanel = true;
            $this->stopAsking();
            $this->showSaved($done);
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }

    /** The set-aside $id of this bank, or null. */
    private function setAsideOf(string $id): ?BankLineSetAside
    {
        return Str::isUuid($id) ? BankLineSetAside::query()->where('bank_account_id', $this->bankId)->find($id) : null;
    }

    protected function requireVoidPage(): void
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
    }

    /** The screen undoes a match, never itself. */
    protected function mayAskVoid(): bool
    {
        return false;
    }

    /** Not this, or Void match: an unvoided match of this bank, for one who may reconcile. */
    protected function mayAskVoidOf(string $about): bool
    {
        $match = $this->may(BankingPermission::RECONCILE) ? $this->matchOf($about) : null;

        return $match !== null && $match->voided_at === null;
    }

    protected function voidWith(string $reason): string
    {
        $this->requirePermission(BankingPermission::RECONCILE);
        $match = $this->matchOf((string) $this->asked('void')) ?? abort(404);
        app(VoidMatch::class)->handle($match, $reason);
        $this->readPanel = true;

        return (string) __('banking.reconcile.undone', ['amount' => $match->amount->format()]);
    }

    /**
     * The Action's refusals about the match show above the lists.
     *
     * @return array<string, string>
     */
    protected function voidFields(): array
    {
        return ['match' => 'formError'];
    }

    private function bank(): BankAccount
    {
        return BankAccount::query()->findOrFail($this->bankId);
    }

    /** The match $id of this bank, or null. */
    private function matchOf(string $id): ?BankMatch
    {
        return Str::isUuid($id) ? BankMatch::query()->where('bank_account_id', $this->bankId)->find($id) : null;
    }

    /**
     * The ids ticked in $picks.
     *
     * @param  array<string, bool>  $picks
     * @return list<string>
     */
    private static function pickedIds(array $picks): array
    {
        return array_values(array_filter(array_map(strval(...), array_keys(array_filter($picks))), Str::isUuid(...)));
    }

    /** The range's last day when none is asked for: the latest day a statement of $bank ends on, else today. */
    private function defaultTo(BankAccount $bank): CarbonImmutable
    {
        return $this->endDays($bank)[0] ?? app(SchoolClock::class)->today();
    }

    /** `to` as a day, or defaultTo() when it is not one. */
    private function toDay(BankAccount $bank): CarbonImmutable
    {
        return FieldInput::isDate($this->to) ? CarbonImmutable::parse($this->to) : $this->defaultTo($bank);
    }

    /**
     * The days $bank's statements end on, latest first, read once in this request.
     *
     * @return list<CarbonImmutable>
     */
    private function endDays(BankAccount $bank): array
    {
        return $this->endDays ??= app(ReconciliationReads::class)->endDays($bank);
    }

    /** The range's first day when none is asked for: the start of the month before $to's. */
    private static function defaultFrom(CarbonImmutable $to): CarbonImmutable
    {
        return $to->subMonthNoOverflow()->startOfMonth();
    }

    /**
     * The days `to` is chosen from, latest first, each as shown: each day a statement of $bank ends on; today, so the
     * books' entries after the last statement can still be listed and matched (a line matched to a later entry, ruling
     * F4-2); and $to when it is neither (a day asked for in the address). None when the bank has no statement.
     *
     * @return array<string, string>
     */
    private function ends(BankAccount $bank, CarbonImmutable $to): array
    {
        $ends = [];
        foreach ($this->endDays($bank) as $day) {
            $ends[$day->toDateString()] = ReportDates::dayText($day);
        }
        if ($ends === []) {
            return [];
        }
        foreach ([app(SchoolClock::class)->today(), $to] as $day) {
            $ends[$day->toDateString()] ??= ReportDates::dayText($day);
        }
        krsort($ends);

        return $ends;
    }

    /**
     * What is left of the statement lines and the entries picked, each read back from this bank (none read when none is
     * picked), as the totals bar shows it: the two totals, their difference, whether they agree, whether anything is
     * picked, and whether more than one statement line is (one is matched at a time: Match stays disabled with a note,
     * live test M3; the screen also unticks the others as one is ticked).
     *
     * @return array{statement: string, entries: string, difference: string, agree: bool, any: bool, several: bool}
     */
    private function picked(BankAccount $bank): array
    {
        $reads = app(ReconcileLines::class);
        $lineIds = self::pickedIds($this->statementPicks);
        $entryIds = self::pickedIds($this->entryPicks);
        $linesLeft = $lineIds === [] ? [] : $reads->linesLeft($bank, $lineIds);
        $entriesLeft = $entryIds === [] ? [] : $reads->entriesLeft($bank, $entryIds);
        $statementTotal = Money::sum($linesLeft);
        $entriesTotal = Money::sum($entriesLeft);
        $difference = $statementTotal->minusAllowingNegative($entriesTotal);

        return [
            'statement' => $statementTotal->format(),
            'entries' => $entriesTotal->format(),
            'difference' => $difference->abs()->format(),
            'agree' => count($linesLeft) === 1 && $entriesLeft !== [] && $difference->isZero(),
            'any' => $linesLeft !== [] || $entriesLeft !== [],
            'several' => count($lineIds) > 1,
        ];
    }

    /**
     * The reconciliation as of $asOf, the range's last day: the day as shown; the figures against the statement that
     * ends on it (none when no statement does), each as shown; and the one completed for the day that stands, with who
     * completed it and whether it is in doubt. The bank's stale matches up to the day are read once for the figures and
     * the doubt; with a statement, the books are walked once for the figures and for the entries the screen lists
     * (ReconciliationReads::unclearedNowAndAsOf()), which come back second (null when not walked).
     *
     * @return array{array{day: string, figures: array<string, string>|null, balanced: bool, standing: string|null, inDoubt: bool}, list<Uncleared>|null}
     */
    private static function reconciliation(BankAccount $bank, CarbonImmutable $asOf): array
    {
        $reads = app(ReconciliationReads::class);
        $statement = $reads->endingOn($bank, $asOf);
        $standing = $reads->standing($bank, $asOf);
        $stale = $statement === null && $standing === null ? [] : app(MatchReads::class)->staleMatches($bank, $asOf);
        $figures = null;
        $open = null;
        if ($statement !== null) {
            ['as_of' => $uncleared, 'now' => $open] = $reads->unclearedNowAndAsOf($bank, $asOf);
            $figures = $reads->figures($bank, $asOf, $statement->closing_sign->signed($statement->closing_balance_amount), $reads->items($bank, $asOf, $stale, $uncleared));
        }

        return [[
            'day' => ReportDates::dayText($asOf),
            'figures' => $figures === null ? null : array_map(fn (Money $figure): string => $figure->format(), ReconciliationFigures::lines($figures)),
            'balanced' => $figures !== null && $figures['difference']->isZero(),
            'standing' => $standing === null ? null : (string) __('banking.reconcile.completed_by', [
                'when' => ReportDates::dayText(ReportDates::calendarDay($standing->completed_at)),
                'who' => $standing->completedBy->display_name,
            ]),
            'inDoubt' => $standing !== null && app(MatchReads::class)->inDoubt($standing, $stale),
        ], $open];
    }

    public function render(): View
    {
        $this->requirePermission(BankingPermission::REPORT_VIEW);
        $bank = $this->bank();
        $reads = app(ReconcileLines::class);
        $to = $this->toDay($bank);
        $from = FieldInput::isDate($this->from) ? CarbonImmutable::parse($this->from) : self::defaultFrom($to);
        $mayReconcile = $this->may(BankingPermission::RECONCILE);
        $open = null;
        if ($this->readPanel) {
            [$this->reconciliation, $open] = self::reconciliation($bank, ReportDates::calendarDay($to));
            $this->ends = $this->ends($bank, $to);
        }
        $voiding = ($asked = $this->asked('void')) === null ? null : $this->matchOf($asked);

        return view('banking::livewire.reconcile.account', [
            'bankName' => app(BankingAccounts::class)->labels([$bank->ledger_account_id])[$bank->ledger_account_id] ?? $bank->bank_name,
            'sections' => $reads->statementLines($bank, $from, $to, $mayReconcile),
            ...$reads->entries($bank, $from, $to, $open),
            'picked' => $this->picked($bank),
            'mayReconcile' => $mayReconcile,
            'ends' => $this->ends,
            'reconciliation' => $this->reconciliation,
            'voidConfirm' => $voiding === null ? '' : __('banking.reconcile.undo_confirm', ['amount' => $voiding->amount->format()]),
            'backUrl' => route('banking.reconcile.index', ['school' => app(CurrentSchool::class)->require()]),
        ])->title(__('banking.reconcile.title', ['bank' => $bank->bank_name]));
    }
}
