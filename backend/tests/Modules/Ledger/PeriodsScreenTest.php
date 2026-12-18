<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\DiscardJournalDraft;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Finding;
use App\Modules\Ledger\Contracts\SubledgerCheck;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Modules\Ledger\Livewire\MonthEndPackPanel;
use App\Modules\Ledger\Livewire\Periods;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerPeriodEvent;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Support\CloseChecklist;
use App\Modules\Ledger\Support\LedgerCloseChecks;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\ManualJournals;
use Tests\Support\ScreenPermissions;

/*
 * The Periods screen, `/books/periods` (design 3.12, 3.15, 7.2; plan G4; D43): each financial year's twelve months with
 * their status and who closed them; the next month to close with its checklist, each line passed, blocking or a warning
 * with a reason box; Close (the accountant's, ledger.period.close); Reopen on the latest closed month (the principal's,
 * ledger.period.reopen, with a reason); the event log. Seen by whoever may see the books (ledger.journal.view).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-03-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with its 2027 books (switched over on 1 January), its principal and school admin, and its accountant
 * (Sonam Wangmo) signed in.
 *
 * @return array{School, User, User, User}
 */
function periodsScreen(): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $accountant->forceFill(['display_name' => 'Sonam Wangmo'])->save();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $admin = ActsInSchool::userWithRole($school, Role::SchoolAdmin);
    booksOf($school);
    ActsInSchool::signedIn($school, $accountant);

    return [$school, $accountant, $principal, $admin];
}

/** @return list<string> */
function periodsNav(School $school, User $user): array
{
    return ScreenPermissions::navRoutes($school, $user);
}

it('shows the months, the next month\'s checklist, and closes it for the accountant', function (): void {
    [$school, $accountant, $principal, $admin] = periodsScreen();

    $screen = Livewire::test(Periods::class);
    $screen->assertSee('2027')
        ->assertSeeInOrder(['January 2027', 'February 2027', 'December 2027'])
        ->assertSee(__('ledger.periods.next', ['month' => 'January 2027']))
        ->assertSee(__('ledger.close.check.'.LedgerCloseChecks::VERIFIED))
        ->assertSee(__('ledger.close.check.'.LedgerCloseChecks::OPENING_SETTLED))
        ->assertSee(__('ledger.periods.close'))
        ->assertDontSee(__('ledger.periods.reopen'));

    // A draft waiting in January: the line says it blocks, Close is not offered (browser test M16), and sent anyway it
    // is refused in words before any confirm, once, above the checklist.
    $draft = ManualJournals::stationery('2027-01-20');
    $blocked = __('ledger.close.blocked', ['checks' => __('ledger.close.check.'.LedgerCloseChecks::NO_DRAFTS)]);
    $screen->call('$refresh')->assertSee(__('ledger.periods.blocks'))
        ->assertDontSee(__('ledger.periods.close'))->assertSee(__('ledger.periods.put_right_first'));
    $screen->call('askClose', FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole()->id)
        ->assertSet('asking', '')->assertHasErrors('formError')
        ->assertDontSeeHtml('role="alertdialog"');
    expect(substr_count($screen->html(), e($blocked)))->toBe(1);
    $screen->call('confirmClose');
    $screen->assertSee(__('ledger.close.check.'.LedgerCloseChecks::NO_DRAFTS));
    expect(FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole()->status)->toBe(PeriodStatus::Open);

    app(DiscardJournalDraft::class)->handle($draft, 'Not needed now');
    // Close asks first, naming the month; nothing is closed until it is confirmed.
    $screen->call('askClose', FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole()->id)
        ->assertSee(__('ledger.periods.close_confirm', ['month' => 'January 2027']));
    expect(FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole()->status)->toBe(PeriodStatus::Open);
    $screen->call('confirmClose')->assertHasNoErrors();
    $screen->assertSee(__('ledger.periods.closed_by', ['who' => 'Sonam Wangmo', 'when' => '10 Mar 2027']))
        ->assertSee(__('ledger.periods.next', ['month' => 'February 2027']))
        ->assertSee(__('ledger.periods.event.closed'));
    expect(FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole()->status)->toBe(PeriodStatus::Closed);

    // A Close for the month the screen showed, sent after that month was closed: refused, the next month left open
    // (the reasons typed were for the month shown).
    $screen->call('askClose', FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole()->id)->call('confirmClose')->assertHasErrors(['formError' => __('ledger.periods.moved_on')]);
    // A confirm sent with no dialog open (Cancel pressed on the refusal) does nothing; a month id that is not one is refused.
    $screen->call('stopAsking')->call('confirmClose')->assertHasNoErrors();
    Livewire::test(Periods::class)->call('askClose', 'not-a-month')->assertForbidden();
    expect(FiscalPeriod::query()->where('starts_on', '2027-02-01')->sole()->status)->toBe(PeriodStatus::Open);

    // The nav shows it to whoever may see the books, with the ledger on.
    inSchool($school, fn () => SchoolModule::query()->create(['module_key' => 'ledger', 'enabled_at' => now()]));
    expect(periodsNav($school, $accountant))->toContain('ledger.periods')
        ->and(periodsNav($school, $principal))->toContain('ledger.periods')
        ->and(periodsNav($school, $admin))->toContain('ledger.periods');
});

it('a warning on the screen takes a reason, kept with the close', function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
    Banking::books();
    Banking::transfer('1010', '1100', 5_000, on: '2026-11-10');

    $field = Periods::reasonField(LedgerCloseChecks::CASH_COUNTED);
    $screen = Livewire::test(Periods::class);
    $screen->assertSee(__('ledger.periods.warning'))
        // Each reason box's hint fits its warning (live test M13).
        ->assertSee(__('ledger.periods.reason_hint.ledger.cash_counted'))->assertSee(__('ledger.periods.reason_hint.banking.reconciled'))
        // A month before the books began says so, not Open (live test M13); the month to close is Open.
        ->assertSee(__('ledger.periods.status_before_books'));
    $from = (string) LedgerCloseChecks::firstMonth(app(BooksSetup::class)->switchOverDate());
    $before = FiscalPeriod::query()->where('status', PeriodStatus::Open)->where('starts_on', '<', $from)->pluck('id')->all();
    $screen->assertViewHas('years', fn (array $years): bool => $before !== []
        && collect($years)->flatMap(fn (mixed $year): array => is_array($year) && is_array($year['months']) ? $year['months'] : [])
            ->every(fn (mixed $month): bool => is_array($month) && $month['beforeBooks'] === in_array($month['id'], $before, true)));
    $screen->call('askClose', FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole()->id)->call('confirmClose')
        // The refusal shows inside the dialog, which stays open (live test M2): its message, then the reason why.
        ->assertSet('asking', 'close')
        ->assertSeeHtmlInOrder(['role="alertdialog"', e(__('ledger.periods.close_confirm', ['month' => 'November 2026'])), 'id="confirm-dialog-refusal"', e(Str::before((string) __('ledger.close.needs_reason'), ':checks'))])
        ->assertHasErrors('formError');
    // Shown once: in the dialog, not above the page behind it too (browser test M16).
    expect(substr_count($screen->html(), e(Str::before((string) __('ledger.close.needs_reason'), ':checks'))))->toBe(1);
    $screen->call('stopAsking')->assertSet('asking', '');

    $screen->set("reasons.{$field}", 'Counted Nu. 12,000 on 30 Nov by Sonam')
        ->set('reasons.'.Periods::reasonField('banking.reconciled'), 'The statement comes in December')
        ->call('askClose', FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole()->id)->call('confirmClose')->assertHasNoErrors();

    expect(LedgerPeriodEvent::query()->sole()->overrides)->toEqual([
        LedgerCloseChecks::CASH_COUNTED => 'Counted Nu. 12,000 on 30 Nov by Sonam',
        'banking.reconciled' => 'The statement comes in December',
    ]);
    $screen->assertSee('Counted Nu. 12,000 on 30 Nov by Sonam');
});

it('a failed check of the books shows its words only, never the check\'s internal name in brackets (live re-test N3)', function (): void {
    periodsScreen();
    // A subledger check that fails while the screen is read, then passes again (the harness verifies after the test).
    $failing = new class implements SubledgerCheck, SubledgerChecks
    {
        public bool $fails = true;

        public function checks(): array
        {
            return [$this];
        }

        public function name(): string
        {
            return 'payables.owed_per_supplier';
        }

        public function run(): array
        {
            return $this->fails ? [new Finding('payables.owed_per_supplier', 'Accounts payable for Valley Power is Nu. 7,754.00, but their bills owe Nu. 7,433.00.')] : [];
        }
    };
    app()->instance('periods-test.failing-check', $failing);
    app()->tag(['periods-test.failing-check'], SubledgerChecks::TAG);

    $html = Livewire::test(Periods::class)
        ->assertSee(__('ledger.periods.blocks'))
        ->assertSee('Accounts payable for Valley Power is Nu. 7,754.00, but their bills owe Nu. 7,433.00.')
        ->assertDontSee('[payables.owed_per_supplier]')
        ->html();
    // No internal check name, `[module.some_check]`, anywhere in the checklist's text.
    expect(preg_match('/\[[a-z_]+\.[a-z_]+\]/', strip_tags($html)))->toBe(0);
    $failing->fails = false;
});

it('offers no Close for a month that has not ended, and says when it can be', function (): void {
    periodsScreen();
    $january = FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole();
    $february = FiscalPeriod::query()->where('starts_on', '2027-02-01')->sole();
    Livewire::test(Periods::class)->call('askClose', $january->id)->call('confirmClose');
    Livewire::test(Periods::class)->call('askClose', $february->id)->call('confirmClose');

    // 10 March: March is next, with its checks, but no Close until 1 April.
    Livewire::test(Periods::class)
        ->assertSee(__('ledger.periods.next', ['month' => 'March 2027']))
        ->assertSee(__('ledger.close.check.'.LedgerCloseChecks::VERIFIED))
        ->assertSee(__('ledger.periods.not_ended', ['day' => '1 Apr 2027']))
        ->assertDontSee(__('ledger.periods.close'))
        // Sent anyway, it is refused in words.
        ->call('askClose', FiscalPeriod::query()->where('starts_on', '2027-03-01')->sole()->id)->call('confirmClose')
        ->assertHasErrors(['formError' => __('ledger.close.not_ended', ['month' => 'March 2027', 'day' => '1 Apr 2027'])]);
    expect(FiscalPeriod::query()->where('starts_on', '2027-03-01')->sole()->status)->toBe(PeriodStatus::Open);
});

/** How many reads of manual journal drafts $act makes (the checklist's "no draft waiting" reads them; nothing else here). */
function periodsDraftReads(Closure $act): int
{
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        $reads += str_contains($query->sql, 'from "journal_drafts"') ? 1 : 0;
    });
    $act();

    return $reads;
}

it('works out the checklist only for whoever may close, once a request; the pack panel polls without it', function (): void {
    [$school, , , $admin] = periodsScreen();
    $january = FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole();
    $once = periodsDraftReads(fn () => app(CloseChecklist::class)->run($january));
    expect($once)->toBeGreaterThan(0);

    // The accountant: one run a request, on the first render and on each later one.
    $screen = null;
    expect(periodsDraftReads(function () use (&$screen): void {
        $screen = Livewire::test(Periods::class);
    }))->toBe($once);
    expect(periodsDraftReads(fn () => $screen?->call('$refresh')))->toBe($once);
    // Opening the dialog is one request, one run. The close: its own run under its lock, then one for the next
    // month's list; the pack panel is told.
    expect(periodsDraftReads(fn () => $screen?->call('askClose', $january->id)))->toBe($once);
    expect(periodsDraftReads(fn () => $screen?->call('confirmClose')->assertDispatched(MonthEndPackPanel::MONTHS_CHANGED)))->toBe(2 * $once)
        ->and($january->fresh()?->status)->toBe(PeriodStatus::Closed);

    // The pack panel is its own component: its poll re-renders only itself, never the checklist.
    $panel = Livewire::test(MonthEndPackPanel::class)->assertSee('January 2027');
    expect(periodsDraftReads(fn () => $panel->call('$refresh')))->toBe(0);

    // The school admin sees the books but may not close: the checklist is never worked out.
    ActsInSchool::signedIn($school, $admin);
    expect(periodsDraftReads(fn () => Livewire::test(Periods::class)->assertSee(__('ledger.periods.next', ['month' => 'February 2027']))->assertSee(__('ledger.periods.checks_for_closer'))->call('$refresh')))->toBe(0);
});

it('the principal reopens the latest closed month with a reason; no one else may', function (): void {
    [$school, , $principal, $admin] = periodsScreen();
    $january = FiscalPeriod::query()->where('starts_on', '2027-01-01')->sole();
    $february = FiscalPeriod::query()->where('starts_on', '2027-02-01')->sole();
    Livewire::test(Periods::class)->call('askClose', $january->id)->call('confirmClose');
    Livewire::test(Periods::class)->call('askClose', $february->id)->call('confirmClose');

    // The accountant may not reopen.
    Livewire::test(Periods::class)->assertDontSee(__('ledger.periods.reopen'))->call('askReopen', $february->id)->assertForbidden();

    ActsInSchool::signedIn($school, $principal);
    // Only the latest closed month is offered.
    Livewire::test(Periods::class)->call('askReopen', $january->id)->assertForbidden();
    $screen = Livewire::test(Periods::class);
    $screen->assertSee(__('ledger.periods.reopen'))->assertDontSee(__('ledger.periods.close'));
    $screen->call('askReopen', $february->id)->call('confirmReopen')->assertHasErrors('reason');
    $screen->set('reason', 'A receipt was missed')->call('confirmReopen')->assertHasNoErrors();
    $screen->assertSee('A receipt was missed')
        ->assertSee(__('ledger.periods.event.reopened'));
    expect($february->fresh()?->status)->toBe(PeriodStatus::Open)
        ->and($january->fresh()?->status)->toBe(PeriodStatus::Closed);

    // The school admin sees the books, closes and reopens nothing.
    ActsInSchool::signedIn($school, $admin);
    Livewire::test(Periods::class)->assertDontSee(__('ledger.periods.reopen'))->assertDontSee(__('ledger.periods.close'))
        ->call('askClose', $february->id)->assertForbidden();
    Livewire::test(Periods::class)->call('confirmClose')->assertForbidden();
    Livewire::test(Periods::class)->call('askReopen', $january->id)->assertForbidden();
});
