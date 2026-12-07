<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\ConfirmMatch;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Ledger\Contracts\MoneyLines;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\FeePayments;

/*
 * A bounced cheque (plan F3b, the ruling that refines M3): the statement shows the deposit and, days later, the bounce;
 * in the books the receipt is voided, so it and its reversal are both cancelled. The accountant matches the deposit to
 * the receipt (the matcher does it by reference, before the void) and the bounce to the reversal, by hand; the
 * matcher never proposes a cancelled line. A cancelled line and its partner both wholly matched (confirmed) clear each
 * other and neither match is stale; while only one of them is, its match is stale.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * @param  array<string, int>  $amounts  journal line id => Nu.
 * @return list<BankMatch>
 */
function matchBounced(BankStatementLine $line, array $amounts): array
{
    return app(MatchByHand::class)->handle($line, array_map(fn (int $ngultrum): Money => Money::ngultrum($ngultrum), $amounts));
}

/** @return list<string> the ids of the bank's stale matches */
function staleIds(): array
{
    return array_map(fn (BankMatch $match): string => $match->id, app(MatchReads::class)->staleMatches(BankStatements::bank()));
}

it('a bounced cheque: the deposit matched by its number, the receipt voided, the bounce matched by hand to the reversal, then both cleared and nothing stale', function (): void {
    ['pema' => $pema] = FeePayments::school();
    app(SwitchPayablesOn::class)->handle();
    app(SwitchBankingOn::class)->handle();
    $payment = FeePayments::record([[$pema->student_id, 14_000]], on: '2026-11-12', method: PaymentMethod::Cheque, ref: 'CHQ 552211');
    $deposit = BankMatches::line(14_000, date: '2026-11-13', reference: 'CHQ-552211');
    $bounce = BankMatches::line(0, 14_000, date: '2026-11-18', reference: 'RETURNED CHQ');

    // The deposit is matched by the cheque's number.
    expect(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 1, 'proposed' => 0]);
    $depositMatch = BankMatch::query()->sole();
    expect($depositMatch->method)->toBe(MatchMethod::AutoReference);

    // The cheque bounces: the receipt is voided, so the deposit's match is stale.
    app(VoidPayment::class)->handle($payment, 'The cheque bounced');
    $receipt = BankMatches::ledgerLine($payment->id)->id;
    $reversal = BankMatches::ledgerLine($payment->id, 'voided')->id;
    $reads = app(MatchReads::class);
    expect(staleIds())->toBe([$depositMatch->id])
        ->and($reads->clearedAmount([$receipt, $reversal]))->toBe([])
        // The matcher never proposes the reversal for the bounce.
        ->and(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0]);

    // The bounce, by hand, to the reversal.
    [$bounceMatch] = matchBounced($bounce, [$reversal => 14_000]);
    expect($bounceMatch->method)->toBe(MatchMethod::Manual)
        ->and(staleIds())->toBe([])
        ->and($reads->staleLines([$deposit->id, $bounce->id]))->toBe([])
        ->and(array_map(fn (Money $amount): string => $amount->formatPlain(), $reads->clearedAmount([$receipt, $reversal])))->toBe([$receipt => '14000.00', $reversal => '14000.00'])
        ->and($reads->unclearedLines(BankStatements::bank(), CarbonImmutable::parse('2026-11-30')))->toBe([])
        ->and($reads->unmatchedLines(BankStatements::bank()))->toBe([])
        // The pair is cleared only as of the reversal's day, which the read carries (F4).
        ->and(app(MoneyLines::class)->byIds([$receipt])[$receipt]->cancelledOn?->toDateString())->toBe(BankMatches::ledgerLine($payment->id, 'voided')->entryDate->toDateString())
        ->and(app(RunMatcher::class)->handle(BankStatements::bank()))->toBe(['confirmed' => 0, 'proposed' => 0]);
});

it('one of a voided pair matched alone stays stale, whichever it is, and a part is not enough', function (): void {
    Banking::books();
    $transfer = Banking::transfer('1010', '1100', 3_000, on: '2026-11-11');
    app(VoidTransfer::class)->handle($transfer, 'The cheque bounced');
    $original = BankMatches::ledgerLine($transfer->id)->id;
    $reversal = BankMatches::ledgerLine($transfer->id, 'voided')->id;
    $deposit = BankMatches::line(3_000, date: '2026-11-12');
    $bounce = BankMatches::line(0, 3_000, date: '2026-11-16');

    // The reversal first, by hand: stale while the original is not matched.
    [$bounceMatch] = matchBounced($bounce, [$reversal => 3_000]);
    expect(staleIds())->toBe([$bounceMatch->id])
        ->and(app(MatchReads::class)->clearedAmount([$original, $reversal]))->toBe([]);

    // Part of the original: both still stale.
    [$part] = matchBounced($deposit, [$original => 2_000]);
    expect(staleIds())->toBe([$bounceMatch->id, $part->id]);

    // The rest of it: the pair is wholly matched, nothing is stale.
    matchBounced(BankMatches::line(1_000, date: '2026-11-12'), [$original => 1_000]);
    expect(staleIds())->toBe([]);
});

it('a proposal does not clear a voided pair: it stays stale and is not confirmed', function (): void {
    Banking::books();
    $transfer = Banking::transfer('1010', '1100', 2_000, on: '2026-11-12');
    $deposit = BankMatches::line(2_000, date: '2026-11-13');
    app(RunMatcher::class)->handle(BankStatements::bank());
    $proposal = BankMatch::query()->sole();
    app(VoidTransfer::class)->handle($transfer, 'The cheque bounced');
    matchBounced(BankMatches::line(0, 2_000, date: '2026-11-16'), [BankMatches::ledgerLine($transfer->id, 'voided')->id => 2_000]);

    expect(staleIds())->toContain($proposal->id)
        ->and(refusedWith(fn () => app(ConfirmMatch::class)->handle($proposal)))->toBe('match|banking.match.stale')
        ->and(app(MatchReads::class)->staleLines([$deposit->id]))->toBe([$deposit->id => true]);
});
