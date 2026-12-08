<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Banking\Actions\VoidMatch;
use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\BalanceSign;
use App\Modules\Banking\Ledger\BankingCloseChecks;
use App\Modules\Banking\Livewire\Reconcile\Account as ReconcileAccount;
use App\Modules\Banking\Livewire\Reconcile\Index as ReconcileIndex;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\Bills;
use Tests\Support\FeePayments;
use Tests\Support\Periods;

/*
 * Completing a bank reconciliation (plan F4, D43; Review Focus 3): as of the last day of a statement, the books' balance
 * less the receipts not yet on the statement, plus the payments not yet on it, equals the statement's balance (less
 * what the statement shows that is not yet in the books). Every statement line up to the day must be matched, nothing
 * proposed or stale, and no difference left. A completed reconciliation is in doubt once a match it counted is voided
 * or its entry voided; then, and only then, the same day may be completed again.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * November on the bank 1100: Nu. 250,000 banked on 2 Nov (on the statement on 3 Nov, matched), a cheque of Nu. 6,000
 * paid on 27 Nov and a receipt of Nu. 14,000 on 29 Nov, neither on the statement. The books read 258,000 on 30 Nov,
 * the statement 250,000.
 *
 * @return array{school: School, deposit: MoneyTransfer, cheque: MoneyTransfer, receipt: MoneyTransfer, line: BankStatementLine}
 */
function reconNovember(int $closing = 250_000): array
{
    [$school] = Banking::books();
    $deposit = Banking::transfer('1010', '1100', 250_000, on: '2026-11-02');
    $cheque = Banking::transfer('1100', '1010', 6_000, on: '2026-11-27', description: 'Cheque 1002');
    $receipt = Banking::transfer('1010', '1100', 14_000, on: '2026-11-29');
    [, [$line]] = BankMatches::statement('2026-11-01', '2026-11-30', $closing, [[250_000, 0, '2026-11-03']]);
    reconMatch($line, $deposit->id, 250_000);

    return ['school' => $school, 'deposit' => $deposit, 'cheque' => $cheque, 'receipt' => $receipt, 'line' => $line];
}

/** Matches $line by hand to the bank's entry of the document $sourceId for Nu. $ngultrum. */
function reconMatch(BankStatementLine $line, string $sourceId, int $ngultrum, string $event = 'recorded'): BankMatch
{
    return app(MatchByHand::class)->handle($line, [BankMatches::ledgerLine($sourceId, $event)->id => Money::ngultrum($ngultrum)])[0];
}

function reconComplete(string $asOf = '2026-11-30'): BankReconciliation
{
    return app(CompleteReconciliation::class)->handle(BankStatements::bank(), CarbonImmutable::parse($asOf));
}

/** The clock a minute on, so what happens next is after what came before. */
function reconLater(): void
{
    Carbon::setTestNow(Carbon::now()->addMinute());
}

/** Banking's item of November's close checklist. */
function reconCloseCheck(): CloseCheckResult
{
    return array_values(array_filter(app(BankingCloseChecks::class)->forMonth(CarbonImmutable::parse('2026-11-01')), fn (CloseCheckResult $r): bool => $r->name === BankingCloseChecks::NAME))[0];
}

it('ledger balance less uncleared items equals the statement balance', function (): void {
    reconNovember();

    $done = reconComplete();

    expect($done->as_of->toDateString())->toBe('2026-11-30')
        ->and($done->bank_account_id)->toBe(BankStatements::bank()->id)
        ->and($done->ledger_balance_amount->equals(Money::ngultrum(258_000)))->toBeTrue()
        ->and($done->ledger_sign)->toBe(BalanceSign::Credit)
        ->and($done->uncleared_in_amount->equals(Money::ngultrum(14_000)))->toBeTrue()
        ->and($done->uncleared_out_amount->equals(Money::ngultrum(6_000)))->toBeTrue()
        ->and($done->statement_balance_amount->equals(Money::ngultrum(250_000)))->toBeTrue()
        ->and($done->statement_sign)->toBe(BalanceSign::Credit)
        ->and($done->difference_amount->isZero())->toBeTrue()
        ->and($done->completed_by_user_id)->toBe(auth()->id())
        ->and(AuditEvent::query()->where('action', CompleteReconciliation::AUDIT)->count())->toBe(1)
        ->and(app(MatchReads::class)->inDoubt($done))->toBeFalse();

    // The books' items as of the day: the receipt and the cheque, nothing on the statement's side.
    $items = app(ReconciliationReads::class)->items(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'));
    expect(array_map(fn (array $item): string => $item['line']->description, $items['uncleared']))->toBe(['Cheque 1002', 'Cash banked'])
        ->and($items['unmatched'])->toBe([]);
});

it('cannot complete with a difference', function (): void {
    reconNovember(closing: 249_000);

    expect(refusedWith(fn () => reconComplete()))->toBe('form|banking.reconcile.difference')
        ->and(BankReconciliation::query()->count())->toBe(0);
});

it('cannot complete while a statement line is unmatched', function (): void {
    reconNovember(closing: 249_850);
    [, [$charge]] = BankMatches::statement('2026-11-30', '2026-11-30', 249_850, [[0, 150, '2026-11-30']], opening: 250_000);

    expect(refusedWith(fn () => reconComplete()))->toBe('form|banking.reconcile.unmatched');

    // The charge is entered, and the matcher only proposes it (same amount, no reference): still not settled.
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyOut, 150, on: '2026-11-30');
    app(RunMatcher::class)->handle(BankStatements::bank());
    expect(BankMatch::query()->where('bank_statement_line_id', $charge->id)->sole()->status->value)->toBe('proposed')
        ->and(refusedWith(fn () => reconComplete()))->toBe('form|banking.reconcile.unsettled');

    app(VoidMatch::class)->handle(BankMatch::query()->where('bank_statement_line_id', $charge->id)->sole(), 'Matched by hand instead');
    reconMatch($charge, $adjustment->id, 150);

    expect(reconComplete()->ledger_balance_amount->equals(Money::ngultrum(257_850)))->toBeTrue();
});

it('needs a statement that ends on the day', function (): void {
    reconNovember();

    expect(refusedWith(fn () => reconComplete('2026-11-29')))->toBe('as_of|banking.reconcile.no_statement');
});

it('a date already reconciled is refused, unless the standing reconciliation is in doubt', function (): void {
    ['line' => $line, 'deposit' => $deposit] = reconNovember();
    $first = reconComplete();

    reconLater();
    expect(refusedWith(fn () => reconComplete()))->toBe('form|banking.reconcile.already_completed');

    // The deposit's match is undone: the reconciliation leaned on it, so it is in doubt.
    reconLater();
    app(VoidMatch::class)->handle(BankMatch::query()->where('bank_statement_line_id', $line->id)->sole(), 'Wrong entry');
    expect(app(MatchReads::class)->inDoubt($first))->toBeTrue()
        ->and(refusedWith(fn () => reconComplete()))->toBe('form|banking.reconcile.unmatched');

    // Matched again and completed again: the new one stands and is not in doubt.
    reconLater();
    reconMatch($line, $deposit->id, 250_000);
    $second = reconComplete();

    expect(BankReconciliation::query()->count())->toBe(2)
        ->and(app(ReconciliationReads::class)->standing(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'))?->id)->toBe($second->id)
        ->and(app(MatchReads::class)->inDoubt($second))->toBeFalse();
    reconLater();
    expect(refusedWith(fn () => reconComplete()))->toBe('form|banking.reconcile.already_completed');
});

it('voiding a matched receipt puts a completed reconciliation in doubt', function (): void {
    ['pema' => $pema] = FeePayments::school();
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();
    $payment = FeePayments::record([[$pema->student_id, 14_000]], on: '2026-11-12', method: PaymentMethod::Cheque, ref: 'CHQ 552211');
    // Whatever else the school's bank holds is the old books' balance, which no statement line shows.
    $books = Banking::balance('1100', '2026-11-30');
    [, [$line]] = BankMatches::statement('2026-11-01', '2026-11-30', (int) ($books->chhetrum / 100), [[14_000, 0, '2026-11-13', 'CHQ-552211']], opening: (int) ($books->chhetrum / 100) - 14_000);
    reconMatch($line, $payment->id, 14_000);
    $done = reconComplete();
    expect(app(MatchReads::class)->inDoubt($done))->toBeFalse();

    reconLater();
    app(VoidPayment::class)->handle($payment, 'The cheque bounced');

    // The deposit's match is stale (its receipt voided): in doubt, and the day is not settled.
    expect(app(MatchReads::class)->inDoubt($done))->toBeTrue()
        ->and(refusedWith(fn () => reconComplete()))->toBe('form|banking.reconcile.unsettled');

    // The bounce arrives on December's statement and is matched to the reversal: the pair clears, nothing is stale, yet
    // the books as of 30 Nov changed under the reconciliation, so it stays in doubt until the day is completed again.
    reconLater();
    [, [$bounce]] = BankMatches::statement('2026-12-01', '2026-12-02', (int) ($books->chhetrum / 100) - 14_000, [[0, 14_000, '2026-12-02', 'RETURNED CHQ']], opening: (int) ($books->chhetrum / 100));
    reconMatch($bounce, $payment->id, 14_000, 'voided');
    expect(app(MatchReads::class)->staleMatches(BankStatements::bank()))->toBe([])
        ->and(app(MatchReads::class)->inDoubt($done))->toBeTrue();

    reconLater();
    $again = reconComplete();
    expect($again->uncleared_out_amount->equals(Money::ngultrum(14_000)))->toBeTrue()
        ->and(app(MatchReads::class)->inDoubt($again))->toBeFalse();
});

it('a bounced cheque settled before completing leaves the reconciliation sound', function (): void {
    ['pema' => $pema] = FeePayments::school();
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();
    $payment = FeePayments::record([[$pema->student_id, 14_000]], on: '2026-11-12', method: PaymentMethod::Cheque, ref: 'CHQ 552211');
    $books = (int) (Banking::balance('1100', '2026-11-30')->chhetrum / 100);
    [, [$deposit, $bounce]] = BankMatches::statement('2026-11-01', '2026-11-30', $books - 14_000, [[14_000, 0, '2026-11-13'], [0, 14_000, '2026-11-18']], opening: $books - 14_000);
    reconMatch($deposit, $payment->id, 14_000);
    reconLater();
    app(VoidPayment::class)->handle($payment, 'The cheque bounced');
    reconLater();
    reconMatch($bounce, $payment->id, 14_000, 'voided');
    reconLater();

    $done = reconComplete();
    reconLater();

    expect(app(MatchReads::class)->inDoubt($done))->toBeFalse();
});

it('a receipt matched to a statement line after the day is still not cleared as of the day', function (): void {
    ['receipt' => $receipt] = reconNovember();
    [, [$december]] = BankMatches::statement('2026-12-01', '2026-12-02', 264_000, [[14_000, 0, '2026-12-02']], opening: 250_000);
    reconMatch($december, $receipt->id, 14_000);

    $done = reconComplete();

    expect($done->uncleared_in_amount->equals(Money::ngultrum(14_000)))->toBeTrue()
        ->and($done->difference_amount->isZero())->toBeTrue();
});

it('a statement line matched to an entry dated after the day is the statement\'s item as of the day', function (): void {
    reconNovember(closing: 249_850);
    // The bank charged Nu. 150 on 30 Nov; the books took it on 1 Dec.
    [, [$charge]] = BankMatches::statement('2026-11-30', '2026-11-30', 249_850, [[0, 150, '2026-11-30']], opening: 250_000);
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyOut, 150, on: '2026-12-01');
    reconMatch($charge, $adjustment->id, 150);

    $done = reconComplete();

    expect($done->unmatched_out_amount->equals(Money::ngultrum(150)))->toBeTrue()
        ->and($done->ledger_balance_amount->equals(Money::ngultrum(258_000)))->toBeTrue()
        ->and($done->difference_amount->isZero())->toBeTrue();
});

it('a receipt voided after the day was still in the books on the day, and its pair clears once both are in', function (): void {
    ['receipt' => $receipt] = reconNovember();
    // November is closed, so the receipt's void is dated today (5 Dec).
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    app(VoidTransfer::class)->handle($receipt, 'Never banked');
    $items = app(ReconciliationReads::class);

    expect(array_map(fn (array $item): string => $item['uncleared']->formatPlain(), $items->items(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'))['uncleared']))->toBe(['6000.00', '14000.00'])
        ->and(reconComplete()->uncleared_in_amount->equals(Money::ngultrum(14_000)))->toBeTrue()
        // On 5 Dec both the receipt and its reversal are in the books and clear each other.
        ->and(array_map(fn (array $item): string => $item['uncleared']->formatPlain(), $items->items(BankStatements::bank(), CarbonImmutable::parse('2026-12-05'))['uncleared']))->toBe(['6000.00']);
});

it('needs banking.reconcile', function (): void {
    ['school' => $school] = reconNovember();
    Bills::principal($school);

    expect(fn () => reconComplete())->toThrow(AuthorizationException::class);
});

it('the reconcile screen shows the figures as of the last day, completes it, and the list of banks shows the day and when it is in doubt', function (): void {
    ['line' => $line] = reconNovember();
    $screen = fn () => Livewire::withQueryParams(['from' => '2026-11-01', 'to' => '2026-11-30'])->test(ReconcileAccount::class, ['account' => BankStatements::bank()]);

    $screen()->assertSee(__('banking.reconcile.complete_title', ['day' => '30 Nov 2026']))
        ->assertSee('Nu. 258,000.00')->assertSee('Nu. 14,000.00')->assertSee('Nu. 6,000.00')->assertSee('Nu. 250,000.00')
        ->call('complete')
        ->assertSee(__('banking.reconcile.completed', ['day' => '30 Nov 2026']))
        ->assertDontSee(__('banking.reconcile.complete'))
        ->assertHasNoErrors();
    expect(BankReconciliation::query()->count())->toBe(1);
    Livewire::test(ReconcileIndex::class)->assertSee('30 Nov 2026')->assertDontSee(__('banking.reconcile.last_in_doubt', ['day' => '30 Nov 2026']));

    // A day no statement ends on has nothing to complete.
    Livewire::withQueryParams(['from' => '2026-11-01', 'to' => '2026-11-29'])->test(ReconcileAccount::class, ['account' => BankStatements::bank()])
        ->assertSee(__('banking.reconcile.no_statement_on', ['day' => '29 Nov 2026']));

    reconLater();
    app(VoidMatch::class)->handle(BankMatch::query()->where('bank_statement_line_id', $line->id)->sole(), 'Wrong entry');
    Livewire::test(ReconcileIndex::class)->assertSee(__('banking.reconcile.last_in_doubt', ['day' => '30 Nov 2026']));
    $screen()->assertSee(__('banking.reconcile.in_doubt'))
        ->call('complete')->assertSee(__('banking.reconcile.unmatched'));

    // One who only reads the books sees the figures, never Complete.
    Bills::principal(app(CurrentSchool::class)->require());
    $screen()->assertSee(__('banking.reconcile.complete_title', ['day' => '30 Nov 2026']))->assertDontSee(__('banking.reconcile.complete'))
        ->call('complete')->assertForbidden();
});

it('a statement line dated up to the day and imported after completing keeps the reconciliation in doubt until it is completed again, matched or not (re-review I-A)', function (): void {
    reconNovember();
    $done = reconComplete();
    expect(app(MatchReads::class)->inDoubt($done))->toBeFalse();

    // An overlapping statement that also ends on 30 Nov brings a charge of 25 Nov that the first did not have.
    reconLater();
    [, [$charge]] = BankMatches::statement('2026-11-20', '2026-11-30', 249_950, [[0, 50, '2026-11-25']], opening: 250_000);
    expect(app(MatchReads::class)->inDoubt($done))->toBeTrue();

    // Matched, the line still leaves the completed day in doubt: the stored figures did not count it.
    reconLater();
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyOut, 50, on: '2026-11-25');
    reconMatch($charge, $adjustment->id, 50);
    expect(app(MatchReads::class)->inDoubt($done))->toBeTrue()
        ->and(reconCloseCheck()->passed)->toBeFalse();

    // Completed again, the new one counts the line and stands sound.
    reconLater();
    $again = reconComplete();
    expect($again->ledger_balance_amount->equals(Money::ngultrum(257_950)))->toBeTrue()
        ->and(app(MatchReads::class)->inDoubt($again))->toBeFalse()
        ->and(reconCloseCheck()->passed)->toBeTrue();
});

it('a statement imported in the same second as the completion, after it, still counts as imported since (I-A, same second)', function (): void {
    reconNovember();
    $done = reconComplete();

    // No reconLater(): the clock has not moved, so the import's time equals the completion's to the second.
    [, [$interest]] = BankMatches::statement('2026-11-28', '2026-12-31', 250_120, [[120, 0, '2026-11-30']], opening: 250_000);
    expect(BankStatement::query()->latest('imported_at')->firstOrFail()->imported_at->equalTo($done->completed_at))->toBeTrue();
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyIn, 120, on: '2026-11-30');
    reconMatch($interest, $adjustment->id, 120);

    expect(app(MatchReads::class)->inDoubt($done))->toBeTrue()
        ->and(reconCloseCheck()->passed)->toBeFalse();
});

it('a late line on a statement ending after the day, matched, keeps the month from passing the close until a statement ending on the day settles it (re-review I-A)', function (): void {
    reconNovember();
    $done = reconComplete();
    expect(reconCloseCheck()->passed)->toBeTrue();

    // The bank credits interest of Nu. 120 dated 30 Nov after November's export; it comes on December's statement,
    // which starts on 28 Nov and ends on 31 Dec.
    reconLater();
    [, [$interest]] = BankMatches::statement('2026-11-28', '2026-12-31', 250_120, [[120, 0, '2026-11-30']], opening: 250_000);
    expect(app(MatchReads::class)->inDoubt($done))->toBeTrue();

    // The accountant enters it as of 30 Nov and matches it: the live figures as of 30 Nov no longer balance (the
    // November statement's closing balance does not hold it), so the day stays in doubt and the close does not pass.
    reconLater();
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyIn, 120, on: '2026-11-30');
    reconMatch($interest, $adjustment->id, 120);
    expect(app(MatchReads::class)->inDoubt($done))->toBeTrue()
        ->and(reconCloseCheck()->passed)->toBeFalse();

    // Completing again shows the true difference.
    reconLater();
    expect(refusedWith(fn () => reconComplete()))->toBe('form|banking.reconcile.difference');

    // The way out: a statement that really ends on 30 Nov, with the interest in its closing balance.
    reconLater();
    BankMatches::statement('2026-11-28', '2026-11-30', 250_120, [], opening: 250_000);
    reconLater();
    $again = reconComplete();
    expect(app(MatchReads::class)->inDoubt($again))->toBeFalse()
        ->and(reconCloseCheck()->passed)->toBeTrue();
});
