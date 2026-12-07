<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\ImportStatement;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\VoidMatch;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Jobs\ImportBankStatementJob;
use App\Modules\Banking\Ledger\BankingCloseChecks;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementImport;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\StatementImportStatus;
use App\Modules\Banking\Support\StatementPeriod;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;

/*
 * The period a statement runs to (Phase F review I-1, ruling: the accountant confirms it on import). It defaults to
 * the first and the last line's dates; the end may be set later than the last line, never earlier and never after
 * today; the start may be set earlier than the first line, never later. So a month whose last bank transaction was on
 * the 27th can still be reconciled as of the 30th, and the month's close check passes.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The refusal $run throws, as `field|key`; '' when none. */
function spRefusal(Closure $run): string
{
    try {
        $run();
    } catch (FieldError $e) {
        return $e->field.'|'.$e->messageKey;
    }

    return '';
}

/** A plain CSV of November: a deposit on 3 Nov and a charge on 27 Nov (no balance cells: typed 0 and 4,850). */
function spNovember(): string
{
    return BankStatements::csv([['03/11/2026', 'Fee deposit', 'FT-501', '', '5000.00'], ['27/11/2026', 'Service charge', '', '150.00', '']]);
}

function spPeriod(?string $from = null, ?string $to = null): StatementPeriod
{
    return new StatementPeriod($from === null ? null : CarbonImmutable::parse($from), $to === null ? null : CarbonImmutable::parse($to));
}

it('defaults the period to the first and last line dates, and keeps an end or start the accountant sets', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());

    $preview = app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::upload(spNovember()), BankStatements::balances(0, 4_850));
    expect($preview['statement']->from->toDateString())->toBe('2026-11-03')
        ->and($preview['statement']->to->toDateString())->toBe('2026-11-27');

    $set = app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::upload(spNovember()), BankStatements::balances(0, 4_850), spPeriod('2026-11-01', '2026-11-30'));
    expect($set['statement']->from->toDateString())->toBe('2026-11-01')
        ->and($set['statement']->to->toDateString())->toBe('2026-11-30');

    $statement = BankStatements::import(BankStatements::upload(spNovember()), BankStatements::balances(0, 4_850), period: spPeriod('2026-11-01', '2026-11-30'));
    assert($statement instanceof BankStatement);
    expect($statement->period_from->toDateString())->toBe('2026-11-01')
        ->and($statement->period_to->toDateString())->toBe('2026-11-30');
});

it('refuses an end before the last line or after today, and a start after the first line', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    $import = fn (StatementPeriod $period) => BankStatements::import(BankStatements::upload(spNovember()), BankStatements::balances(0, 4_850), period: $period);

    expect(spRefusal(fn () => $import(spPeriod(to: '2026-11-26'))))->toBe('period_to|banking.statement.period_to_before_last_line')
        ->and(spRefusal(fn () => $import(spPeriod(to: '2026-12-06'))))->toBe('period_to|banking.statement.period_to_future')
        ->and(spRefusal(fn () => $import(spPeriod(from: '2026-11-04'))))->toBe('period_from|banking.statement.period_from_after_first_line')
        ->and(spRefusal(fn () => app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::upload(spNovember()), BankStatements::balances(0, 4_850), spPeriod(to: '2026-11-26'))))
        ->toBe('period_to|banking.statement.period_to_before_last_line')
        ->and(BankStatement::query()->count())->toBe(0);

    // Today itself is allowed.
    expect($import(spPeriod(to: '2026-12-05')))->toBeInstanceOf(BankStatement::class);
});

it('refuses an end moved over days another statement already holds lines for (wave C item 7)', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    BankStatements::import(BankStatements::upload(BankStatements::csv([['29/11/2026', 'Fee deposit', '', '', '700.00']])), BankStatements::balances(4_850, 5_550));
    $import = fn (StatementPeriod $period) => BankStatements::import(BankStatements::upload(spNovember()), BankStatements::balances(0, 4_850), period: $period);

    expect(spRefusal(fn () => $import(spPeriod(to: '2026-11-30'))))->toBe('period_to|banking.statement.period_to_over_lines')
        ->and(spRefusal(fn () => app(ImportStatement::class)->preview(BankStatements::bank(), BankStatements::upload(spNovember()), BankStatements::balances(0, 4_850), spPeriod(to: '2026-11-29'))))
        ->toBe('period_to|banking.statement.period_to_over_lines')
        ->and(BankStatement::query()->count())->toBe(1);

    // Up to the day before the other statement's line is the statement's own.
    expect($import(spPeriod(to: '2026-11-28')))->toBeInstanceOf(BankStatement::class);
});

it('a background import carries the period the accountant set', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    Queue::fake();
    $lines = array_fill(0, 501, ['10/11/2026', 'Fee deposit', '', '', '1.00']);

    $waiting = BankStatements::import(BankStatements::upload(BankStatements::csv($lines)), BankStatements::balances(0, 501), period: spPeriod('2026-11-01', '2026-11-30'));
    assert($waiting instanceof BankStatementImport);
    app()->call([new ImportBankStatementJob($waiting->id), 'handle']);

    expect($waiting->refresh()->status)->toBe(StatementImportStatus::Imported);
    $statement = BankStatement::query()->sole();
    expect($statement->period_from->toDateString())->toBe('2026-11-01')
        ->and($statement->period_to->toDateString())->toBe('2026-11-30');
});

it('imports a month whose last line is before the month end, matches it, completes it as of the last day, and the close check passes', function (): void {
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    Banking::transfer('1010', '1100', 5_000, on: '2026-11-02', reference: 'FT-501');
    $charge = Banking::adjustment(AdjustmentDirection::MoneyOut, 150, on: '2026-11-27');

    $statement = BankStatements::import(BankStatements::upload(spNovember()), BankStatements::balances(0, 4_850), period: spPeriod(to: '2026-11-30'));
    assert($statement instanceof BankStatement);

    // The matcher ran on import: the deposit by its reference; the charge (no reference) is matched here by hand.
    $lines = BankStatementLine::query()->where('bank_statement_id', $statement->id)->orderBy('line_no')->get()->values()->all();
    expect(BankMatch::query()->where('bank_statement_line_id', $lines[0]->id)->whereNull('voided_at')->sole()->status->value)->toBe('confirmed');
    foreach (BankMatch::query()->where('bank_statement_line_id', $lines[1]->id)->whereNull('voided_at')->get() as $proposal) {
        app(VoidMatch::class)->handle($proposal, 'Matched by hand instead');
    }
    app(MatchByHand::class)->handle($lines[1], [BankMatches::ledgerLine($charge->id)->id => Money::ngultrum(150)]);

    $done = app(CompleteReconciliation::class)->handle(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'));
    expect($done->as_of->toDateString())->toBe('2026-11-30')
        ->and($done->difference_amount->isZero())->toBeTrue();

    $check = array_values(array_filter(app(BankingCloseChecks::class)->forMonth(CarbonImmutable::parse('2026-11-01')), fn (CloseCheckResult $r): bool => $r->name === BankingCloseChecks::NAME))[0];
    expect($check->passed)->toBeTrue();
});
