<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\EnsureBankAccounts;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Jobs\MatchBankLinesJob;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Ledger\Contracts\SourceReferences;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\LedgerChart;
use Tests\Support\MoneyLinesSpy;

/*
 * A matcher run as a whole (plan F3a, fix round 1): it never proposes a pair that already stands, and a proposal that
 * loses a race to another match of its pair is skipped, not the run; in the nightly run one bank that fails stops
 * neither the others nor their audit, and the run fails only after all were tried; and a run reads only what is still
 * open, near the open lines' dates, in chunks of ids no query can overflow.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('a partial match by hand is not proposed again, the run does not fail, and other lines still match', function (): void {
    Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 1_000, on: '2026-11-12')->id)->id;
    $line = BankMatches::line(1_000, date: '2026-11-12');
    app(MatchByHand::class)->handle($line, [$receipt => Money::ngultrum(600)]);
    Banking::transfer('1010', '1100', 2_000, on: '2026-11-13', reference: 'DEP-2');
    BankMatches::line(2_000, date: '2026-11-13', reference: 'DEP 2');

    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 1, 'proposed' => 0])
        ->and(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0])
        ->and(BankMatch::query()->where('bank_statement_line_id', $line->id)->count())->toBe(1);
});

it('a proposal that loses a race to another match of its pair is skipped, not the whole run', function (): void {
    Banking::books();
    $receipt = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 1_000, on: '2026-11-12', reference: 'DEP-1')->id)->id;
    $line = BankMatches::line(1_000, date: '2026-11-12', reference: 'DEP-1');
    Banking::transfer('1010', '1100', 2_000, on: '2026-11-13', reference: 'DEP-2');
    BankMatches::line(2_000, date: '2026-11-13', reference: 'DEP-2');

    // Once the run has read the pairs and amounts, the same pair is matched behind its back (as a writer that skips
    // the bank's lock could).
    $race = new ArrayObject(['raced' => false]);
    app()->bind('tests.racing_references', fn () => new class($line, $receipt, $race) implements SourceReferences
    {
        /** @param  ArrayObject<string, bool>  $race */
        public function __construct(private BankStatementLine $line, private string $receipt, private ArrayObject $race) {}

        public function referenceKeys(array $idsByType): array
        {
            if ($this->race['raced'] !== true) {
                $this->race['raced'] = true;
                BankMatches::raw($this->line, $this->receipt, 1_000);
            }

            return [];
        }
    });
    app()->tag(['tests.racing_references'], SourceReferences::TAG);

    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 1, 'proposed' => 0])
        ->and($race['raced'])->toBeTrue()
        ->and(BankMatch::query()->where('bank_statement_line_id', $line->id)->count())->toBe(1)
        ->and(BankMatch::query()->count())->toBe(2);
});

it('one bank that fails does not stop or un-audit the others, and the run fails after all were tried', function (): void {
    Banking::books();
    $second = app(AddBankAccount::class)->handle('Second bank');
    $third = app(AddBankAccount::class)->handle('Third bank');
    app(EnsureBankAccounts::class)->handle();
    foreach (['1100' => 'DEP-1', (string) $second->code => 'DEP-2', (string) $third->code => 'DEP-3'] as $code => $reference) {
        $code = (string) $code;
        Banking::transfer('1010', $code, 1_000, on: '2026-11-11', reference: $reference);
        BankMatches::line(1_000, reference: $reference, code: $code);
    }
    // Banks run in code order: the second is in the middle.
    expect([LedgerChart::account('1100')->code, $second->code, $third->code])->toBe(collect([LedgerChart::account('1100')->code, $second->code, $third->code])->sort()->values()->all());
    MoneyLinesSpy::install(function (string $accountId) use ($second): void {
        if ($accountId === $second->id) {
            throw new RuntimeException('The second bank cannot be read.');
        }
    });
    Exceptions::fake();

    $thrown = null;
    try {
        app(RunMatcher::class)->all();
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    // The one failure goes out once, with the run's own failure (the queue reports that), not reported twice.
    expect($thrown?->getPrevious()?->getMessage())->toBe('The second bank cannot be read.');
    Exceptions::assertNothingReported();
    $matched = BankMatch::query()->pluck('ledger_account_id')->sort()->values()->all();
    expect($matched)->toBe(collect([LedgerChart::account('1100')->id, $third->id])->sort()->values()->all())
        ->and(AuditEvent::query()->where('action', 'banking.match.run')->get()->map(fn (AuditEvent $event): mixed => $event->after['bank_account_id'] ?? null)->sort()->values()->all())
        ->toBe(BankMatch::query()->pluck('bank_account_id')->sort()->values()->all());
});

it('a bank whose history is all matched reads none of it', function (): void {
    Banking::books();
    foreach (['DEP-1' => '2026-11-03', 'DEP-2' => '2026-11-04'] as $reference => $date) {
        Banking::transfer('1010', '1100', 1_000, on: $date, reference: $reference);
        BankMatches::line(1_000, date: $date, reference: $reference);
    }
    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 2, 'proposed' => 0]);

    $spy = MoneyLinesSpy::install();
    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0])
        ->and($spy->on)->toBe([])
        ->and($spy->byIds)->toBe([])
        // The open lines come from the database with what is left of them; matched ones never reach PHP.
        ->and(app(MatchReads::class)->unmatchedLines(BankStatements::bank()))->toBe([]);
});

it('a run reads the books only near its open lines', function (): void {
    [$school, $accountant] = Banking::books();
    Banking::transfer('1010', '1100', 1_000, on: '2026-11-03', reference: 'DEP-1');
    BankMatches::line(1_000, date: '2026-11-03', reference: 'DEP-1');
    app(RunMatcher::class)->handle(BankStatements::bank());
    BankMatches::line(700, date: '2026-11-12');
    BankMatches::line(800, date: '2026-11-15');

    $spy = MoneyLinesSpy::install();
    app(RunMatcher::class)->handle(BankStatements::bank());

    // Keyed candidates are read from 90 days before the earliest open line to 90 after the latest (F3b); amount-only
    // ones are kept to the three day window.
    expect($spy->on)->toBe([[LedgerChart::account('1100')->id, '2026-08-14', '2027-02-13']]);

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    app(SaveSetting::class)->handle('banking.match.reference_window_days', 10);
    ActsInSchool::signedIn($school, $accountant);
    $spy = MoneyLinesSpy::install();
    app(RunMatcher::class)->handle(BankStatements::bank());
    expect($spy->on)->toBe([[LedgerChart::account('1100')->id, '2026-11-02', '2026-11-25']]);
});

it('a cheque receipted thirty days before its statement line is matched by its number; an amount alone that far is not proposed', function (): void {
    Banking::books();
    // Both banked on 3 November, cleared on 3 December (the clock moves on a month).
    Banking::transfer('1010', '1100', 4_000, on: '2026-11-03', reference: 'CHQ-7781');
    Banking::transfer('1010', '1100', 2_500, on: '2026-11-03');
    Carbon::setTestNow('2026-12-05 10:00:00');
    BankMatches::line(4_000, date: '2026-12-03', reference: 'CHQ 7781');
    BankMatches::line(2_500, date: '2026-12-03');

    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 1, 'proposed' => 0])
        ->and(BankMatch::query()->sole()->amount->formatPlain())->toBe('4000.00');
});

it('a reference matches a line and an entry at most the reference window apart: ninety days, not ninety one', function (): void {
    Banking::books();
    // Both banked on the switch-over day; the clock moves on past the statement.
    Banking::transfer('1010', '1100', 4_000, on: '2026-11-01', reference: 'CHQ-501');
    Banking::transfer('1010', '1100', 4_500, on: '2026-11-01', reference: 'CHQ-502');
    Carbon::setTestNow('2027-02-05 10:00:00');
    BankMatches::line(4_000, date: '2027-01-30', reference: 'CHQ 501');
    BankMatches::line(4_500, date: '2027-01-31', reference: 'CHQ 502');

    // The second is 91 days from its entry: not matched by its number, and too far for the amount alone.
    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 1, 'proposed' => 0])
        ->and(BankMatch::query()->sole()->amount->formatPlain())->toBe('4000.00');
});

it('an old open line widens the read but not the reach of a reference', function (): void {
    Banking::books();
    Banking::transfer('1010', '1100', 3_000, on: '2026-11-01', reference: 'CHQ-900');
    Carbon::setTestNow('2027-02-15 10:00:00');
    // Open since November, it keeps the read reaching back to August, past the cheque 101 days before the new line.
    BankMatches::line(700, date: '2026-11-05');
    BankMatches::line(3_000, date: '2027-02-10', reference: 'CHQ 900');

    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0])
        ->and(BankMatch::query()->count())->toBe(0);
});

it('a run over more ids than one chunk works', function (): void {
    Banking::books();
    config(['database.id_chunk_size' => 2]);
    foreach (range(1, 5) as $n) {
        Banking::transfer('1010', '1100', 100 * $n, on: '2026-11-1'.$n, reference: "DEP-{$n}");
        BankMatches::line(100 * $n, date: '2026-11-1'.$n, reference: "DEP-{$n}");
    }

    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 5, 'proposed' => 0])
        ->and(count(app(MatchReads::class)->matchedAmount(array_map(fn (BankMatch $m): string => $m->bank_statement_line_id, array_values(BankMatch::query()->get()->all())))))->toBe(5)
        ->and(count(app(MoneyLines::class)->byIds(array_map(fn (BankMatch $m): string => $m->journal_line_id, array_values(BankMatch::query()->get()->all())))))->toBe(5);
});

it('a run asked for by a person needs banking.reconcile; the queued run needs nobody (wave C item 3)', function (): void {
    [$school] = Banking::books();
    Banking::transfer('1010', '1100', 1_000, on: '2026-11-03', reference: 'DEP-1');
    BankMatches::line(1_000, date: '2026-11-03', reference: 'DEP-1');

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    expect(fn () => app(RunMatcher::class)->handle(BankStatements::bank()))->toThrow(AuthorizationException::class)
        ->and(BankMatch::query()->count())->toBe(0);

    // The job after an import runs as whoever imported (who may not reconcile), or as nobody at night: run() checks
    // nothing.
    app()->call([new MatchBankLinesJob(BankStatements::bank()->id), 'handle']);
    expect(BankMatch::query()->count())->toBe(1);
});
