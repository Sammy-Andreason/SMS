<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\RecordBankAdjustment;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Actions\SetLineAside;
use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Livewire\Adjustments\Form as AdjustmentForm;
use App\Modules\Banking\Livewire\Reconcile\Account;
use App\Modules\Banking\Livewire\Reconcile\Index;
use App\Modules\Banking\Livewire\Transfers\Form as TransferForm;
use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Support\BankLineLinks;
use App\Modules\Banking\Support\MatchFromForm;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Payables\Actions\PayBills;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\Payables\Livewire\Payments\Pay;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\PayMethod;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\BankLineSave;
use App\Platform\Ui\NextPageDocument;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\Bills;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\MoneyLinesSpy;
use Tests\Support\ScreenPermissions;

/*
 * The Reconcile screen (design 3.10, 7.2; plan F3b, M3, M4): for a bank and a date range, the statement lines on the
 * left (matched, proposed, unmatched) and the books' uncleared lines on the right (and the voided entries, apart, for a
 * bounced cheque); the accountant confirms or turns down a proposal, matches lines by hand, runs the matcher, voids a
 * match with a reason, and creates a missing entry from a statement line: a bank charge or interest, or a transfer, in
 * Banking's own forms (matched after their Save), or Record payment and Pay bills in their modules (bankLineLinks).
 * Whoever sees the books sees the screen; only banking.reconcile matches.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
    Queue::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('offers record payment for money in and pay bills for money out, only to someone who may', function (): void {
    ['school' => $school, 'accountant' => $accountant] = FeePayments::school();
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();
    $bank = LedgerChart::account('1100')->id;
    $line = ['amount' => '4500.00', 'date' => '2026-11-13', 'reference' => 'FT 7001', 'account' => $bank];
    $query = '?amount=4500.00&date=2026-11-13&reference=FT%207001&account='.$bank;

    expect(app(BankLineLinks::class)->for('in', $line))->toBe([['url' => route('fees.payments.record', ['school' => $school]).$query, 'label' => __('fees.bank_line.record_payment')]])
        ->and(app(BankLineLinks::class)->for('out', $line))->toBe([['url' => route('payables.pay', ['school' => $school]).$query, 'label' => __('payables.bank_line.pay_bills')]]);

    // The principal and support may record neither.
    foreach ([Role::Principal, Role::Support] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(app(BankLineLinks::class)->for('in', $line))->toBe([])
            ->and(app(BankLineLinks::class)->for('out', $line))->toBe([]);
    }

    // Payables off: no Pay bills.
    ActsInSchool::signedIn($school, ActsInSchool::setupAdmin($school));
    app(SwitchModule::class)->handle('payables', false);
    ActsInSchool::signedIn($school, $accountant);
    expect(app(BankLineLinks::class)->for('out', $line))->toBe([]);
});

/**
 * A school with Pema's fees, Payables and Banking on, the accountant signed in.
 *
 * @return array{school: School, accountant: User, pema: string}
 */
function reconcileSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeePayments::school();
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();

    return ['school' => $school, 'accountant' => $accountant, 'pema' => $pema->student_id];
}

/** A fee receipt for Pema of Nu. $ngultrum into the bank on $on, by mBoB with $ref. */
function reconcileReceipt(string $pema, int $ngultrum, string $on, string $ref): FeePayment
{
    return FeePayments::record([[$pema, $ngultrum]], on: $on, ref: $ref);
}

/** The id of the bank's journal line of fee payment $payment. */
function reconcileEntry(FeePayment $payment): string
{
    return BankMatches::ledgerLine($payment->id)->id;
}

/**
 * The Reconcile screen of the bank 1100 for November 2026.
 *
 * @return Testable<Component>
 */
function reconcileScreen(): Testable
{
    return Livewire::withQueryParams(['from' => '2026-11-01', 'to' => '2026-11-20'])->test(Account::class, ['account' => BankStatements::bank()]);
}

/**
 * @param  Testable<covariant Component>  $screen
 * @return list<string> the ids of the rows of $section of the screen's statement lines
 */
function reconcileSection(Testable $screen, string $section): array
{
    $sections = $screen->viewData('sections');

    return array_values(array_filter(reconcileColumn(is_array($sections) ? $sections[$section] ?? [] : []), is_string(...)));
}

/**
 * @param  Testable<covariant Component>  $screen
 * @return list<mixed> $column of each row of the screen's $key (`entries`, `voided`)
 */
function reconcileRows(Testable $screen, string $key, string $column = 'id'): array
{
    return reconcileColumn($screen->viewData($key), $column);
}

/** @return list<mixed> $column of each row of $rows */
function reconcileColumn(mixed $rows, string $column = 'id'): array
{
    $values = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $values[] = is_array($row) ? $row[$column] ?? null : null;
    }

    return $values;
}

it('shows matched, proposed, unmatched and uncleared lines for the account', function (): void {
    ['school' => $school, 'pema' => $pema] = reconcileSchool();
    $matched = reconcileReceipt($pema, 14_000, '2026-11-10', 'MB-1001');
    $proposed = reconcileReceipt($pema, 2_500, '2026-11-12', 'MB-2002');
    $uncleared = reconcileReceipt($pema, 900, '2026-11-15', 'MB-3003');
    $byRef = BankMatches::line(14_000, date: '2026-11-10', reference: 'mb 1001');
    $byAmount = BankMatches::line(2_500, date: '2026-11-13');
    $charge = BankMatches::line(0, 150, '2026-11-14', description: 'Service charge');
    BankMatches::line(700, date: '2026-10-02'); // before the range
    app(RunMatcher::class)->handle(BankStatements::bank());

    $screen = reconcileScreen()->assertOk();
    expect(reconcileSection($screen, 'matched'))->toBe([$byRef->id])
        ->and(reconcileSection($screen, 'proposed'))->toBe([$byAmount->id])
        ->and(reconcileSection($screen, 'unmatched'))->toBe([$charge->id])
        ->and(reconcileSection($screen, 'stale'))->toBe([])
        // The books' side: what is not cleared; the proposed receipt is not cleared until it is confirmed.
        ->and(reconcileRows($screen, 'entries'))->toBe([reconcileEntry($proposed), reconcileEntry($uncleared)]);
    $screen->assertSee(BankMatches::ledgerLine($matched->id)->journalNo)
        ->assertSee(BankMatches::ledgerLine($uncleared->id)->journalNo)
        ->assertSee(__('banking.reconcile.confirm'))
        ->assertSee(__('banking.reconcile.not_this'))
        ->assertSee(__('banking.reconcile.match_now'))
        ->assertSee('Nu. 900.00')
        // The receipt's own page, through its source link.
        ->assertSeeHtml(route('fees.payments.receipt', ['school' => $school, 'payment' => $uncleared->id]))
        // Create the missing entry on the unmatched charge: Banking's own forms, and Pay bills for money out.
        ->assertSeeHtml(e(route('banking.adjustments.create', ['school' => $school, 'line' => $charge->id])))
        ->assertSeeHtml(e(route('banking.transfers.create', ['school' => $school, 'line' => $charge->id])))
        ->assertSee(__('payables.bank_line.pay_bills'))
        ->assertDontSee(__('fees.bank_line.record_payment'))
        ->assertDontSee('Nu. 700.00');

    // The list of banks: one line unmatched, one proposal waiting, none stale, never reconciled.
    $index = Livewire::test(Index::class)->assertOk()->assertSee(BankStatements::bank()->bank_name)->assertSee(__('banking.reconcile.never'));
    expect(reconcileRows($index, 'rows', 'unmatched'))->toBe([2])
        ->and(reconcileRows($index, 'rows', 'proposed'))->toBe([1])
        ->and(reconcileRows($index, 'rows', 'stale'))->toBe([0]);
});

it('confirms a proposal and rejects another', function (): void {
    ['accountant' => $accountant, 'pema' => $pema] = reconcileSchool();
    $first = reconcileReceipt($pema, 2_500, '2026-11-12', 'MB-2002');
    $second = reconcileReceipt($pema, 1_200, '2026-11-12', 'MB-2003');
    $lineA = BankMatches::line(2_500, date: '2026-11-13');
    $lineB = BankMatches::line(1_200, date: '2026-11-14');

    // Match now runs the matcher: two proposals.
    $screen = reconcileScreen()->call('matchNow')->assertSee(__('banking.reconcile.matched_now', ['confirmed' => 0, 'proposed' => 2]));
    $screen->assertHasNoErrors();
    expect(reconcileSection($screen, 'proposed'))->toBe([$lineA->id, $lineB->id]);
    $a = BankMatch::query()->where('bank_statement_line_id', $lineA->id)->sole();
    $b = BankMatch::query()->where('bank_statement_line_id', $lineB->id)->sole();

    $screen->call('confirm', $a->id)->assertHasNoErrors();
    expect($a->refresh()->status)->toBe(MatchStatus::Confirmed)
        ->and($a->confirmed_by_user_id)->toBe($accountant->id);

    // Not this asks a reason.
    $screen->call('askVoidOf', $b->id)->assertSet('asking', 'void')->call('void')->assertHasErrors(['reason']);
    expect($b->refresh()->voided_at)->toBeNull();
    $screen->set('reason', 'Not the same deposit')->call('void')->assertSet('asking', '')->assertHasNoErrors();
    expect($b->refresh()->voided_at)->not->toBeNull()
        ->and($b->void_reason)->toBe('Not the same deposit');

    expect(reconcileSection($screen, 'matched'))->toBe([$lineA->id])
        ->and(reconcileSection($screen, 'unmatched'))->toBe([$lineB->id])
        ->and(reconcileRows($screen, 'entries'))->toBe([reconcileEntry($second)])
        ->and(reconcileEntry($first))->not->toBe(reconcileEntry($second));
});

it('matches one deposit to three receipts by hand', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $receipts = [
        reconcileReceipt($pema, 5_000, '2026-11-02', 'MB-1'),
        reconcileReceipt($pema, 4_000, '2026-11-03', 'MB-2'),
        reconcileReceipt($pema, 3_000, '2026-11-04', 'MB-3'),
    ];
    $deposit = BankMatches::line(12_000, date: '2026-11-16', description: 'Cash deposit');
    $entries = array_map(reconcileEntry(...), $receipts);

    $screen = reconcileScreen()->set("statementPicks.{$deposit->id}", true);
    foreach ($entries as $entry) {
        $screen->set("entryPicks.{$entry}", true);
    }
    expect($screen->viewData('picked'))->toMatchArray(['statement' => 'Nu. 12,000.00', 'entries' => 'Nu. 12,000.00', 'agree' => true]);
    $screen->call('match')->assertSet('statementPicks', [])->assertSet('entryPicks', [])->assertHasNoErrors();

    $made = BankMatch::query()->where('bank_statement_line_id', $deposit->id)->orderBy('amount')->get();
    expect($made->map(fn (BankMatch $match): string => $match->amount->formatPlain())->all())->toBe(['3000.00', '4000.00', '5000.00'])
        ->and($made->every(fn (BankMatch $match): bool => $match->method === MatchMethod::Manual && $match->status === MatchStatus::Confirmed))->toBeTrue()
        ->and(reconcileSection($screen, 'matched'))->toBe([$deposit->id])
        ->and($screen->viewData('entries'))->toBe([]);
});

it('match is refused when the picked totals differ', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $five = reconcileEntry(reconcileReceipt($pema, 5_000, '2026-11-02', 'MB-1'));
    $four = reconcileEntry(reconcileReceipt($pema, 4_000, '2026-11-03', 'MB-2'));
    $deposit = BankMatches::line(12_000, date: '2026-11-16');

    $screen = reconcileScreen()->set("statementPicks.{$deposit->id}", true)->set("entryPicks.{$five}", true)->set("entryPicks.{$four}", true);
    expect($screen->viewData('picked'))->toMatchArray(['difference' => 'Nu. 3,000.00', 'agree' => false]);
    $screen->call('match')->assertHasErrors(['formError' => __('banking.reconcile.totals_differ')]);
    expect(BankMatch::query()->count())->toBe(0);

    // A part amount is for one entry only.
    $screen->set('part', '5000')->call('match')->assertHasErrors(['part' => __('banking.reconcile.part_one_entry')]);
    expect(BankMatch::query()->count())->toBe(0);

    // One entry and a part typed: that much of the line is matched, the rest stays unmatched.
    $screen->set("entryPicks.{$four}", false)->call('match')->assertHasNoErrors();
    expect(BankMatch::query()->sole()->amount->formatPlain())->toBe('5000.00')
        ->and(reconcileSection($screen, 'unmatched'))->toBe([$deposit->id]);
    $screen->assertSee('Nu. 7,000.00');

    // Two statement lines at once: Match stays disabled with a short note (live test M3), and is refused if sent anyway.
    $other = BankMatches::line(4_000, date: '2026-11-17');
    $two = reconcileScreen()->set("statementPicks.{$deposit->id}", true)->set("statementPicks.{$other->id}", true)->set("entryPicks.{$four}", true);
    $two->assertViewHas('picked', fn (array $picked): bool => $picked['several'] && ! $picked['agree'])
        ->assertSee(__('banking.reconcile.one_line_note'))
        ->assertSeeHtml('x-ref="match" wire:click="match" disabled');
    $two->call('pickTotals')->assertReturned(fn (array $totals): bool => $totals['several'] === true && $totals['agree'] === false);
    $two->call('match')->assertHasErrors(['formError' => __('banking.reconcile.one_line')]);
    expect(BankMatch::query()->count())->toBe(1);
});

it('a fee payment or a bill payment recorded from a line is matched to it and the Reconcile screen opens again (live test M4)', function (): void {
    ['school' => $school, 'pema' => $pema] = reconcileSchool();
    $bank = BankStatements::bank();
    $deposit = BankMatches::line(3_000, date: '2026-11-13', reference: 'MB 5150');

    // The Reconcile screen's link carries the line itself, not only its figures.
    $in = app(BankLineLinks::class)->for('in', ['line' => $deposit->id, 'amount' => '3000.00', 'date' => '2026-11-13', 'reference' => 'MB 5150', 'account' => $bank->ledger_account_id]);
    expect($in[0]['url'] ?? '')->toContain('line='.$deposit->id);

    $saved = Livewire::withQueryParams(['line' => $deposit->id, 'amount' => '3000.00', 'date' => '2026-11-13', 'reference' => 'MB 5150', 'account' => $bank->ledger_account_id])
        ->test(Record::class)->call('choose', $pema)->call('save');
    $saved->assertHasNoErrors();
    $saved->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    $payment = FeePayment::query()->sole();
    $match = BankMatch::query()->sole();
    expect($match->bank_statement_line_id)->toBe($deposit->id)
        ->and($match->journal_line_id)->toBe(BankMatches::ledgerLine($payment->id)->id)
        ->and($match->status)->toBe(MatchStatus::Confirmed)
        ->and(session('status'))->toBe(__('banking.reconcile.created_matched', ['amount' => 'Nu. 3,000.00']));

    // Money out: Pay bills from a line, for less than the line: matched for what it pays, the rest said to be left.
    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 4_500, 'INV-1');
    $out = BankMatches::line(0, 5_000, '2026-11-14', reference: 'FT 7001');
    $saved = Livewire::withQueryParams(['line' => $out->id, 'amount' => '5000.00', 'date' => '2026-11-14', 'reference' => 'FT 7001', 'account' => $bank->ledger_account_id])
        ->test(Pay::class)->set('supplier', $druk->id)->set("bills.{$bill->id}.pay", true)->call('save');
    $saved->assertHasNoErrors();
    $saved->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    expect(BankMatch::query()->where('bank_statement_line_id', $out->id)->sole()->amount->formatPlain())->toBe('4500.00')
        ->and(session('status'))->toBe(__('banking.reconcile.created_matched_part', ['amount' => 'Nu. 4,500.00', 'left' => 'Nu. 500.00']));

    // A line given that is matched already: no second save from it (live re-test N9), nothing paid.
    $again = Bills::submitted($druk, 300, 'INV-2');
    $saved = Livewire::withQueryParams(['line' => $deposit->id])->test(Pay::class)->assertSee(__('ui.bank_line.done'))->set('supplier', $druk->id)->set("bills.{$again->id}.pay", true)
        ->set('account', $bank->ledger_account_id)->set('reference', 'FT 7002')->call('save');
    $saved->assertNoRedirect();
    expect(BillPayment::query()->count())->toBe(1);
});

it('a bank charge found on the statement is created and matched from the line', function (): void {
    ['school' => $school] = reconcileSchool();
    $bank = BankStatements::bank();
    $charge = BankMatches::line(0, 150, '2026-11-14', description: 'Service charge');

    $form = Livewire::withQueryParams(['line' => $charge->id])->test(AdjustmentForm::class)
        ->assertSet('bank', $bank->ledger_account_id)
        ->assertSet('amount', '150.00')
        ->assertSet('date', '2026-11-14')
        ->assertSet('direction', 'money_out')
        ->assertSet('description', 'Service charge');
    expect(BankAdjustment::query()->count())->toBe(0);

    $form->call('save')->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    $form->assertHasNoErrors();
    $adjustment = BankAdjustment::query()->sole();
    $match = BankMatch::query()->sole();
    expect($match->bank_statement_line_id)->toBe($charge->id)
        ->and($match->journal_line_id)->toBe(BankMatches::ledgerLine($adjustment->id)->id)
        ->and($match->amount->formatPlain())->toBe('150.00')
        ->and($match->method)->toBe(MatchMethod::Manual)
        ->and($match->status)->toBe(MatchStatus::Confirmed)
        ->and(session('status'))->toBe(__('banking.reconcile.created_matched', ['amount' => 'Nu. 150.00']));

    // Cash banked, found on the statement: a transfer into the bank, the clerk choosing where it came from.
    $deposit = BankMatches::line(3_000, date: '2026-11-15', reference: 'DEP-9', description: 'Cash deposit');
    Banking::cashIn(Money::ngultrum(3_000), CarbonImmutable::parse('2026-11-15'));
    Livewire::withQueryParams(['line' => $deposit->id])->test(TransferForm::class)
        ->assertSet('to', $bank->ledger_account_id)->assertSet('from', '')
        ->assertSet('amount', '3000.00')->assertSet('date', '2026-11-15')->assertSet('reference', 'DEP-9')
        ->set('from', LedgerChart::account('1010')->id)
        ->call('save')->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    $transfer = MoneyTransfer::query()->sole();
    expect(BankMatch::query()->where('bank_statement_line_id', $deposit->id)->sole()->journal_line_id)->toBe(BankMatches::ledgerLine($transfer->id)->id);
});

it('a form opened from a line that is matched already takes nothing from it, and one that is no line is a plain form', function (): void {
    reconcileSchool();
    $line = BankMatches::line(0, 150, '2026-11-14', description: 'Service charge');
    Livewire::withQueryParams(['line' => $line->id])->test(AdjustmentForm::class)->call('save')->assertHasNoErrors();
    expect(BankMatch::query()->count())->toBe(1);

    // The line is matched now: the next form opened from it takes nothing from it and says so (live re-test N9).
    Livewire::withQueryParams(['line' => $line->id])->test(AdjustmentForm::class)
        ->assertSet('line', '')->assertSet('amount', '')->assertSet('date', '2026-11-20')->assertSee(__('ui.bank_line.done'));
    Livewire::withQueryParams(['line' => 'not an id'])->test(TransferForm::class)->assertSet('line', '')->assertSet('amount', '');
});

it('a bounced cheque is matched on the screen to the voided receipt and its reversal', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $payment = FeePayments::record([[$pema, 14_000]], on: '2026-11-12', method: PaymentMethod::Cheque, ref: 'CHQ 552211');
    $deposit = BankMatches::line(14_000, date: '2026-11-13', reference: 'CHQ-552211');
    $bounce = BankMatches::line(0, 14_000, date: '2026-11-18', reference: 'RETURNED CHQ');
    reconcileScreen()->call('matchNow');
    app(VoidPayment::class)->handle($payment, 'The cheque bounced');
    $reversal = BankMatches::ledgerLine($payment->id, 'voided')->id;

    // The deposit's match now points to a voided entry; the voided receipt and its reversal are listed apart.
    $screen = reconcileScreen()->assertSee(__('banking.reconcile.voided_entries'));
    expect(reconcileSection($screen, 'stale'))->toBe([$deposit->id])
        ->and(reconcileSection($screen, 'unmatched'))->toBe([$bounce->id])
        ->and($screen->viewData('entries'))->toBe([])
        ->and(reconcileRows($screen, 'voided'))->toBe([BankMatches::ledgerLine($payment->id)->id, $reversal])
        ->and(reconcileRows($screen, 'voided', 'pickable'))->toBe([false, true]);

    // The bounce to the reversal: both clear, nothing stale, nothing left.
    $screen->set("statementPicks.{$bounce->id}", true)->set("entryPicks.{$reversal}", true)->call('match')->assertHasNoErrors();
    expect(reconcileSection($screen, 'matched'))->toBe([$deposit->id, $bounce->id])
        ->and(reconcileSection($screen, 'stale'))->toBe([])
        ->and($screen->viewData('voided'))->toBe([]);
});

it('support can see the screen but not match', function (): void {
    ['school' => $school, 'pema' => $pema] = reconcileSchool();
    $entry = reconcileEntry(reconcileReceipt($pema, 2_500, '2026-11-12', 'MB-2002'));
    $line = BankMatches::line(2_500, date: '2026-11-13');
    app(RunMatcher::class)->handle(BankStatements::bank());
    $proposal = BankMatch::query()->sole();
    $other = BankMatches::line(800, date: '2026-11-14');
    $events = AuditEvent::query()->where('action', 'like', 'banking.%')->count();

    $support = ActsInSchool::asSupport($school);
    $bank = BankStatements::bank();
    http()->actingAs($support)->get(route('banking.reconcile.index', ['school' => $school]))->assertOk();
    http()->actingAs($support)->get(route('banking.reconcile', ['school' => $school, 'account' => $bank]))->assertOk();
    ActsInSchool::asSupport($school, $support);

    $screen = reconcileScreen()->assertOk()
        ->assertSee($bank->bank_name)
        ->assertDontSee(__('banking.reconcile.match_now'))
        ->assertDontSee(__('banking.reconcile.confirm'))
        ->assertDontSee(__('banking.reconcile.not_this'))
        ->assertDontSee(__('banking.reconcile.create_charge'))
        ->assertDontSeeHtml('wire:model="statementPicks');
    expect(reconcileSection($screen, 'proposed'))->toBe([$line->id]);

    $screen->call('confirm', $proposal->id)->assertForbidden();
    reconcileScreen()->call('askVoidOf', $proposal->id)->assertForbidden();
    reconcileScreen()->call('matchNow')->assertForbidden();
    reconcileScreen()->set("statementPicks.{$other->id}", true)->set("entryPicks.{$entry}", true)->set('part', '800')->call('match')->assertForbidden();

    expect($proposal->refresh()->status)->toBe(MatchStatus::Proposed)
        ->and($proposal->voided_at)->toBeNull()
        ->and(BankMatch::query()->count())->toBe(1)
        // Support's visit is audited as such; nothing of Banking's is.
        ->and(AuditEvent::query()->where('action', 'like', 'banking.%')->count())->toBe($events)
        ->and(BankStatementLine::query()->count())->toBe(2);
});

it('offers the statement end dates for the last day, the latest by default, not today (review minor 8)', function (): void {
    reconcileSchool();
    BankMatches::statement('2026-10-01', '2026-10-31', 0);
    BankMatches::statement('2026-11-01', '2026-11-15', 0);

    // With no range asked for: to the latest statement's end, from the start of the month before it.
    $screen = Livewire::test(Account::class, ['account' => BankStatements::bank()])
        ->assertSet('to', '2026-11-15')
        ->assertSet('from', '2026-10-01')
        ->assertDontSee(__('banking.reconcile.no_statement_on', ['day' => '20 Nov 2026']));
    // Today is offered too, so entries after the last statement can still be listed and matched.
    expect($screen->viewData('ends'))->toBe(['2026-11-20' => '20 Nov 2026', '2026-11-15' => '15 Nov 2026', '2026-10-31' => '31 Oct 2026']);

    // A day asked for that is neither stays offered, so the page shows what was asked.
    expect(Livewire::withQueryParams(['from' => '2026-11-01', 'to' => '2026-11-18'])->test(Account::class, ['account' => BankStatements::bank()])->viewData('ends'))
        ->toBe(['2026-11-20' => '20 Nov 2026', '2026-11-18' => '18 Nov 2026', '2026-11-15' => '15 Nov 2026', '2026-10-31' => '31 Oct 2026']);
});

it('falls back to today for the last day when the bank has no statement', function (): void {
    reconcileSchool();

    Livewire::test(Account::class, ['account' => BankStatements::bank()])
        ->assertSet('to', '2026-11-20')
        ->assertSet('from', '2026-10-01')
        ->assertViewHas('ends', []);
});

it('a pick asks only for the picked totals: the books are not walked and nothing renders (wave C item 1)', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $entry = reconcileEntry(reconcileReceipt($pema, 5_000, '2026-11-02', 'MB-1'));
    $deposit = BankMatches::line(5_000, date: '2026-11-16');
    $screen = reconcileScreen()
        ->assertSeeHtml('wire:model="statementPicks.'.$deposit->id.'"')
        ->assertSeeHtml('wire:model="entryPicks.'.$entry.'"')
        ->assertDontSeeHtml('wire:model.live="statementPicks')
        ->assertDontSeeHtml('wire:model.live="entryPicks');

    $spy = MoneyLinesSpy::install();
    $screen->update(calls: [['method' => 'pickTotals', 'params' => [], 'path' => '']], updates: ["statementPicks.{$deposit->id}" => true, "entryPicks.{$entry}" => true])
        ->assertReturned(['statement' => 'Nu. 5,000.00', 'entries' => 'Nu. 5,000.00', 'difference' => 'Nu. 0.00', 'agree' => true, 'any' => true, 'several' => false]);
    // Only the picked entry is read back; the books are never walked.
    expect($spy->on)->toBe([])->and($spy->byIds)->toBe([1]);
});

it('reads the reconciliation on mount, on a change of dates and after a write, not on any other render (wave C item 1)', function (): void {
    reconcileSchool();
    [, [$line]] = BankMatches::statement('2026-11-01', '2026-11-20', 800, [[800, 0, '2026-11-14']]);
    $reads = function (Closure $run): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $run();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], '"bank_reconciliations"')));
    };

    $screen = null;
    expect($reads(function () use (&$screen): void {
        $screen = reconcileScreen();
    }))->toBeGreaterThan(0);
    assert($screen instanceof Testable);
    expect(data_get($screen->viewData('reconciliation'), 'figures'))->not->toBeNull()
        // Opening a dialog renders, but reads no reconciliation; the panel stays as it was.
        ->and($reads(fn () => $screen->call('askSetAside', $line->id)->assertSet('asking', 'set_aside')))->toBe(0)
        ->and(data_get($screen->viewData('reconciliation'), 'figures'))->not->toBeNull()
        ->and($reads(fn () => $screen->set('reason', 'Imported twice')->call('setAside')->assertHasNoErrors()))->toBeGreaterThan(0)
        ->and($reads(fn () => $screen->set('to', '2026-11-15')))->toBeGreaterThan(0)
        ->and(data_get($screen->viewData('reconciliation'), 'figures'))->toBeNull();
});

it('a change of dates drops the picks and the part amount (F3b review M6)', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $entry = reconcileEntry(reconcileReceipt($pema, 5_000, '2026-11-02', 'MB-1'));
    $deposit = BankMatches::line(5_000, date: '2026-11-16');

    $screen = reconcileScreen()->set("statementPicks.{$deposit->id}", true)->set("entryPicks.{$entry}", true)->set('part', '100');
    $screen->set('from', '2026-11-10')->assertSet('statementPicks', [])->assertSet('entryPicks', [])->assertSet('part', '');
    $screen->set("statementPicks.{$deposit->id}", true)->set('to', '2026-11-18')->assertSet('statementPicks', []);
});

it('every role that sees the screen but may not reconcile is refused each write (F3b review M1)', function (): void {
    ['school' => $school, 'pema' => $pema] = reconcileSchool();
    $entry = reconcileEntry(reconcileReceipt($pema, 2_500, '2026-11-12', 'MB-2002'));
    $line = BankMatches::line(2_500, date: '2026-11-13');
    app(RunMatcher::class)->handle(BankStatements::bank());
    $proposal = BankMatch::query()->sole();
    $other = BankMatches::line(800, date: '2026-11-14');
    $roles = ScreenPermissions::rolesWithout('banking.reconcile', 'banking.report.view');
    expect($roles)->not->toBe([]);

    foreach ($roles as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        reconcileScreen()->assertOk()->assertDontSee(__('banking.reconcile.match_now'))->assertDontSeeHtml('wire:model="statementPicks');
        reconcileScreen()->call('confirm', $proposal->id)->assertForbidden();
        reconcileScreen()->call('askVoidOf', $proposal->id)->assertForbidden();
        reconcileScreen()->call('matchNow')->assertForbidden();
        reconcileScreen()->call('askSetAside', $other->id)->assertForbidden();
        reconcileScreen()->call('complete')->assertForbidden();
        reconcileScreen()->set("statementPicks.{$other->id}", true)->set("entryPicks.{$entry}", true)->set('part', '800')->call('match')->assertForbidden();
    }

    expect($proposal->refresh()->status)->toBe(MatchStatus::Proposed)
        ->and($proposal->voided_at)->toBeNull()
        ->and(BankMatch::query()->count())->toBe(1)
        ->and($line->id)->not->toBe($other->id);
});

it('folds away voided entries with nothing matched to their pair, and says a stale match waits for its pair (F3b review M4, M7)', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $payment = FeePayments::record([[$pema, 14_000]], on: '2026-11-12', method: PaymentMethod::Cheque, ref: 'CHQ 552211');
    $deposit = BankMatches::line(14_000, date: '2026-11-13', reference: 'CHQ-552211');
    reconcileScreen()->call('matchNow');
    app(VoidPayment::class)->handle($payment, 'The cheque bounced');
    $mistake = reconcileReceipt($pema, 900, '2026-11-15', 'MB-9');
    app(VoidPayment::class)->handle($mistake, 'Entered twice');

    $screen = reconcileScreen();
    $inPlay = array_combine(array_map(fn (mixed $id): string => is_string($id) ? $id : '', reconcileRows($screen, 'voided')), reconcileRows($screen, 'voided', 'inPlay'));
    expect($inPlay)->toEqual([
        BankMatches::ledgerLine($payment->id)->id => true,
        BankMatches::ledgerLine($mistake->id)->id => false,
        BankMatches::ledgerLine($payment->id, 'voided')->id => true,
        BankMatches::ledgerLine($mistake->id, 'voided')->id => false,
    ]);
    $screen->assertSeeHtml('<details>')->assertSee(trans_choice('banking.reconcile.voided_others', 2, ['count' => 2]));

    // The deposit's match is stale, and the bounce is still to be matched to the reversal: it waits for its pair.
    expect(reconcileSection($screen, 'stale'))->toBe([$deposit->id])
        ->and(data_get($screen->viewData('sections'), 'stale.0.matches.0.waiting'))->toBeTrue();
    $screen->assertSee(__('banking.reconcile.waiting_pair'));
});

it('a fee payment raised above its line is matched for the line and says how much of it is not matched yet (review minor 2)', function (): void {
    ['school' => $school, 'pema' => $pema] = reconcileSchool();
    $bank = BankStatements::bank();
    $deposit = BankMatches::line(3_000, date: '2026-11-13', reference: 'MB 5150');

    $saved = Livewire::withQueryParams(['line' => $deposit->id, 'amount' => '3000.00', 'date' => '2026-11-13', 'reference' => 'MB 5150', 'account' => $bank->ledger_account_id])
        ->test(Record::class)->call('choose', $pema)->set('amount', '3500.00')->call('save');
    $saved->assertHasNoErrors();
    $saved->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));

    expect(BankMatch::query()->sole()->amount->formatPlain())->toBe('3000.00')
        ->and(session('status'))->toBe(__('banking.reconcile.created_matched_entry_part', ['amount' => 'Nu. 3,500.00', 'matched' => 'Nu. 3,000.00', 'left' => 'Nu. 500.00']));
});

it('from a statement line the bank is the line\'s: shown, not offered for change, and another refused before anything is saved (live re-test N6)', function (): void {
    ['school' => $school, 'pema' => $pema] = reconcileSchool();
    $bank = BankStatements::bank();
    $other = app(AddBankAccount::class)->handle('BNB current');
    $deposit = BankMatches::line(3_000, date: '2026-11-13', reference: 'MB 5150');

    // The line's own bank is what counts, whatever bank the link carries.
    $form = Livewire::withQueryParams(['line' => $deposit->id, 'amount' => '3000.00', 'date' => '2026-11-13', 'reference' => 'MB 5150', 'account' => $other->id])
        ->test(Record::class);
    $form->assertSet('depositAccount', $bank->ledger_account_id)->assertSet('lineBank', $bank->ledger_account_id)
        ->assertViewHas('accountOptions', fn (array $options): bool => array_keys($options) === [$bank->ledger_account_id]);
    // Cash goes into no bank: it is not offered here.
    $form->assertViewHas('methodOptions', fn (array $options): bool => ! array_key_exists(PaymentMethod::Cash->value, $options));
    // A method that takes the bank keeps it.
    $form->set('method', PaymentMethod::BankTransfer->value)->assertSet('depositAccount', $bank->ledger_account_id);

    // Another bank sent by hand: refused on the account, nothing recorded, no receipt number used, nothing matched.
    $form->call('choose', $pema)->assertSee(__('ui.bank_line.from_line'))->set('depositAccount', $other->id)->call('save')
        ->assertHasErrors(['depositAccount' => __('fees.payment.line_bank_fixed')]);
    $form->assertNoRedirect();
    expect(FeePayment::query()->count())->toBe(0)->and(BankMatch::query()->count())->toBe(0);
    $form->set('depositAccount', $bank->ledger_account_id)->call('save')->assertHasNoErrors();
    $form->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    expect(FeePayment::query()->sole()->receipt_no)->toEndWith('000001')
        ->and(BankMatch::query()->count())->toBe(1);

    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 4_500, 'INV-1');
    $out = BankMatches::line(0, 4_500, '2026-11-14', reference: 'FT 7001');
    $pay = Livewire::withQueryParams(['line' => $out->id, 'amount' => '4500.00', 'date' => '2026-11-14', 'reference' => 'FT 7001', 'account' => $other->id])
        ->test(Pay::class);
    $pay->assertSet('account', $bank->ledger_account_id)->assertSet('lineBank', $bank->ledger_account_id)
        ->assertSee(__('ui.bank_line.from_line'))
        ->assertViewHas('accountOptions', fn (array $options): bool => array_keys($options) === [$bank->ledger_account_id])
        ->assertViewHas('methodOptions', fn (array $options): bool => ! array_key_exists('cash', $options));
    $pay->set('method', 'cheque')->assertSet('account', $bank->ledger_account_id);
    $pay->set('supplier', $druk->id)->set("bills.{$bill->id}.pay", true)->set('account', $other->id)->call('save')
        ->assertHasErrors(['account' => __('payables.payment.line_bank_fixed')]);
    $pay->assertNoRedirect();
    expect(BillPayment::query()->count())->toBe(0);
    $pay->set('account', $bank->ledger_account_id)->call('save')->assertHasNoErrors();
    $pay->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    expect(BillPayment::query()->sole()->voucher_no)->toEndWith('000001')
        ->and(BankMatch::query()->count())->toBe(2);
});

it('a link with no line it may still match leaves the bank free, as the form opened on its own (live re-test N6)', function (): void {
    reconcileSchool();
    $bank = BankStatements::bank();
    $other = app(AddBankAccount::class)->handle('BNB current');

    Livewire::withQueryParams(['amount' => '3000.00', 'account' => $bank->ledger_account_id])->test(Record::class)
        ->assertSet('lineBank', null)->assertSet('depositAccount', $bank->ledger_account_id)->set('depositAccount', $other->id)
        ->assertSet('depositAccount', $other->id)->assertDontSee(__('ui.bank_line.from_line'));
});

it('a payment from a line that ended on another bank says where it is, not to match it here by hand (live re-test N1)', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $other = app(AddBankAccount::class)->handle('BNB current');
    $deposit = BankMatches::line(3_000, date: '2026-11-13', reference: 'MB 5150');

    // Recorded into the other bank: the line's screen cannot match it, so the message names where it is.
    $payment = FeePayments::record([[$pema, 3_000]], on: '2026-11-13', account: $other->id, ref: 'MB 5150');
    $done = app(MatchFromForm::class)->match($deposit, PaymentRecorded::SOURCE_TYPE, $payment->id, $payment->entry_date, $payment->amount);
    expect($done->status)->toBe(__('banking.reconcile.created_on_other_bank', ['amount' => 'Nu. 3,000.00', 'bank' => 'BNB current']))
        ->and($done->status)->not->toContain('Match it here by hand')
        ->and($done->parameters)->toBe(['account' => BankStatements::bank()->id])
        ->and(BankMatch::query()->count())->toBe(0);

    // Recorded as cash: on no bank, and the message says only that it was not paid through this bank.
    $cash = FeePayments::record([[$pema, 3_000]], on: '2026-11-13', method: PaymentMethod::Cash, ref: null);
    expect(app(MatchFromForm::class)->match($deposit, PaymentRecorded::SOURCE_TYPE, $cash->id, $cash->entry_date, $cash->amount)->status)
        ->toBe(__('banking.reconcile.created_not_on_bank', ['amount' => 'Nu. 3,000.00']));
});

it('a form opened from a line whose amount is changed says how much of the line is still to match (F3b review M3)', function (): void {
    reconcileSchool();
    $charge = BankMatches::line(0, 150, '2026-11-14', description: 'Service charge');

    Livewire::withQueryParams(['line' => $charge->id])->test(AdjustmentForm::class)->set('amount', '100')->call('save')->assertHasNoErrors();

    expect(BankMatch::query()->sole()->amount->formatPlain())->toBe('100.00')
        ->and(session('status'))->toBe(__('banking.reconcile.created_matched_part', ['amount' => 'Nu. 100.00', 'left' => 'Nu. 50.00']));
});

it('a form saved again from a line whose proposal with its entry stands says the proposal waits (F3b review M3)', function (): void {
    reconcileSchool();
    $bank = BankStatements::bank();
    $charge = BankMatches::line(0, 150, '2026-11-14', description: 'Service charge');
    $form = Livewire::withQueryParams(['line' => $charge->id])->test(AdjustmentForm::class);

    // The same adjustment recorded already (a double submit), and the matcher proposed it to the line meanwhile.
    $adjustment = app(RecordBankAdjustment::class)->handle(is_string($form->get('formId')) ? $form->get('formId') : '', $bank->ledger_account_id, CarbonImmutable::parse('2026-11-14'),
        AdjustmentDirection::MoneyOut, null, Money::ngultrum(150), 'Service charge');
    BankMatches::raw($charge, BankMatches::ledgerLine($adjustment->id)->id, 150, ['method' => 'auto_amount', 'status' => 'proposed', 'confirmed_by_user_id' => null, 'confirmed_at' => null]);

    $form->call('save')->assertHasNoErrors();
    expect(BankMatch::query()->sole()->status)->toBe(MatchStatus::Proposed)
        ->and(session('status'))->toBe(__('banking.reconcile.created_proposed', ['amount' => 'Nu. 150.00']));
});

it('a form whose viewer may no longer match records the document and says it was not matched (F3b review M3)', function (): void {
    ['school' => $school] = reconcileSchool();
    $bank = BankStatements::bank();
    $charge = BankMatches::line(0, 150, '2026-11-14', description: 'Service charge');
    $form = Livewire::withQueryParams(['line' => $charge->id])->test(AdjustmentForm::class);

    // banking.reconcile taken away since the form opened: the match is refused, the adjustment is still recorded.
    app()->bind(MatchByHand::class, fn () => new class
    {
        public function handle(): never
        {
            throw new AuthorizationException;
        }
    });

    $form->call('save')->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    expect(BankAdjustment::query()->count())->toBe(1)
        ->and(BankMatch::query()->count())->toBe(0)
        ->and(session('status'))->toBe(__('banking.reconcile.created_not_matched', ['amount' => 'Nu. 150.00', 'reason' => __('banking.reconcile.may_not_match')]));
});

/** The kit form's submit button with the words $label, as the page has it. */
function reconcileSubmit(string $label): string
{
    return "wire:target=\"save\">\n            {$label}\n        </button>";
}

/** The refusal $run gives, as `field|key`; '' when it goes through. */
function reconcileRefusal(Closure $run): string
{
    try {
        $run();
    } catch (FieldError $e) {
        return $e->field.'|'.$e->messageKey;
    }

    return '';
}

it('a statement line matched or set aside already takes no second save from it: each Action refuses it under the line\'s lock, posting nothing and spending no number (live re-test N9)', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $bank = BankStatements::bank();
    $deposit = BankMatches::line(3_000, date: '2026-11-13', reference: 'MB 5150');

    // Saved from the line: the Action itself matches it before its transaction ends, with no step of the form after.
    $first = new BankLineSave($deposit->id);
    app(RecordPayment::class)->handle(FeePayments::input([[$pema, 3_000]], on: '2026-11-13', account: $bank->ledger_account_id, ref: 'MB 5150'), $first);
    expect($first->matched?->status)->toBe(__('banking.reconcile.created_matched', ['amount' => 'Nu. 3,000.00']))
        ->and(BankMatch::query()->sole()->bank_statement_line_id)->toBe($deposit->id);

    // A second save from it (another tab, or the browser's Back): refused, nothing recorded, posted or numbered.
    $journals = Journal::query()->count();
    expect(reconcileRefusal(fn () => app(RecordPayment::class)->handle(FeePayments::input([[$pema, 3_000]], on: '2026-11-13', account: $bank->ledger_account_id, ref: 'MB 5151'), new BankLineSave($deposit->id))))
        ->toBe('form|ui.bank_line.done')
        ->and(FeePayment::query()->count())->toBe(1)
        ->and(Journal::query()->count())->toBe($journals)
        ->and(BankMatch::query()->count())->toBe(1);
    expect(FeePayments::record([[$pema, 100]], on: '2026-11-13', ref: 'MB 5152')->receipt_no)->toEndWith('000002');

    // Pay bills: the same.
    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 4_500, 'INV-1');
    $out = BankMatches::line(0, 4_500, '2026-11-14', reference: 'FT 7001');
    $pay = fn (string $reference, BankLineSave $save): BillPayment => app(PayBills::class)->handle((string) Str::uuid7(), $druk->id, [$bill->id => Money::ngultrum(1_000)], PayMethod::BankTransfer,
        $bank->ledger_account_id, $reference, CarbonImmutable::parse('2026-11-14'), Money::zero(), false, $save);
    $paid = new BankLineSave($out->id);
    $pay('FT 7001', $paid);
    expect($paid->matched?->status)->toBe(__('banking.reconcile.created_matched_part', ['amount' => 'Nu. 1,000.00', 'left' => 'Nu. 3,500.00']));
    // Matched in part: what is left of it may still be recorded from it.
    $pay('FT 7002', new BankLineSave($out->id));
    $pay('FT 7003', new BankLineSave($out->id));
    $last = new BankLineSave($out->id);
    app(PayBills::class)->handle((string) Str::uuid7(), $druk->id, [$bill->id => Money::ngultrum(1_500)], PayMethod::BankTransfer,
        $bank->ledger_account_id, 'FT 7004', CarbonImmutable::parse('2026-11-14'), Money::zero(), false, $last);
    expect($last->matched?->status)->toBe(__('banking.reconcile.created_matched', ['amount' => 'Nu. 1,500.00']));
    $other = Bills::submitted($druk, 200, 'INV-2');
    $journals = Journal::query()->count();
    expect(reconcileRefusal(fn () => app(PayBills::class)->handle((string) Str::uuid7(), $druk->id, [$other->id => Money::ngultrum(200)], PayMethod::BankTransfer,
        $bank->ledger_account_id, 'FT 7005', CarbonImmutable::parse('2026-11-14'), Money::zero(), false, new BankLineSave($out->id))))->toBe('form|ui.bank_line.done')
        ->and(BillPayment::query()->count())->toBe(4)
        ->and(Journal::query()->count())->toBe($journals);
    expect(Bills::pay($druk, [$other->id => 200])->voucher_no)->toEndWith('000005');

    // A bank charge or interest from a line: the same, and from a line it records on that line's bank only.
    $charge = BankMatches::line(0, 150, '2026-11-14', description: 'Service charge');
    $adjust = fn (BankLineSave $save, ?string $on = null): BankAdjustment => app(RecordBankAdjustment::class)->handle((string) Str::uuid7(), $on ?? $bank->ledger_account_id,
        CarbonImmutable::parse('2026-11-14'), AdjustmentDirection::MoneyOut, null, Money::ngultrum(150), 'Service charge', false, $save);
    $otherBank = app(AddBankAccount::class)->handle('BNB current');
    expect(reconcileRefusal(fn () => $adjust(new BankLineSave($charge->id), $otherBank->id)))->toBe('bank_account|banking.adjustment.line_bank_fixed')
        ->and(BankAdjustment::query()->count())->toBe(0);
    $charged = new BankLineSave($charge->id);
    $adjust($charged);
    expect($charged->matched?->status)->toBe(__('banking.reconcile.created_matched', ['amount' => 'Nu. 150.00']));
    expect(reconcileRefusal(fn () => $adjust(new BankLineSave($charge->id))))->toBe('form|ui.bank_line.done')
        ->and(BankAdjustment::query()->count())->toBe(1);

    // A line set aside is refused the same way.
    $twin = BankMatches::line(800, date: '2026-11-15', description: 'Imported twice');
    app(SetLineAside::class)->handle($twin, 'Imported twice');
    expect(reconcileRefusal(fn () => app(RecordPayment::class)->handle(FeePayments::input([[$pema, 800]], on: '2026-11-15', account: $bank->ledger_account_id, ref: 'MB 5160'), new BankLineSave($twin->id))))
        ->toBe('form|ui.bank_line.done');

    // A line id the school does not have is no line: a plain save, never "already matched".
    $plain = new BankLineSave((string) Str::uuid7());
    app(RecordPayment::class)->handle(FeePayments::input([[$pema, 800]], on: '2026-11-15', account: $bank->ledger_account_id, ref: 'MB 5161'), $plain);
    expect($plain->matched)->toBeNull();
});

it('a form opened from a statement line matched already says so, links back to Reconcile, fills nothing from it and saves nothing (live re-test N9)', function (): void {
    ['school' => $school, 'pema' => $pema] = reconcileSchool();
    $bank = BankStatements::bank();
    $reconcile = route('banking.reconcile', ['school' => $school, 'account' => $bank]);
    $deposit = BankMatches::line(3_000, date: '2026-11-13', reference: 'MB 5150');
    $query = ['line' => $deposit->id, 'amount' => '3000.00', 'date' => '2026-11-13', 'reference' => 'MB 5150', 'account' => $bank->ledger_account_id];
    Livewire::withQueryParams($query)->test(Record::class)->call('choose', $pema)->call('save')->assertRedirect($reconcile);

    // The browser's Back: the same link again.
    $again = Livewire::withQueryParams($query)->test(Record::class);
    $again->assertSee(__('ui.bank_line.done'))->assertSeeHtml('href="'.e($reconcile).'"')->assertSee(__('ui.bank_line.back'))
        ->assertSet('amount', '')->assertSet('bankRef', '')
        ->call('choose', $pema)->assertDontSee(__('fees.payments.record.allocation'));
    $again->call('save');
    expect(FeePayment::query()->count())->toBe(1);

    // Opened while the line was open, saved after another tab matched it: refused, and the form says why.
    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 4_500, 'INV-1');
    $out = BankMatches::line(0, 4_500, '2026-11-14', reference: 'FT 7001');
    $outQuery = ['line' => $out->id, 'amount' => '4500.00', 'date' => '2026-11-14', 'reference' => 'FT 7001', 'account' => $bank->ledger_account_id];
    $late = Livewire::withQueryParams($outQuery)->test(Pay::class)->set('supplier', $druk->id)->set("bills.{$bill->id}.pay", true);
    Livewire::withQueryParams($outQuery)->test(Pay::class)->set('supplier', $druk->id)->set("bills.{$bill->id}.pay", true)->call('save')->assertRedirect($reconcile);
    $late->call('save')->assertNoRedirect();
    $late->assertSee(__('ui.bank_line.done'))->assertSeeHtml('href="'.e($reconcile).'"');
    expect(BillPayment::query()->count())->toBe(1);
    Livewire::withQueryParams($outQuery)->test(Pay::class)->assertSee(__('ui.bank_line.done'))->assertSet('paidOn', '2026-11-20')->assertSet('reference', '');

    // Banking's bank charge or interest: the same.
    $charge = BankMatches::line(0, 150, '2026-11-14', description: 'Service charge');
    Livewire::withQueryParams(['line' => $charge->id])->test(AdjustmentForm::class)->call('save')->assertRedirect($reconcile);
    $form = Livewire::withQueryParams(['line' => $charge->id])->test(AdjustmentForm::class)
        ->assertSee(__('ui.bank_line.done'))->assertSeeHtml('href="'.e($reconcile).'"')->assertSet('amount', '');
    $form->call('save');
    expect(BankAdjustment::query()->count())->toBe(1);
});

it('from a statement line the form saves without printing, and Reconcile offers Print voucher or Print receipt as a link the click opens (live re-test N7)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = reconcileSchool();
    $bank = BankStatements::bank();

    $druk = Bills::supplier();
    $bill = Bills::submitted($druk, 4_500, 'INV-1');
    $out = BankMatches::line(0, 4_500, '2026-11-14', reference: 'FT 7001');
    $pay = Livewire::withQueryParams(['line' => $out->id, 'amount' => '4500.00', 'date' => '2026-11-14', 'reference' => 'FT 7001', 'account' => $bank->ledger_account_id])
        ->test(Pay::class)->assertSeeHtml(reconcileSubmit(__('ui.form.save')));
    $pay->set('supplier', $druk->id)->set("bills.{$bill->id}.pay", true)->call('save');
    $pay->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    $payment = BillPayment::query()->sole();
    $document = NextPageDocument::current();
    $url = $document['url'] ?? '';
    parse_str((string) parse_url($url, PHP_URL_QUERY), $signed);
    // The signed link lasts while the Reconcile screen is likely to stay open.
    expect($url)->toContain('/files/')->toContain('inline=1')
        ->and((int) ($signed['expires'] ?? 0))->toBeGreaterThanOrEqual(now()->addMinutes(60)->getTimestamp())
        ->and($document['label'] ?? null)->toBe(__('payables.pay.print_voucher', ['voucher' => $payment->voucher_no]));
    $page = http()->actingAs($accountant)->get(route('banking.reconcile', ['school' => $school, 'account' => $bank]))->assertOk()
        ->assertSee('href="'.e($url).'" target="_blank" rel="noopener"', false)
        ->assertSee(__('payables.pay.print_voucher', ['voucher' => $payment->voucher_no]));
    // Nothing opens by itself: a browser blocks a tab opened as the page loads.
    expect($page->getContent())->not->toContain('window.open($el.dataset.open');
    ActsInSchool::signedIn($school, $accountant);

    $deposit = BankMatches::line(3_000, date: '2026-11-13', reference: 'MB 5150');
    $record = Livewire::withQueryParams(['line' => $deposit->id, 'amount' => '3000.00', 'date' => '2026-11-13', 'reference' => 'MB 5150', 'account' => $bank->ledger_account_id])
        ->test(Record::class)->call('choose', $pema)->assertSeeHtml(reconcileSubmit(__('ui.form.save')))->assertDontSee(__('fees.payments.record.save'));
    $record->call('save')->assertNotDispatched('receipt-print');
    $record->assertRedirect(route('banking.reconcile', ['school' => $school, 'account' => $bank]));
    $receipt = FeePayment::query()->sole();
    expect(session(NextPageDocument::KEY))->toBe([
        'url' => route('fees.payments.print', ['school' => $school, 'payment' => $receipt->id]),
        'label' => __('fees.payments.record.print_receipt', ['receipt' => $receipt->receipt_no]),
    ]);

    // Opened on its own, the form still saves and prints.
    Livewire::withQueryParams([])->test(Record::class)->call('choose', $pema)->assertSeeHtml(reconcileSubmit(__('fees.payments.record.save')));
});

it('from a statement line the fixed bank is shown as words, not a field, with the note From the statement line (live re-test N8)', function (): void {
    ['pema' => $pema] = reconcileSchool();
    $bank = BankStatements::bank();
    $deposit = BankMatches::line(3_000, date: '2026-11-13', reference: 'MB 5150');
    $name = LedgerChart::account('1100')->name;

    Livewire::withQueryParams(['line' => $deposit->id, 'amount' => '3000.00', 'date' => '2026-11-13', 'reference' => 'MB 5150', 'account' => $bank->ledger_account_id])
        ->test(Record::class)->call('choose', $pema)
        ->assertSee(__('ui.bank_line.from_line'))->assertSee($name)->assertDontSeeHtml('wire:model.live="depositAccount"')
        ->assertSet('depositAccount', $bank->ledger_account_id);

    $out = BankMatches::line(0, 4_500, '2026-11-14', reference: 'FT 7001');
    Livewire::withQueryParams(['line' => $out->id, 'amount' => '4500.00', 'date' => '2026-11-14', 'reference' => 'FT 7001', 'account' => $bank->ledger_account_id])
        ->test(Pay::class)
        ->assertSee(__('ui.bank_line.from_line'))->assertSee($name)->assertDontSeeHtml('wire:model="account"')
        ->set('method', 'cheque')->assertSet('account', $bank->ledger_account_id);

    // Opened on its own: the field to choose from.
    Livewire::withQueryParams([])->test(Pay::class)->assertSeeHtml('wire:model="account"')->assertDontSee(__('ui.bank_line.from_line'));
});
