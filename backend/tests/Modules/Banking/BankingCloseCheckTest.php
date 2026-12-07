<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\VoidMatch;
use App\Modules\Banking\Ledger\BankingCloseChecks;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Contracts\CloseChecks;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\Bills;

/*
 * Banking's item of the month's close checklist (plan F4, D43): every live bank account has a completed reconciliation
 * as of the month's last day that is not in doubt. A warning, never a block (G4 lets it be passed with a reason).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function bankingCloseCheck(string $month = '2026-11-01'): CloseCheckResult
{
    $found = array_values(array_filter(
        app(BankingCloseChecks::class)->forMonth(CarbonImmutable::parse($month)),
        fn (CloseCheckResult $result): bool => $result->name === BankingCloseChecks::NAME,
    ));

    return count($found) === 1 ? $found[0] : throw new LogicException('No one banking.reconciled result.');
}

it('an unreconciled bank account warns at the month close', function (): void {
    Banking::books();
    $deposit = Banking::transfer('1010', '1100', 5_000, on: '2026-11-10');

    $warning = bankingCloseCheck();
    expect($warning->passed)->toBeFalse()
        ->and($warning->blocks)->toBeFalse()
        ->and($warning->message)->toContain('30 Nov 2026')
        ->and(array_any(iterator_to_array(app()->tagged(CloseChecks::TAG), false), fn (mixed $checks): bool => $checks instanceof BankingCloseChecks))->toBeTrue();

    [, [$line]] = BankMatches::statement('2026-11-01', '2026-11-30', 5_000, [[5_000, 0, '2026-11-11']]);
    app(MatchByHand::class)->handle($line, [BankMatches::ledgerLine($deposit->id)->id => Money::ngultrum(5_000)]);
    app(CompleteReconciliation::class)->handle(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'));

    expect(bankingCloseCheck()->passed)->toBeTrue()
        ->and(bankingCloseCheck()->message)->toBeNull();

    // The match it leaned on is undone: in doubt, so the warning is back, saying so.
    Carbon::setTestNow(Carbon::now()->addMinute());
    app(VoidMatch::class)->handle(BankMatch::query()->sole(), 'Wrong entry');
    expect(bankingCloseCheck()->passed)->toBeFalse()
        ->and(bankingCloseCheck()->message)->toContain('needs attention');
});

it('passes a bank never used up to the month end, and a school with Banking off', function (): void {
    Banking::books();
    expect(bankingCloseCheck()->passed)->toBeTrue();

    // A school that never switched Banking on has no reconciliation to do.
    Bills::books();
    Banking::transfer('1010', '1100', 5_000, on: '2026-11-10');
    expect(bankingCloseCheck()->passed)->toBeTrue();
});
