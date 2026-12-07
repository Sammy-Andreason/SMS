<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\ConfirmMatch;
use App\Modules\Banking\Actions\EnsureBankAccounts;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Banking\Actions\VoidMatch;
use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\Jobs\MatchBankLinesJob;
use App\Modules\Banking\Ledger\BankingSourceReferences;
use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Fees\Ledger\FeesSourceReferences;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\Payables\Ledger\PayablesSourceReferences;
use App\Modules\Payables\PayMethod;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\WithSchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\Bills;
use Tests\Support\FeePayments;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;

/*
 * Matching statement lines to the books (design 3.10, D45; plan F3a, M2, M3; Review Focus 3): the matcher run after
 * each import, nightly and on demand (RunMatcher, MatchBankLinesJob), a proposal confirmed or turned down
 * (ConfirmMatch, VoidMatch), a match by hand (MatchByHand), and what is matched and cleared (MatchReads). A match to a
 * document later voided no longer clears it and is listed as stale; its statement line stays out of matching until
 * the accountant voids that match.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * Imports, for the bank (1100), a statement of $lines (each date d/m/Y, description, reference, withdrawal, deposit),
 * from a balance of nothing: the matcher runs after it.
 *
 * @param  list<list<string>>  $lines
 */
function importForMatching(array $lines): void
{
    if (BankStatements::bank()->parser_options === []) {
        BankStatements::format(BankStatements::plainFormat());
    }
    $closing = Money::zero();
    foreach ($lines as $line) {
        $closing = $closing->minusAllowingNegative(Money::parse($line[3] === '' ? '0' : $line[3]))->plus(Money::parse($line[4] === '' ? '0' : $line[4]));
    }
    BankStatements::import(BankStatements::upload(BankStatements::csv($lines)), BankStatements::balances(Money::zero(), $closing));
}

/** The statement line of the bank with $reference, or of $amount (Nu.) when no reference. */
function statementLine(?string $reference, ?int $amount = null): BankStatementLine
{
    return BankStatementLine::query()
        ->when($reference !== null, fn ($q) => $q->where('reference', $reference))
        ->when($amount !== null, fn ($q) => $q->where(fn ($w) => $w->where('money_in_amount', $amount * 100)->orWhere('money_out_amount', $amount * 100)))
        ->sole();
}

/** @return list<string> the standing matches as "reference/amount > source type method status amount" */
function matchesRead(): array
{
    $lines = [];
    foreach (BankMatch::query()->whereNull('voided_at')->orderBy('created_at')->orderBy('id')->get() as $match) {
        $line = BankStatementLine::query()->findOrFail($match->bank_statement_line_id);
        $journal = app(MoneyLines::class)->byIds([$match->journal_line_id])[$match->journal_line_id];
        $lines[] = ($line->reference ?? $line->money_in_amount->plus($line->money_out_amount)->formatPlain())." > {$journal->sourceType} {$match->method->value} {$match->status->value} {$match->amount->formatPlain()}";
    }

    return $lines;
}

/**
 * @param  array<string, int>  $amounts  journal line id => Nu.
 * @return list<BankMatch>
 */
function matchByHand(BankStatementLine $line, array $amounts): array
{
    return app(MatchByHand::class)->handle($line, array_map(fn (int $ngultrum): Money => Money::ngultrum($ngultrum), $amounts));
}

it('a fee payment and a bill payment are both found by their reference', function (): void {
    ['pema' => $pema] = FeePayments::school();
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();
    FeePayments::record([[$pema->student_id, 14_000]], on: '2026-03-12', ref: 'MB-1001');
    $supplier = Bills::supplier();
    Bills::pay($supplier, [Bills::submitted($supplier, 4_500, 'INV-1')->id => 4_500], reference: 'FT-1001', paidOn: '2026-11-15');

    // The bank writes the references its own way; the keys are the same.
    importForMatching([
        ['12/03/2026', 'MBOB transfer', 'mb 1001', '', '14,000.00'],
        ['16/11/2026', 'Payment to Druk Stationers', 'FT 1001', '4,500.00', ''],
    ]);

    expect(matchesRead())->toBe([
        'mb 1001 > fees.payment auto_reference confirmed 14000.00',
        'FT 1001 > payables.bill_payment auto_reference confirmed 4500.00',
    ]);
    $match = BankMatch::query()->whereNull('voided_at')->firstOrFail();
    expect($match->confirmed_by_user_id)->toBeNull()
        ->and($match->confirmed_at)->not->toBeNull()
        ->and($match->side)->toBe(Side::Debit->value)
        ->and($match->ledger_account_id)->toBe(LedgerChart::account('1100')->id);
    // One run, one audit event with its counts.
    // One run, one audit event with its counts; a run confirms in no person's name (review minor 1).
    $run = AuditEvent::query()->where('action', 'banking.match.run')->sole();
    expect($run->after)->toMatchArray(['confirmed' => 2, 'proposed' => 0, 'bank_account_id' => BankStatements::bank()->id])
        ->and(AuditEvent::query()->where('action', 'banking.match.confirmed')->count())->toBe(0);
});

it('each module answers for its own references only', function (): void {
    ['pema' => $pema] = FeePayments::school();
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();
    $fee = FeePayments::record([[$pema->student_id, 14_000]], ref: 'mb-1001');
    $cash = FeePayments::record([[$pema->student_id, 100]], method: PaymentMethod::Cash, ref: null);
    $supplier = Bills::supplier();
    $bill = Bills::pay($supplier, [Bills::submitted($supplier, 4_500, 'INV-1')->id => 4_500], reference: 'ft 1001');
    $cashBill = Bills::pay($supplier, [Bills::submitted($supplier, 100, 'INV-2')->id => 100], method: PayMethod::Cash, account: '1010', reference: null);
    $transfer = Banking::transfer('1010', '1100', 500, reference: 'dep-77');

    // One call each, ids grouped by source type; each answers its own types and leaves the rest out.
    $ids = ['fees.payment' => [$fee->id, $cash->id], 'payables.bill_payment' => [$bill->id, $cashBill->id], 'banking.transfer' => [$transfer->id], 'banking.adjustment' => [$transfer->id]];
    expect(app(FeesSourceReferences::class)->referenceKeys($ids))->toBe(['fees.payment' => [$fee->id => 'MB1001']])
        ->and(app(PayablesSourceReferences::class)->referenceKeys($ids))->toBe(['payables.bill_payment' => [$bill->id => 'FT1001']])
        ->and(app(BankingSourceReferences::class)->referenceKeys($ids))->toBe(['banking.transfer' => [$transfer->id => 'DEP77']])
        ->and(app(FeesSourceReferences::class)->referenceKeys(['payables.bill_payment' => [$bill->id]]))->toBe([])
        // All three are tagged for the matcher.
        ->and(array_map(fn (mixed $references): string => is_object($references) ? $references::class : '', iterator_to_array(app()->tagged(SourceReferences::TAG), false)))
        ->toContain(FeesSourceReferences::class, PayablesSourceReferences::class, BankingSourceReferences::class);
});

it('same amount within three days is proposed, and confirmed by the accountant', function (): void {
    Banking::books();
    $transfer = Banking::transfer('1010', '1100', 3_000, on: '2026-11-11');
    importForMatching([['13/11/2026', 'Cash deposit', '', '', '3,000.00']]);

    expect(matchesRead())->toBe(['3000.00 > banking.transfer auto_amount proposed 3000.00'])
        ->and(app(MatchReads::class)->clearedAmount([BankMatches::ledgerLine($transfer->id)->id]))->toBe([]);

    $proposal = BankMatch::query()->sole();
    app(ConfirmMatch::class)->handle($proposal);
    $proposal->refresh();
    expect($proposal->status)->toBe(MatchStatus::Confirmed)
        ->and($proposal->confirmed_by_user_id)->toBe(auth()->id())
        ->and(app(MatchReads::class)->clearedAmount([BankMatches::ledgerLine($transfer->id)->id])[BankMatches::ledgerLine($transfer->id)->id]->formatPlain())->toBe('3000.00')
        ->and(AuditEvent::query()->where('action', ConfirmMatch::AUDIT)->where('subject_id', $proposal->id)->count())->toBe(1)
        // Once confirmed it is not confirmed again.
        ->and(refusedWith(fn () => app(ConfirmMatch::class)->handle($proposal)))->toBe('match|banking.match.not_proposed');
});

it('a voided match frees both sides', function (): void {
    Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $line = BankMatches::line(3_000);
    [$match] = matchByHand($line, [$receipt => 3_000]);
    $reads = app(MatchReads::class);
    $bank = BankStatements::bank();

    expect($reads->matchedAmount([$line->id])[$line->id]->formatPlain())->toBe('3000.00')
        ->and($reads->clearedAmount([$receipt])[$receipt]->formatPlain())->toBe('3000.00')
        ->and($reads->unmatchedLines($bank))->toBe([])
        ->and($reads->unclearedLines($bank, CarbonImmutable::parse('2026-11-30')))->toBe([]);

    expect(refusedWith(fn () => app(VoidMatch::class)->handle($match, ' ')))->toBe('reason|banking.match.void.reason_required');
    app(VoidMatch::class)->handle($match, 'Wrong receipt');

    expect($reads->matchedAmount([$line->id]))->toBe([])
        ->and($reads->clearedAmount([$receipt]))->toBe([])
        ->and(array_map(fn (array $row): string => $row['line']->id.' '.$row['remaining']->formatPlain(), $reads->unmatchedLines($bank)))->toBe([$line->id.' 3000.00'])
        ->and(array_map(fn (array $row): string => $row['line']->id.' '.$row['uncleared']->formatPlain(), $reads->unclearedLines($bank, CarbonImmutable::parse('2026-11-30'))))->toBe([$receipt.' 3000.00'])
        ->and(AuditEvent::query()->where('action', VoidMatch::AUDIT)->where('subject_id', $match->id)->sole()->reason)->toBe('Wrong receipt')
        ->and(refusedWith(fn () => app(VoidMatch::class)->handle($match, 'Again')))->toBe('match|banking.match.void.already_voided');
});

it('a match to a receipt that is later voided stops clearing it and is listed as stale', function (): void {
    Banking::books();
    $transfer = Banking::transfer('1010', '1100', 3_000, on: '2026-11-11');
    $receipt = BankMatches::ledgerLine($transfer->id)->id;
    $line = BankMatches::line(3_000);
    [$match] = matchByHand($line, [$receipt => 3_000]);

    app(VoidTransfer::class)->handle($transfer, 'Entered twice');
    $reads = app(MatchReads::class);

    expect($reads->clearedAmount([$receipt]))->toBe([])
        // It still counts against the statement line, which is not unmatched but stale.
        ->and($reads->matchedAmount([$line->id])[$line->id]->formatPlain())->toBe('3000.00')
        ->and(array_map(fn (BankMatch $stale): string => $stale->id, $reads->staleMatches(BankStatements::bank())))->toBe([$match->id])
        // The voided receipt and its reversal clear each other: neither is uncleared.
        ->and($reads->unclearedLines(BankStatements::bank(), CarbonImmutable::parse('2026-11-30')))->toBe([])
        // A stale proposal cannot be confirmed either.
        ->and(refusedWith(fn () => app(ConfirmMatch::class)->handle($match)))->toBe('match|banking.match.not_proposed');
});

it('a proposal whose receipt is voided is not confirmed, and is listed as stale until voided', function (): void {
    Banking::books();
    $transfer = Banking::transfer('1010', '1100', 2_000, on: '2026-11-12');
    importForMatching([['13/11/2026', 'Cash deposit', '', '', '2,000.00']]);
    $proposal = BankMatch::query()->sole();
    app(VoidTransfer::class)->handle($transfer, 'Entered twice');

    expect(refusedWith(fn () => app(ConfirmMatch::class)->handle($proposal)))->toBe('match|banking.match.stale')
        ->and(array_map(fn (BankMatch $stale): string => $stale->id, app(MatchReads::class)->staleMatches(BankStatements::bank())))->toBe([$proposal->id]);

    app(VoidMatch::class)->handle($proposal, 'Its receipt was voided');
    expect(app(MatchReads::class)->staleMatches(BankStatements::bank()))->toBe([]);
});

it('a line matched to a voided entry is skipped by the matcher and refused by hand until that match is voided', function (): void {
    Banking::books();
    $first = Banking::transfer('1010', '1100', 3_000, on: '2026-11-11', reference: 'DEP-1');
    importForMatching([['11/11/2026', 'Cash deposit', 'DEP-1', '', '3,000.00']]);
    $line = statementLine('DEP-1');
    [$stale] = BankMatch::query()->get()->all();
    expect($stale->method)->toBe(MatchMethod::AutoReference);

    // The deposit was entered wrong: voided, entered again with the same reference.
    app(VoidTransfer::class)->handle($first, 'Wrong account');
    $again = Banking::transfer('1010', '1100', 3_000, on: '2026-11-11', reference: 'DEP-1');
    $againLine = BankMatches::ledgerLine($again->id)->id;

    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0])
        ->and(refusedWith(fn () => matchByHand($line, [$againLine => 3_000])))->toBe('line|banking.match.stale_first');

    app(VoidMatch::class)->handle($stale, 'Its receipt was voided');
    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 1, 'proposed' => 0])
        ->and(matchesRead())->toBe(['DEP-1 > banking.transfer auto_reference confirmed 3000.00'])
        ->and(BankMatch::query()->whereNull('voided_at')->sole()->journal_line_id)->toBe($againLine);
});

it('running the matcher twice adds nothing twice', function (): void {
    Banking::books();
    Banking::transfer('1010', '1100', 3_000, on: '2026-11-11', reference: 'DEP-1');
    Banking::transfer('1010', '1100', 2_000, on: '2026-11-12');
    importForMatching([
        ['11/11/2026', 'Cash deposit', 'DEP-1', '', '3,000.00'],
        ['13/11/2026', 'Cash deposit', '', '', '2,000.00'],
    ]);

    expect(matchesRead())->toBe(['DEP-1 > banking.transfer auto_reference confirmed 3000.00', '2000.00 > banking.transfer auto_amount proposed 2000.00'])
        ->and(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0])
        ->and(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0])
        ->and(BankMatch::query()->count())->toBe(2)
        // A run that did nothing is not audited.
        ->and(AuditEvent::query()->where('action', 'banking.match.run')->count())->toBe(1);
});

it('a proposal the accountant turned down is not proposed again', function (): void {
    Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 2_000, on: '2026-11-12')->id)->id;
    importForMatching([['13/11/2026', 'Cash deposit', '', '', '2,000.00']]);
    $proposal = BankMatch::query()->sole();

    app(VoidMatch::class)->handle($proposal, 'Not this one');
    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0])
        ->and(BankMatch::query()->whereNull('voided_at')->count())->toBe(0);

    // It can still be matched by hand.
    [$byHand] = matchByHand(statementLine(null, 2_000), [$receipt => 2_000]);
    expect($byHand->method)->toBe(MatchMethod::Manual)
        ->and($byHand->status)->toBe(MatchStatus::Confirmed)
        ->and($byHand->confirmed_by_user_id)->toBe(auth()->id());
});

it('matches one deposit to several receipts by hand, within both sides', function (): void {
    Banking::books();
    $a = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 1_000, on: '2026-11-11')->id)->id;
    $b = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 2_000, on: '2026-11-11')->id)->id;
    $c = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $cash = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 500, on: '2026-11-11')->id, code: '1010')->id;
    $out = BankMatches::ledgerLine(Banking::transfer('1100', '1010', 700, on: '2026-11-11')->id)->id;
    $line = BankMatches::line(2_500);

    expect(refusedWith(fn () => matchByHand($line, [])))->toBe('entries|banking.match.nothing')
        ->and(refusedWith(fn () => matchByHand($line, [$a => 0])))->toBe('entries|banking.match.nothing')
        ->and(refusedWith(fn () => matchByHand($line, [$cash => 500])))->toBe('entries|banking.match.not_matchable')
        ->and(refusedWith(fn () => matchByHand($line, [(string) Str::uuid7() => 500])))->toBe('entries|banking.match.not_matchable')
        ->and(refusedWith(fn () => matchByHand($line, [$out => 700])))->toBe('entries|banking.match.wrong_way')
        ->and(refusedWith(fn () => matchByHand($line, [$a => 1_000, $b => 2_000])))->toBe('amount|banking.match.over_line')
        ->and(refusedWith(fn () => matchByHand($line, [$a => 1_001])))->toBe('amount|banking.match.over_entry');

    // Part of a line, then the rest; one standing match a pair.
    matchByHand($line, [$a => 1_000, $b => 1_000]);
    expect(refusedWith(fn () => matchByHand($line, [$a => 1])))->toBe('entries|banking.match.already_matched')
        ->and(refusedWith(fn () => matchByHand($line, [$c => 501])))->toBe('amount|banking.match.over_line');
    matchByHand($line, [$c => 500]);
    expect(app(MatchReads::class)->matchedAmount([$line->id])[$line->id]->formatPlain())->toBe('2500.00')
        ->and(AuditEvent::query()->where('action', MatchByHand::AUDIT)->count())->toBe(3);
});

it('never matches a line of the opening journal, which counts as cleared', function (): void {
    Banking::books();
    app(SaveOpeningFigures::class)->handle([
        ['account_id' => LedgerChart::account('1100')->id, 'side' => Side::Debit, 'amount' => Money::ngultrum(250_000)],
        ['account_id' => LedgerChart::account('3100')->id, 'side' => Side::Credit, 'amount' => Money::ngultrum(250_000)],
    ]);
    app(PostOpeningJournal::class)->handle();
    $opening = BankMatches::ledgerLines()[0];

    expect(refusedWith(fn () => matchByHand(BankMatches::line(250_000), [$opening->id => 250_000])))->toBe('entries|banking.match.not_matchable')
        ->and(app(MatchReads::class)->unclearedLines(BankStatements::bank(), CarbonImmutable::parse('2026-11-30')))->toBe([]);
});

it('matches and confirms only with banking.reconcile, and voids only with it', function (): void {
    [$school] = Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 3_000, on: '2026-11-11')->id)->id;
    $line = BankMatches::line(3_000);
    [$match] = matchByHand($line, [$receipt => 3_000]);

    foreach ([Role::Principal, Role::SchoolAdmin] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => matchByHand($line, [$receipt => 1]))->toThrow(AuthorizationException::class)
            ->and(fn () => app(VoidMatch::class)->handle($match, 'No'))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ConfirmMatch::class)->handle($match))->toThrow(AuthorizationException::class);
    }
});

it('takes the match, then the bank\'s details row, in that order', function (): void {
    Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 2_000, on: '2026-11-12')->id)->id;
    importForMatching([['13/11/2026', 'Cash deposit', '', '', '2,000.00']]);
    $proposal = BankMatch::query()->sole();

    $another = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 1_000, on: '2026-11-12')->id)->id;
    $line = BankMatches::line(1_000);

    expect(LockOrder::record(fn () => app(ConfirmMatch::class)->handle($proposal)))->toBe(['bank_matches update', 'bank_accounts update'])
        ->and(LockOrder::record(fn () => matchByHand($line, [$another => 1_000])))->toBe(['bank_accounts update'])
        ->and(LockOrder::record(fn () => app(RunMatcher::class)->handle(BankStatements::bank())))->toBe(['bank_accounts update'])
        ->and($receipt)->toBe($proposal->journal_line_id);
});

it('runs nightly for each school with Banking on, every bank, one audit event a run', function (): void {
    [$school] = Banking::books();
    $second = app(AddBankAccount::class)->handle('Second bank');
    app(EnsureBankAccounts::class)->handle();
    Banking::transfer('1010', '1100', 3_000, on: '2026-11-11', reference: 'DEP-1');
    Banking::transfer('1010', $second->code, 1_000, on: '2026-11-11', reference: 'DEP-2');
    $first = BankMatches::line(3_000, reference: 'DEP-1');
    $other = BankMatches::line(1_000, reference: 'DEP-2', code: $second->code);
    // A school with Banking off is not run.
    [$off] = Bills::books();

    Queue::fake();
    ActsInSchool::none();
    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === MatchBankLinesJob::SCHEDULE);
    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('0 21 * * *');
    $event?->run(app());
    $ours = null;
    $schools = [];
    foreach (Queue::pushed(MatchBankLinesJob::class) as $job) {
        if ($job instanceof MatchBankLinesJob) {
            $schools[] = $job->schoolId;
            $ours = $job->schoolId === $school->id ? $job : $ours;
        }
    }
    expect($schools)->toContain($school->id)
        ->and(in_array($off->id, $schools, true))->toBeFalse()
        ->and($ours)->toBeInstanceOf(MatchBankLinesJob::class);
    if (! $ours instanceof MatchBankLinesJob) {
        return;
    }
    // As a worker runs it, through its middleware, with no school set: the job sets its own. Twice: the second adds
    // nothing.
    $run = fn () => (new WithSchoolContext)->handle($ours, fn (MatchBankLinesJob $job): mixed => app()->call([$job, 'handle']));
    $run();
    $run();

    app(CurrentSchool::class)->set($school);
    expect(BankMatch::query()->pluck('bank_statement_line_id')->sort()->values()->all())->toBe(collect([$first->id, $other->id])->sort()->values()->all())
        // One audit event for each bank the run matched on, in that bank's own transaction.
        ->and(AuditEvent::query()->where('action', 'banking.match.run')->get()->map(fn (AuditEvent $event): mixed => $event->after['confirmed'] ?? null)->all())->toBe([1, 1]);
    app(CurrentSchool::class)->clear();
});
