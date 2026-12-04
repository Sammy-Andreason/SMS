<?php

declare(strict_types=1);

use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Jobs\VerifyLedgerJob;
use App\Modules\Ledger\Livewire\Journals\Index as JournalsIndex;
use App\Modules\Ledger\Livewire\Journals\Show as JournalShow;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Reports\JournalRegister;
use App\Modules\Ledger\Support\VerifyStatus;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Numbering\Numbering;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\NavItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Postings;

/*
 * The journals (design 7.2): the list with its filters and the nightly check's banner, one journal with its lines,
 * its source document, who posted it and when, and its reversal; the journal register (design 8.1), every number
 * in order. Read only, for whoever may see the books (Review Focus 10): never a facilitator.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('shows the journals and the books reports to whoever may see the books, and to no facilitator', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $ref = Postings::post(Postings::request([Postings::line('5220', Side::Debit, 250000), Postings::line('1100', Side::Credit, 250000)], '2026-11-20'));
    $journal = Journal::query()->findOrFail($ref->id);
    ActsInSchool::none();

    $paths = ['books/journals', "books/journals/{$journal->id}", 'books/ledger', 'books/trial-balance'];
    foreach ([Role::Accountant, Role::Principal, Role::SchoolAdmin, Role::Support] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        foreach ($paths as $path) {
            http()->actingAs($user)->get("/s/{$a->slug}/{$path}")->assertOk();
        }
    }
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);
    foreach ($paths as $path) {
        http()->actingAs($facilitator)->get("/s/{$a->slug}/{$path}")->assertForbidden();
    }

    // The nav gives the three screens once the ledger is on.
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    $routes = inSchool($a, fn (): array => array_map(fn (NavItem $item): string => $item->route, app(Navigation::class)->for(app(SchoolAccess::class)->resolve($principal, $a))));
    expect($routes)->toContain('ledger.journals', 'ledger.general', 'ledger.trial')
        ->and(in_array('ledger.accounts', $routes, true))->toBeFalse();
});

it('lists the journals with their filters', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $bill = Postings::post(Postings::request([Postings::line('5220', Side::Debit, 250000), Postings::line('1100', Side::Credit, 250000)], '2026-11-20', description: 'Electricity bill'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 12345), Postings::line('4210', Side::Credit, 12345)], '2026-12-03', description: 'Bank interest'));
    Postings::reverse($bill, '2026-12-05');
    // A second journal on the reversal's day, and one dated back after them: the list is by date, then by number.
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 1000), Postings::line('1100', Side::Credit, 1000)], '2026-12-05', description: 'Second bill'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 1000), Postings::line('1100', Side::Credit, 1000)], '2026-11-18', description: 'Backdated bill'));

    $list = Livewire::test(JournalsIndex::class);
    $list->assertOk()
        ->assertSeeInOrder(['Second bill', 'Reversal of JV-2026-000001', 'Bank interest', 'Electricity bill', 'Backdated bill'])
        ->assertSee('Electricity bill')->assertSee('Nu. 2,500.00')->assertSee(__('ledger.journal_kind.reversal'));

    // By date, kind, account and number (by description and amount: the reversal's description names the journal it reverses, and an account's name is a filter choice).
    $list->set('from', '2026-12-01')->assertDontSee('Electricity bill')->assertSee('Nu. 123.45')->set('from', '');
    $list->set('to', '2026-11-30')->assertSee('Electricity bill')->assertDontSee('Nu. 123.45')->set('to', '');
    $list->set('filterValues.kind', 'reversal')->assertSee('Reversal of JV-2026-000001')->assertDontSee('Nu. 123.45')->set('filterValues.kind', '');
    $list->set('filterValues.account', LedgerChart::account('4210')->id)->assertSee('Nu. 123.45')->assertDontSee('Electricity bill')->set('filterValues.account', '');
    $list->set('filterValues.source', 'tests.source')->assertSee('Nu. 123.45')->set('filterValues.source', '');
    $list->set('search', '000002')->assertSee('Nu. 123.45')->assertDontSee('Electricity bill');
    // A source type no journal has is no choice: it filters nothing.
    $list->set('search', '')->set('filterValues.source', 'fees.payment')->assertSee('Electricity bill');

    // A journal shows its lines, who posted it and when, and its reversal; the reversal what it reverses.
    $original = Journal::query()->where('journal_no', 'JV-2026-000001')->sole();
    $reversal = Journal::query()->where('journal_no', 'JV-2026-000003')->sole();
    Livewire::test(JournalShow::class, ['journal' => $original])->assertOk()
        ->assertSeeInOrder(['5220', 'Electricity and water', 'Nu. 2,500.00', '1100', 'Bank of Bhutan', 'Nu. 2,500.00'])
        ->assertSee(__('ledger.journal.reversed_by', ['journal' => 'JV-2026-000003']))
        ->assertSee(route('ledger.journals.show', ['school' => $a, 'journal' => $reversal]))
        ->assertSee(__('ledger.journal.no_source_link'));
    Livewire::test(JournalShow::class, ['journal' => $reversal])->assertOk()
        ->assertSee(__('ledger.journal.reverses', ['journal' => 'JV-2026-000001']))
        ->assertSee(route('ledger.journals.show', ['school' => $a, 'journal' => $original]));

    // Another school's journal is no journal here (one made by its factory, with no lines, so its books are not checked).
    ChecksBooksAfterEach::leaveUnchecked("another school's journal is a factory row with no lines");
    $b = twoSchools()[1];
    $theirs = inSchool($b, fn (): Journal => Journal::factory()->create());
    http()->actingAs(ActsInSchool::userWithRole($a, Role::Accountant))->get("/s/{$a->slug}/books/journals/{$theirs->id}")->assertNotFound();
});

it('a journal links to its source document', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14000]]);
    $charge = FeeCharge::query()->where('student_id', $pema->student_id)->firstOrFail();

    $paid = Journal::query()->where('source_type', 'fees.payment')->where('source_id', $payment->id)->sole();
    Livewire::test(JournalShow::class, ['journal' => $paid])->assertOk()
        ->assertSee(__('fees.source_link.payment'))
        ->assertSee(route('fees.payments.receipt', ['school' => $school, 'payment' => $payment->id]));

    $charged = Journal::query()->where('source_type', 'fees.charge')->where('source_id', $charge->id)->sole();
    Livewire::test(JournalShow::class, ['journal' => $charged])->assertOk()
        ->assertSee(route('fees.students.show', ['school' => $school, 'student' => $pema->student_id]))
        // Its receivable line names the student (PartyLabels), not the id.
        ->assertSee(__('people.student.party_label', ['name' => $pema->student->fullName(), 'number' => $pema->student->admission_no]));

    // The journal list names each source in words.
    Livewire::test(JournalsIndex::class)->assertSee(__('ledger.source_type.fees.payment'))->assertSee(__('ledger.source_type.fees.charge'));
});

it('the journal register lists every number in order with no gap', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    foreach (['2026-12-03', '2026-11-20', '2026-11-25'] as $day) {
        Postings::post(Postings::request([Postings::line('5220', Side::Debit, 1000), Postings::line('1100', Side::Credit, 1000)], $day, description: "Bill of {$day}"));
    }

    $register = app(ReportRegistry::class)->get(JournalRegister::KEY);
    $rows = iterator_to_array($register->rows(['year' => '2026']), false);
    $numbers = array_values(array_filter($rows, fn (array $row): bool => is_int($row['sequence'] ?? null) && isset($row['journal_no'])));

    // Every number in order (not by date), and the proof: issued, listed, none missing.
    expect(array_column($numbers, 'journal_no'))->toBe(['JV-2026-000001', 'JV-2026-000002', 'JV-2026-000003'])
        ->and(array_column($numbers, 'entry_date'))->toBe(['3 Dec 2026', '20 Nov 2026', '25 Nov 2026'])
        ->and($rows[0])->toMatchArray(['description' => __('ledger.register.issued'), 'sequence' => 3])
        ->and($rows[1])->toMatchArray(['description' => __('ledger.register.listed'), 'sequence' => 3])
        ->and($rows[2])->toMatchArray(['description' => __('ledger.register.missing'), 'sequence' => 0]);

    // A number the counter handed out with no journal is shown missing, in its place.
    ChecksBooksAfterEach::leaveUnchecked('a journal number is given out with no journal, to show the register finds it');
    DB::transaction(fn (): int => app(Numbering::class)->next('journal', '2026'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 1000), Postings::line('1100', Side::Credit, 1000)], '2026-12-04'));

    $rows = iterator_to_array($register->rows(['year' => '2026']), false);
    expect($rows[2])->toMatchArray(['description' => __('ledger.register.missing'), 'sequence' => 1])
        ->and(array_slice(array_column($rows, 'sequence'), 3))->toBe([1, 2, 3, 4, 5])
        ->and($rows[6])->toMatchArray(['sequence' => 4, 'journal_no' => null, 'status' => __('ledger.register.missing_number')])
        ->and($rows[7])->toMatchArray(['sequence' => 5, 'journal_no' => 'JV-2026-000005']);

    // Exported from the journals screen, the year's register is a queued run.
    expect(app(ExportReport::class)->now($register, ['year' => '2026'], ReportFormat::Xlsx))->not->toBe('');
    Livewire::test(JournalsIndex::class)->call('export', 'xlsx')->assertSet('exportRunId', fn (?string $id): bool => $id !== null);
});

it('the banner shows when the nightly check failed', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);

    // Never checked: no banner.
    expect(VerifyStatus::latest())->toBeNull();
    Livewire::test(JournalsIndex::class)->assertDontSee(__('ledger.verify.failed_banner', ['date' => '20 Dec 2026']));

    Carbon::setTestNow('2026-12-18 02:00:00');
    app(AuditWriter::class)->record(VerifyLedgerJob::PASSED, after: ['journals' => 0]);
    Carbon::setTestNow('2026-12-19 02:00:00');
    app(AuditWriter::class)->record(VerifyLedgerJob::FAILED, after: ['findings' => [['check' => 'balanced', 'message' => 'JV-2026-000001 does not balance']]]);
    Carbon::setTestNow('2026-12-20 10:00:00');

    $latest = VerifyStatus::latest();
    expect($latest['passed'] ?? null)->toBeFalse()
        ->and(isset($latest['at']) ? $latest['at']->toDateString() : null)->toBe('2026-12-19');
    Livewire::test(JournalsIndex::class)->assertSee(__('ledger.verify.failed_banner', ['date' => '19 Dec 2026']));

    // The next night's check passes: the banner goes, and the last check is named.
    Carbon::setTestNow('2026-12-20 02:00:00');
    app(AuditWriter::class)->record(VerifyLedgerJob::PASSED, after: ['journals' => 0]);
    Carbon::setTestNow('2026-12-20 10:00:00');
    expect(VerifyStatus::latest()['passed'] ?? null)->toBeTrue();
    Livewire::test(JournalsIndex::class)
        ->assertDontSee(__('ledger.verify.failed_banner', ['date' => '19 Dec 2026']))
        ->assertSee(__('ledger.verify.passed_note', ['date' => '20 Dec 2026']));

    // Another school's failure is not this school's.
    inSchool(twoSchools()[1], fn () => app(AuditWriter::class)->record(VerifyLedgerJob::FAILED, after: []));
    expect(VerifyStatus::latest()['passed'] ?? null)->toBeTrue();
});
