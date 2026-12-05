<?php

declare(strict_types=1);

use App\Modules\Ledger\Contracts\AccountRef;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SubledgerChecks;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\RecordOpeningBill;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\Ledger\PayablesCloseChecks;
use App\Modules\Payables\Ledger\PayablesSubledgerChecks;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * Accounts payable tied per supplier (design 10.2 property 4; plan E2b): each supplier's balance on the payable
 * account equals what is owed on their approved, unvoided bills, both ways (PayablesSubledgerChecks, run by
 * ledger:verify); and the month close warns while a bill dated in the month is a draft or waits (PayablesCloseChecks).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** @return list<string> what the payables tie found */
function payablesFindings(): array
{
    $found = [];
    foreach (app(PayablesSubledgerChecks::class)->checks() as $check) {
        foreach ($check->run() as $finding) {
            $found[] = $finding->line();
        }
    }

    return $found;
}

it('accounts payable per supplier equals what is owed on its bills', function (): void {
    [$school] = Bills::books();
    $druk = Bills::supplier();
    $tashi = Bills::supplier('Tashi Hardware');
    Bills::submitted($druk, 4_500, 'INV-1');
    $waiting = Bills::submitted($tashi, 40_000, 'INV-2');
    $voided = Bills::submitted($tashi, 2_000, 'INV-3');
    app(RecordOpeningBill::class)->handle($tashi->id, 'OLD-1', CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'), Money::ngultrum(30_000), 'Owed at the switch-over');
    Bills::principal($school);
    app(ApproveBill::class)->handle($waiting);
    app(VoidBill::class)->handle($voided, 'Entered twice');

    $books = app(PartyBalances::class)->balances('payables.payable', PartyKind::Supplier);
    expect(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(4_500), $tashi->id => Money::ngultrum(70_000)])
        ->and($books)->toEqual(BillReads::owedBySupplier())
        ->and(app(PayablesSubledgerChecks::class)->checks()[0]->name())->toBe('payables.owed_per_supplier')
        ->and(payablesFindings())->toBe([])
        // Tagged, so ledger:verify runs it.
        ->and(array_map(fn (mixed $checks): string => is_object($checks) ? $checks::class : '', iterator_to_array(app()->tagged(SubledgerChecks::TAG))))->toContain(PayablesSubledgerChecks::class)
        ->and(app(LedgerVerifier::class)->run()->lines())->toBe([]);
});

it('verify reports a supplier whose ledger balance disagrees', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the books are made to disagree on purpose');
    Bills::books();
    $druk = Bills::supplier();
    $tashi = Bills::supplier('Tashi Hardware');
    Bills::submitted($druk, 4_500, 'INV-1');

    // Posted on the side, as no Action would: the books owe Tashi Hardware Nu. 1,000 with no bill behind it, and
    // Druk Stationers Nu. 1,500 less than their bill says (both directions of the tie).
    $side = fn (string $supplierId, Side $payable, int $ngultrum) => Transactions::run(fn () => app(Poster::class)->post(new PostingRequest(CarbonImmutable::parse('2026-11-12'), 'On the side', 'test.side', (string) Str::uuid7(), 'posted', [
        new PostingLine(AccountRef::id(LedgerChart::account('5120')->id), $payable === Side::Credit ? Side::Debit : Side::Credit, Money::ngultrum($ngultrum)),
        new PostingLine(AccountRef::mapping('payables.payable'), $payable, Money::ngultrum($ngultrum), new PartyRef(PartyKind::Supplier, $supplierId)),
    ])));
    $side($tashi->id, Side::Credit, 1_000);
    $side($druk->id, Side::Debit, 1_500);

    $findings = payablesFindings();
    expect($findings)->toHaveCount(2)
        ->and(implode("\n", $findings))->toContain('[payables.owed_per_supplier]')
        ->and(implode("\n", $findings))->toContain('Tashi Hardware')
        ->and(implode("\n", $findings))->toContain('Druk Stationers')
        ->and(app(LedgerVerifier::class)->run()->lines())->toContain(...$findings);
});

it('skips the tie in a school that never switched Payables on', function (): void {
    ActsInSchool::as(School::factory()->create());

    expect(app(PayablesSubledgerChecks::class)->checks())->toBe([]);
});

it('still ties a school that switched Payables on and then off (review m2)', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the books are made to disagree on purpose');
    [$school, $accountant] = Bills::books();
    $druk = Bills::supplier();
    Bills::submitted($druk, 4_500, 'INV-1');
    ActsInSchool::signedIn($school, ActsInSchool::setupAdmin($school));
    app(SwitchModule::class)->handle('payables', false);
    ActsInSchool::signedIn($school, $accountant);

    expect(app(PayablesSubledgerChecks::class)->checks())->not->toBe([])
        ->and(payablesFindings())->toBe([]);

    Transactions::run(fn () => app(Poster::class)->post(new PostingRequest(CarbonImmutable::parse('2026-11-12'), 'On the side', 'test.side', (string) Str::uuid7(), 'posted', [
        new PostingLine(AccountRef::id(LedgerChart::account('5120')->id), Side::Debit, Money::ngultrum(1_000)),
        new PostingLine(AccountRef::mapping('payables.payable'), Side::Credit, Money::ngultrum(1_000), new PartyRef(PartyKind::Supplier, $druk->id)),
    ])));
    expect(payablesFindings())->toHaveCount(1);
});

it('a bill still in draft warns at the month close', function (): void {
    Bills::books();
    $druk = Bills::supplier();
    $checks = app(PayablesCloseChecks::class);
    $november = CarbonImmutable::parse('2026-11-01');

    $result = $checks->forMonth($november)[0];
    expect([$result->name, $result->passed, $result->blocks])->toBe(['payables.bills_waiting', true, false])
        ->and(array_map(fn (mixed $c): string => is_object($c) ? $c::class : '', iterator_to_array(app()->tagged(CloseChecks::TAG))))->toContain(PayablesCloseChecks::class);

    // A draft dated in November, and one waiting for the principal: a warning, which does not block the close.
    Bills::draft($druk, number: 'INV-1');
    Bills::submitted($druk, 40_000, 'INV-2', '2026-11-12');
    Bills::submitted($druk, 4_500, 'INV-3', '2026-11-13');
    $result = $checks->forMonth($november)[0];
    expect([$result->passed, $result->blocks])->toBe([false, false])
        ->and($result->message)->toBe(trans_choice('payables.close.bills_waiting', 2, ['count' => 2]))
        // December has none.
        ->and($checks->forMonth(CarbonImmutable::parse('2026-12-01'))[0]->passed)->toBeTrue();
});
