<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\OpeningArrears;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\JournalKind;
use App\Modules\Ledger\Livewire\Journals\Show as JournalShow;
use App\Modules\Ledger\Livewire\OpeningBalances;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\OpeningEntry;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use App\Platform\Ui\SourceLinks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * The opening balances screen (design 3.16, 7.2; plan L4, M11): the old books' closing trial balance typed into a
 * grid of every account, with its totals and what it differs by; Post and Reverse of the opening journal; and the
 * check below it, typed against the system per account, with what is left on Opening balance equity. Read only once
 * the switch-over month is closed. The accountant's (ledger.journal.post); never anyone else's.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('shows the opening balances to the accountant, and to no one else', function (): void {
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    ActsInSchool::none();

    http()->actingAs($accountant)->get("/s/{$a->slug}/books/opening")->assertOk()->assertSee(__('ledger.opening.title'));
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($a, $role))->get("/s/{$a->slug}/books/opening")->assertForbidden();
    }

    $nav = fn (User $user): array => inSchool($a, fn (): array => array_map(fn (NavItem $item): string => $item->route, app(Navigation::class)->for(app(SchoolAccess::class)->resolve($user, $a))));
    expect(in_array('ledger.opening', $nav($accountant), true))->toBeTrue()
        ->and(in_array('ledger.opening', $nav(ActsInSchool::userWithRole($a, Role::Principal)), true))->toBeFalse();
});

it('takes the figures on the grid with their totals, posts the opening journal and reverses it', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $bank = LedgerChart::account('1100')->id;
    $receivable = LedgerChart::account('1200')->id;
    $surplus = LedgerChart::account('3100')->id;

    $screen = Livewire::test(OpeningBalances::class);
    $screen->set("figures.{$bank}.debit", '100,000')
        ->set("figures.{$receivable}.debit", '50,000')
        ->set("figures.{$surplus}.credit", '140,000')
        ->assertViewHas('totals', fn (array $totals): bool => $totals['debit'] === 'Nu. 150,000.00' && $totals['credit'] === 'Nu. 140,000.00' && $totals['balanced'] === false)
        ->assertSee(__('ledger.opening.differs', ['amount' => 'Nu. 10,000.00']));

    // A figure on both sides is refused under its account.
    $screen->set("figures.{$bank}.credit", '5')->call('save')->assertHasErrors(["figures.{$bank}.debit"]);
    expect(OpeningFigure::query()->count())->toBe(0);

    $screen->set("figures.{$bank}.credit", '')->set("figures.{$surplus}.credit", '150,000')->call('save')->assertHasNoErrors();
    $screen->assertViewHas('totals', fn (array $totals): bool => $totals['balanced'] === true)
        ->assertDontSee(__('ledger.opening.differs', ['amount' => 'Nu. 0.00']));
    expect(OpeningFigure::query()->count())->toBe(3);

    // Posted: the receivable is left to Fees, so 3900 holds it until the students' opening balances come in.
    $screen->call('post')->assertHasNoErrors();
    $journal = Journal::query()->where('source_type', OpeningEntry::SOURCE_TYPE)->sole();
    expect($journal->kind)->toBe(JournalKind::Opening)->and($journal->entry_date->toDateString())->toBe('2026-11-01');
    $screen->assertSee($journal->journal_no)
        ->assertSee(__('ledger.opening.from_students'))
        ->assertSee(__('ledger.opening.left_debit', ['amount' => 'Nu. 50,000.00']))
        ->assertSee(trans_choice('ledger.opening.accounts_differ', 1, ['count' => 1]));

    Postings::post(OpeningArrears::request((string) Str::uuid7(), Student::factory()->create()->id, Money::ngultrum(50_000), CarbonImmutable::parse('2026-11-01'), 'Owed'));
    Livewire::test(OpeningBalances::class)->assertSee(__('ledger.opening.left', ['amount' => 'Nu. 0.00']))->assertSee(__('ledger.opening.all_agree'));

    // Reverse, with a reason, from the same page.
    $screen->call('askReverse')->set('reason', '')->call('confirmReverse')->assertHasErrors(['reason']);
    $screen->set('reason', 'The bank was typed wrong')->call('confirmReverse')->assertHasNoErrors();
    expect(Journal::query()->where('reverses_journal_id', $journal->id)->count())->toBe(1);
    $screen->assertDontSee(__('ledger.opening.reverse'))->assertSee(__('ledger.opening.post'));
});

it('is read only once the switch-over month is closed', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $bank = LedgerChart::account('1100')->id;
    Livewire::test(OpeningBalances::class)->set("figures.{$bank}.debit", '100')->call('save')->assertHasNoErrors();
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    Livewire::test(OpeningBalances::class)
        ->assertSee(__('ledger.opening.locked'))
        ->assertDontSee(__('ledger.opening.save'))
        ->set("figures.{$bank}.debit", '200')->call('save')
        ->assertHasErrors(['formError']);
    expect(OpeningFigure::query()->sole()->debit_amount->formatShort())->toBe('100');
});

it('refuses a figure on an account the grid does not show', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $group = LedgerChart::account('1000')->id;

    Livewire::test(OpeningBalances::class)->set("figures.{$group}", ['debit' => '5', 'credit' => ''])->call('save')->assertHasErrors(['formError']);
    expect(OpeningFigure::query()->count())->toBe(0);
});

it('links the opening journal to this page and offers its reverse on the journal page, never another module\'s opening document', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    Livewire::test(OpeningBalances::class)->set('figures.'.LedgerChart::account('1100')->id.'.debit', '100')->call('post')->assertHasNoErrors();
    $journal = Journal::query()->where('source_type', OpeningEntry::SOURCE_TYPE)->sole();

    expect(app(SourceLinks::class)->for(OpeningEntry::SOURCE_TYPE, OpeningEntry::query()->sole()->id))
        ->toBe(['url' => route('ledger.opening', ['school' => $a]), 'label' => __('ledger.source_link.opening')]);
    Livewire::test(JournalShow::class, ['journal' => $journal])->assertSee(__('ledger.reverse.button'));

    // Another module's opening document (kind opening too) is corrected through its own document.
    $theirs = Postings::post(Postings::request([Postings::line('1510', Side::Debit, 100), Postings::line('3900', Side::Credit, 100)], '2026-11-01', kind: PostingKind::Opening));
    Livewire::test(JournalShow::class, ['journal' => Journal::query()->findOrFail($theirs->id)])->assertDontSee(__('ledger.reverse.button'))->call('askReverse')->assertForbidden();
});

it('shows the grid read only while the opening journal is in force: reverse, fix, post again', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $bank = LedgerChart::account('1100')->id;
    $screen = Livewire::test(OpeningBalances::class);
    $screen->set("figures.{$bank}.debit", '100')->call('post')->assertHasNoErrors();

    $screen->assertSee(__('ledger.opening.posted_note'))->assertDontSee(__('ledger.opening.save'))->assertSee(__('ledger.opening.reverse'));
    $screen->set("figures.{$bank}.debit", '200')->call('save')->assertHasErrors(['formError']);
    expect(OpeningFigure::query()->sole()->debit_amount->formatShort())->toBe('100');
});

it('marks a row whose account no longer takes postings, and leaves opening equity off the grid', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $equipment = LedgerChart::account('1510');
    Livewire::test(OpeningBalances::class)->set("figures.{$equipment->id}.debit", '100')->call('save')->assertHasNoErrors();
    app(ArchiveAccount::class)->handle($equipment);

    $screen = Livewire::test(OpeningBalances::class);
    // In the chart screens' words: an account "takes entries" (phase L review m5).
    $screen->assertSee('No longer takes entries')
        ->assertDontSee(__('ledger.opening.figure_debit', ['account' => LedgerChart::account('3900')->label()]));
    $screen->call('post')->assertHasErrors(['formError']);
    $screen->assertSee($equipment->label().' no longer takes entries. Clear its figure and save again.');

    // Cleared, it saves.
    $screen->set("figures.{$equipment->id}.debit", '')->call('save')->assertHasNoErrors();
    expect(OpeningFigure::query()->count())->toBe(0);
});

it('hides Reverse on the opening journal\'s page once the switch-over month is closed', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    Livewire::test(OpeningBalances::class)->set('figures.'.LedgerChart::account('1100')->id.'.debit', '100')->call('post')->assertHasNoErrors();
    $journal = Journal::query()->where('source_type', OpeningEntry::SOURCE_TYPE)->sole();
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    Livewire::test(JournalShow::class, ['journal' => $journal])->assertDontSee(__('ledger.reverse.button'))->call('askReverse')->assertForbidden();
});

it('says the opening is settled only when every account agrees and nothing is left on opening equity (phase L review m3)', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $bank = LedgerChart::account('1100')->id;
    $receivable = LedgerChart::account('1200')->id;
    $surplus = LedgerChart::account('3100')->id;

    $screen = Livewire::test(OpeningBalances::class);
    $screen->set("figures.{$bank}.debit", '100,000')->set("figures.{$receivable}.debit", '50,000')
        ->set("figures.{$surplus}.credit", '150,000')->call('save')->call('post')->assertHasNoErrors();
    $screen->assertDontSee(__('ledger.opening.settled'));

    Postings::post(OpeningArrears::request((string) Str::uuid7(), Student::factory()->create()->id, Money::ngultrum(50_000), CarbonImmutable::parse('2026-11-01'), 'Owed'));
    Livewire::test(OpeningBalances::class)->assertSee(__('ledger.opening.settled'));
});
