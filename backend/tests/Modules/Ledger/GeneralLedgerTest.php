<?php

declare(strict_types=1);

use App\Modules\Ledger\Calculation\NormalSide;
use App\Modules\Ledger\Calculation\RunningBalance;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Livewire\GeneralLedger as GeneralLedgerScreen;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Queries\BalanceReads;
use App\Modules\Ledger\Reports\GeneralLedger;
use App\Modules\People\Models\Student;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Postings;

/*
 * The general ledger (design 7.2, 8.1): one account over a range, its opening balance, its lines in date order with
 * the running balance, each opening its journal; a control account also by party.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The closing balance of $code's general ledger from $from to $to, by RunningBalance.
 */
function ledgerClosing(string $code, string $from, string $to, ?PartyRef $party = null): Money
{
    $account = LedgerChart::account($code);
    $ledger = BalanceReads::ledger($account->id, CarbonImmutable::parse($from), CarbonImmutable::parse($to), $party);
    $running = new RunningBalance;
    foreach ($running->over($account->type, $ledger['opening'], $ledger['lines']) as $line) {
        // Read through, so the closing balance is the last line's.
    }

    return $running->closing();
}

it("the general ledger's closing balance equals the trial balance line", function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    $pema = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 1400000, '2026-11-05'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 1000000), Postings::line('fees.receivable', Side::Credit, 1000000, $pema)], '2026-11-12', description: 'Receipt RCT-1'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 250000), Postings::line('1100', Side::Credit, 250000)], '2026-11-20', description: 'Electricity for October'));
    Postings::post(Postings::request([Postings::line('5220', Side::Debit, 50000), Postings::line('1100', Side::Credit, 50000)], '2026-12-10', description: 'Electricity for November'));

    // Over December only, the opening balance is November's close.
    $ledger = BalanceReads::ledger(LedgerChart::account('1100')->id, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'));
    $lines = iterator_to_array($ledger['lines'], false);
    expect($ledger['opening']->chhetrum)->toBe(750000)
        ->and($lines)->toHaveCount(1)
        ->and($lines[0])->toMatchArray(['entry_date' => '2026-12-10', 'description' => 'Electricity for November', 'party_id' => null])
        ->and($lines[0]['credit']->chhetrum)->toBe(50000);

    // For every account with lines, the general ledger's close is the trial balance line, on its normal side.
    foreach (BalanceReads::trialBalance(null, CarbonImmutable::parse('2026-12-31')) as $row) {
        $line = NormalSide::net($row['type'], $row['debit'], $row['credit']);
        expect(ledgerClosing($row['code'], '2026-11-01', '2026-12-31')->equals($line))->toBeTrue($row['code'])
            ->and(ledgerClosing($row['code'], '2026-12-01', '2026-12-31')->equals($line))->toBeTrue($row['code']);
    }

    // On screen: the opening balance, each line with its running balance, each line opening its journal.
    $journal = Journal::query()->where('description', 'Electricity for October')->sole();
    Livewire::withQueryParams(['account' => LedgerChart::account('1100')->id, 'from' => '2026-11-01', 'to' => '2026-12-31'])->test(GeneralLedgerScreen::class)
        ->assertOk()
        ->assertSee(__('ledger.general.opening'))
        ->assertSeeInOrder(['Receipt RCT-1', 'Nu. 10,000.00', 'Electricity for October', 'Nu. 2,500.00', 'Nu. 7,500.00', 'Electricity for November', 'Nu. 7,000.00'])
        ->assertSee(route('ledger.journals.show', ['school' => $a, 'journal' => $journal]));

    // An income account runs on the credit side; an account that is not the school's, or no id, shows nothing.
    Livewire::withQueryParams(['account' => LedgerChart::account('4010')->id, 'from' => '2026-11-01', 'to' => '2026-12-31'])->test(GeneralLedgerScreen::class)
        ->assertSee('Nu. 14,000.00')->assertDontSee('(Nu. 14,000.00)');
    Livewire::withQueryParams(['account' => 'not-an-id', 'from' => '2026-11-01'])->test(GeneralLedgerScreen::class)->assertOk()->assertSet('account', '');
    Livewire::withQueryParams(['account' => (string) Str::uuid7()])->test(GeneralLedgerScreen::class)->assertOk()->assertSet('account', '');

    // The export says the same.
    $rows = iterator_to_array(app(ReportRegistry::class)->get(GeneralLedger::KEY)->rows(['account' => LedgerChart::account('1100')->id, 'from' => '2026-11-01', 'to' => '2026-12-31']), false);
    expect(end($rows))->toMatchArray(['description' => __('ledger.general.closing'), 'balance' => Money::chhetrum(700000)]);
});

it('a control account lists by party and the parties add up to the account', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    // Pema is a student of the school, so People names her; Karma's id is no student here, shown by kind and id.
    $pema = Student::factory()->create(['first_name' => 'Pema', 'last_name' => 'Dorji', 'admission_no' => '2026-014'])->id;
    $karma = (string) Str::uuid7();
    Postings::post(Postings::charge($pema, 1400000, '2026-11-05'));
    Postings::post(Postings::charge($karma, 900000, '2026-11-05'));
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 600000), Postings::line('fees.receivable', Side::Credit, 600000, $pema)], '2026-11-12'));
    // Karma's December charge is after the date asked.
    Postings::post(Postings::charge($karma, 900000, '2026-12-05'));

    $receivable = LedgerChart::account('1200');
    $parties = BalanceReads::parties($receivable->id, CarbonImmutable::parse('2026-11-30'));
    ksort($parties);
    $expected = [$pema => 800000, $karma => 900000];
    ksort($expected);

    expect(array_map(fn (Money $balance): int => $balance->chhetrum, $parties))->toBe($expected)
        ->and(Money::sum($parties)->equals(ledgerClosing('1200', '2026-11-01', '2026-11-30')))->toBeTrue()
        // One party's ledger holds only that party's lines.
        ->and(ledgerClosing('1200', '2026-11-01', '2026-11-30', new PartyRef(PartyKind::Student, $pema))->chhetrum)->toBe(800000)
        ->and(ledgerClosing('1200', '2026-11-01', '2026-12-31', new PartyRef(PartyKind::Student, $karma))->chhetrum)->toBe(1800000);

    // On screen: the account by party, adding up to the account, and a party's own lines.
    Livewire::withQueryParams(['account' => $receivable->id, 'from' => '2026-11-01', 'to' => '2026-11-30'])->test(GeneralLedgerScreen::class)
        ->assertOk()
        ->assertSee(__('ledger.general.by_party'))
        ->assertSeeInOrder(['Pema Dorji (2026-014)', 'Nu. 8,000.00'])
        ->assertSeeInOrder(['Student '.substr($karma, -8), 'Nu. 9,000.00'])
        ->assertSee('Nu. 17,000.00');
    Livewire::withQueryParams(['account' => $receivable->id, 'from' => '2026-11-01', 'to' => '2026-11-30', 'party' => $pema])->test(GeneralLedgerScreen::class)
        ->assertOk()
        ->assertSet('party', $pema)
        ->assertSee(__('ledger.general.showing_party', ['party' => 'Pema Dorji (2026-014)']))
        ->assertSee('Nu. 6,000.00')
        ->assertDontSee('Nu. 9,000.00');

    // The export names each line's party beside its id.
    $rows = iterator_to_array(app(ReportRegistry::class)->get(GeneralLedger::KEY)->rows(['account' => $receivable->id, 'from' => '2026-11-01', 'to' => '2026-11-30']), false);
    $named = array_values(array_filter($rows, fn (array $row): bool => isset($row['party_id'])));
    expect(array_column($named, 'party'))->toBe(['Pema Dorji (2026-014)', 'Student '.substr($karma, -8), 'Pema Dorji (2026-014)'])
        ->and(array_column($named, 'party_id'))->toBe([$pema, $karma, $pema]);

    // A party on an account that is not a control account is dropped.
    Livewire::withQueryParams(['account' => LedgerChart::account('1100')->id, 'party' => $pema])->test(GeneralLedgerScreen::class)->assertSet('party', '');
});
