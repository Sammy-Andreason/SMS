<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Livewire;

use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Calculation\OpeningCheck;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\LedgerPermission;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\LedgerText;
use App\Modules\Ledger\Support\OpeningMonth;
use App\Platform\Http\FieldError;
use App\Platform\Money\InvalidAmount;
use App\Platform\Money\Money;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Ui\Forms\AsksToConfirm;
use App\Platform\Ui\Forms\HandlesFieldErrors;
use App\Platform\Ui\Forms\RequiresPermission;
use App\Platform\Ui\RouteAccess;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * `/books/opening` (design 3.16, 7.2; D46; plan L4, M11): the old books' closing trial balance typed into a grid of
 * every postable account (code, account, debit, credit), with its totals and, when they differ, what by; Save keeps
 * the figures (SaveOpeningFigures), Post saves them and posts the opening journal (PostOpeningJournal), Reverse (with
 * a reason, after a confirm) reverses the one in force (ReverseJournal). Below it the check: each account typed
 * against what the system holds from its opening journals, control accounts marked by where their figures come from
 * (students' opening balances, with a link; suppliers' opening bills), and what is left on Opening balance equity.
 * Read only once the switch-over month is closed. ledger.journal.post, checked on every request (boot).
 */
#[Layout('ui::layouts.school')]
class OpeningBalances extends Component
{
    use AsksToConfirm, HandlesFieldErrors, RequiresPermission;

    /**
     * The grid: each account's debit and credit as typed, by account id. Named without `Id`: typed, not a bound
     * record; SaveOpeningFigures checks every account.
     *
     * @var array<string, array{debit: string, credit: string}>
     */
    public array $figures = [];

    /** @var list<LedgerAccount>|null this request's accounts of the grid */
    private ?array $accounts = null;

    /** @var array<string, array{debit: Money, credit: Money}>|null this request's read of the saved figures */
    private ?array $saved = null;

    public function boot(): void
    {
        $this->requirePermission(LedgerPermission::JOURNAL_POST);
    }

    public function mount(): void
    {
        $saved = $this->saved();
        foreach ($this->accounts() as $account) {
            $figure = $saved[$account->id] ?? null;
            $this->figures[$account->id] = [
                'debit' => $figure === null || $figure['debit']->isZero() ? '' : $figure['debit']->formatShort(),
                'credit' => $figure === null || $figure['credit']->isZero() ? '' : $figure['credit']->formatShort(),
            ];
        }
    }

    /** Saves the figures as typed, and stays on the page. */
    public function save(): void
    {
        if ($this->saveFigures()) {
            $this->showSaved((string) __('ledger.opening.saved'));
        }
    }

    /** Saves the figures, then posts the opening journal from them. */
    public function post(): void
    {
        if (! $this->saveFigures()) {
            return;
        }
        $ref = $this->handleFieldErrors(fn (): JournalRef => app(PostOpeningJournal::class)->handle());
        if ($ref !== null) {
            $this->showSaved((string) __('ledger.opening.posted', ['journal' => $ref->journalNo]));
        }
    }

    /** Opens the Reverse dialog for the opening journal in force. */
    public function askReverse(): void
    {
        $inForce = OpeningReads::inForce() ?? abort(404);
        $this->ask('reverse', $inForce['journal_id']);
    }

    /** The dialog's confirm: reverses the journal it was opened for, with the reason typed. */
    public function confirmReverse(): void
    {
        $journalId = $this->asked('reverse');
        if ($journalId === null) {
            return;
        }

        $reversal = $this->handleFieldErrors(fn (): JournalRef => app(ReverseJournal::class)->handle($journalId, $this->reason));
        if ($reversal !== null) {
            $this->stopAsking();
            $this->showSaved((string) __('ledger.reverse.done', ['journal' => $reversal->journalNo]));
        } elseif ($this->refusedField !== 'reason') {
            $this->closeKeepingErrors();
        }
    }

    public function render(): View
    {
        $school = app(CurrentSchool::class)->require();
        $month = app(OpeningMonth::class);
        $switchOver = $month->switchOver();
        $system = OpeningReads::system();
        ['typed' => $typed, 'accounts' => $accounts] = OpeningReads::typed($this->saved(), $system);
        $rows = OpeningCheck::rows($typed, $system);
        $openingEquity = OpeningReads::openingEquity();
        $inForce = OpeningReads::inForce();
        $locked = $month->isLocked();

        return view('ledger::livewire.opening-balances', [
            'school' => $school,
            'switchOver' => $switchOver === null ? null : LedgerText::day($switchOver),
            'locked' => $locked,
            // The figures are read only while the journal is in force too: reverse, fix, post again (review 5a).
            'readOnly' => $locked || $inForce !== null,
            'accounts' => $this->accounts(),
            'totals' => $this->totals(),
            'inForce' => $inForce,
            'check' => array_map(fn (array $row): array => [
                'account' => $accounts[$row['account_id']] ?? null,
                'typed' => LedgerText::balance($row['typed']),
                'system' => LedgerText::balance($row['system']),
                'difference' => LedgerText::balance($row['difference']),
                'agrees' => $row['difference']->isZero(),
                'from' => $row['is_control'] ? $this->from($accounts[$row['account_id']] ?? null) : null,
            ], $rows),
            'differing' => OpeningCheck::differing($rows),
            // The one answer G4's close asks too (phase L review m3); said only once there is something to settle.
            'settled' => $rows !== [] && OpeningReads::settled(),
            'left' => OpeningCheck::left($openingEquity),
            // Which way 3900 is out (review M-3): its balance is credit less debit.
            'leftSide' => $openingEquity->isZero() ? null : ($openingEquity->isPositive() ? 'credit' : 'debit'),
        ])->title(__('ledger.opening.title'));
    }

    /**
     * Where a control account's opening figures come from, and the page that enters them when there is one the viewer
     * may open: students' opening balances (Fees), suppliers' opening bills (Payables, plan E2b: the route
     * `payables.opening` by name, opened only by one RouteAccess lets in, while Payables is on; off, the row says it must
     * be switched on), staff by a manual journal the principal approves. The Ledger imports neither module.
     *
     * @return array{label: string, url: string|null}|null
     */
    private function from(?LedgerAccount $account): ?array
    {
        return match ($account?->party_kind) {
            PartyKind::Student => [
                'label' => (string) __('ledger.opening.from_students'),
                'url' => Route::has('fees.opening') && app(SchoolModules::class)->isOn('fees') && $this->may('fees.setup.manage')
                    ? route('fees.opening', ['school' => app(CurrentSchool::class)->require()]) : null,
            ],
            PartyKind::Supplier => app(SchoolModules::class)->isOn('payables')
                ? [
                    'label' => (string) __('ledger.opening.from_suppliers'),
                    'url' => app(RouteAccess::class)->mayOpen('payables.opening') ? route('payables.opening', ['school' => app(CurrentSchool::class)->require()]) : null,
                ]
                : ['label' => (string) __('ledger.opening.from_suppliers_off'), 'url' => null],
            PartyKind::Staff => ['label' => (string) __('ledger.opening.from_staff'), 'url' => null],
            null => null,
        };
    }

    /** Saves the grid (SaveOpeningFigures); a refusal shows under its figure, or above the form. */
    private function saveFigures(): bool
    {
        // A figure's own field keeps its account id as it is (the default would camel-case it).
        $saved = $this->attempt(fn () => app(SaveOpeningFigures::class)->handle($this->typed()), fields: function (): array {
            $fields = ['figures' => 'formError'];
            foreach (array_keys($this->figures) as $accountId) {
                $fields["figures.{$accountId}.debit"] = "figures.{$accountId}.debit";
                $fields["figures.{$accountId}.credit"] = "figures.{$accountId}.credit";
            }

            return $fields;
        });
        if ($saved) {
            // This request's reads are of the figures before the save.
            $this->saved = null;
            $this->accounts = null;
        }

        return $saved;
    }

    /**
     * The grid's figures as SaveOpeningFigures takes them, leaving out an account with nothing typed. A figure on both
     * sides, or an amount that is not one, is refused under it.
     *
     * @return list<array{account_id: string, side: Side, amount: Money}>
     */
    private function typed(): array
    {
        $typed = [];
        foreach ($this->figures as $accountId => $sides) {
            $accountId = (string) $accountId;
            $debit = $this->moneyOrNull("figures.{$accountId}.debit") ?? Money::zero();
            $credit = $this->moneyOrNull("figures.{$accountId}.credit") ?? Money::zero();
            if ($debit->isPositive() && $credit->isPositive()) {
                throw new FieldError("figures.{$accountId}.debit", 'ledger.opening.one_side');
            }
            if ($debit->isZero() && $credit->isZero()) {
                continue;
            }
            $typed[] = ['account_id' => $accountId, 'side' => $debit->isPositive() ? Side::Debit : Side::Credit, 'amount' => $debit->isPositive() ? $debit : $credit];
        }

        return $typed;
    }

    /**
     * The grid's totals, read leniently (an amount not yet readable counts as nothing), formatted.
     *
     * @return array{debit: string, credit: string, difference: string, balanced: bool}
     */
    private function totals(): array
    {
        $debit = Money::sum(array_map(fn (array $sides): Money => self::lenient($sides['debit']), $this->figures));
        $credit = Money::sum(array_map(fn (array $sides): Money => self::lenient($sides['credit']), $this->figures));

        return [
            'debit' => $debit->format(),
            'credit' => $credit->format(),
            'difference' => $debit->minusAllowingNegative($credit)->abs()->format(),
            'balanced' => $debit->equals($credit),
        ];
    }

    private static function lenient(string $typed): Money
    {
        try {
            return trim($typed) !== '' ? Money::parse(trim($typed)) : Money::zero();
        } catch (InvalidAmount) {
            return Money::zero();
        }
    }

    /**
     * The grid's accounts, read once a request: every postable live account but Opening balance equity (the system
     * works it out), with any that holds a saved figure (marked when it no longer takes postings), by code.
     *
     * @return list<LedgerAccount>
     */
    private function accounts(): array
    {
        return $this->accounts ??= array_values(LedgerAccount::query()
            ->where(fn ($query) => $query->postable()->whereNotIn('id', AccountMapping::query()->where('mapping_key', ChartAccounts::OPENING_EQUITY)->select('account_id'))
                ->orWhereIn('id', array_keys($this->saved())))
            ->orderBy('code')->get()->all());
    }

    /**
     * The saved figures, read once a request (the grid's accounts and the check both need them). A save re-reads
     * them on the next request.
     *
     * @return array<string, array{debit: Money, credit: Money}>
     */
    private function saved(): array
    {
        return $this->saved ??= OpeningReads::figures();
    }
}
