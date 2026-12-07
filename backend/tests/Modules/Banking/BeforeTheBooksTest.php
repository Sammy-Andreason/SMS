<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Ledger\BankingCloseChecks;
use App\Modules\Banking\Livewire\Reconcile\Account;
use App\Modules\Banking\Models\BankMatch;
use App\Modules\Banking\Models\BankStatement;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Banking\Support\BankingHomeCard;
use App\Modules\Banking\Support\ReconcileLines;
use App\Modules\Banking\Support\StatementPeriod;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;

/*
 * A statement line dated before the books' switch-over date (1 Nov 2026 here) is outside the books (Phase F review
 * I-2): the opening balance already holds it, so it is never matched, never counted as unmatched, never a statement
 * item in the figures, and the Reconcile screen shows it apart, greyed, as "Before the books began". The statement's
 * own balances still include it: they are the bank's figures.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * November on the bank 1100, its statement exported from 15 October: Nu. 1,000 in on 15 Oct and a cheque CHQ-77 of
 * Nu. 1,000 out on 20 Oct (both before the books, the opening holds them), and Nu. 250,000 banked on 3 Nov (FT-1). The
 * books: the deposit on 2 Nov, and a cheque of Nu. 1,000 written on 2 Nov under the same number, not yet presented.
 *
 * @return array{statement: BankStatement, lines: list<BankStatementLine>, cheque: string}
 */
function btbNovember(): array
{
    Banking::books();
    BankStatements::format(BankStatements::plainFormat());
    Banking::transfer('1010', '1100', 250_000, on: '2026-11-02', reference: 'FT-1');
    $cheque = Banking::transfer('1100', '1010', 1_000, on: '2026-11-02', reference: 'CHQ-77', description: 'Cheque 77');
    $statement = BankStatements::import(BankStatements::upload(BankStatements::csv([
        ['15/10/2026', 'Old deposit', '', '', '1000.00'],
        ['20/10/2026', 'Cheque paid', 'CHQ-77', '1000.00', ''],
        ['03/11/2026', 'Fee deposit', 'FT-1', '', '250000.00'],
    ])), BankStatements::balances(0, 250_000), period: new StatementPeriod(null, CarbonImmutable::parse('2026-11-30')));
    assert($statement instanceof BankStatement);
    $lines = array_values(BankStatementLine::query()->where('bank_statement_id', $statement->id)->orderBy('line_no')->get()->all());

    return ['statement' => $statement, 'lines' => $lines, 'cheque' => BankMatches::ledgerLine($cheque->id)->id];
}

it('leaves lines before the switch-over out of matching, counts and figures, and the month completes', function (): void {
    ['lines' => $lines, 'cheque' => $cheque] = btbNovember();
    $bank = BankStatements::bank();
    app(RunMatcher::class)->handle($bank);

    // The matcher matched the deposit by its reference, and nothing before the books, though CHQ-77 is a key.
    expect(BankMatch::query()->whereNull('voided_at')->pluck('bank_statement_line_id')->all())->toBe([$lines[2]->id])
        ->and(app(MatchReads::class)->unmatchedCount($bank))->toBe(0)
        ->and(app(MatchReads::class)->unmatchedLines($bank))->toBe([])
        ->and(app(MatchReads::class)->counts($bank)['unmatched'])->toBe(0)
        ->and(app(ReconciliationReads::class)->items($bank, CarbonImmutable::parse('2026-11-30'))['unmatched'])->toBe([])
        ->and(app(ReconciliationReads::class)->anyUnmatched($bank, CarbonImmutable::parse('2026-11-30')))->toBeFalse()
        ->and(app(BankingHomeCard::class)->items(AccessContext::current() ?? throw new LogicException('signed in'))[0]['count'])->toBe(0)
        ->and(app(ReconcileLines::class)->linesLeft($bank, [$lines[1]->id]))->toBe([]);

    // Nor may it be matched by hand.
    expect(fn () => app(MatchByHand::class)->handle($lines[1], [$cheque => Money::ngultrum(1_000)]))
        ->toThrow(fn (FieldError $e) => expect($e->field.'|'.$e->messageKey)->toBe('line|banking.match.before_books'));

    // The books read 249,000 with the cheque not yet presented; the statement 250,000; no difference.
    $done = app(CompleteReconciliation::class)->handle($bank, CarbonImmutable::parse('2026-11-30'));
    expect($done->ledger_balance_amount->equals(Money::ngultrum(249_000)))->toBeTrue()
        ->and($done->uncleared_out_amount->equals(Money::ngultrum(1_000)))->toBeTrue()
        ->and($done->unmatched_in_amount->isZero())->toBeTrue()
        ->and($done->unmatched_out_amount->isZero())->toBeTrue()
        ->and($done->statement_balance_amount->equals(Money::ngultrum(250_000)))->toBeTrue();

    // The statement's own balance as of a day still holds the lines before the books: it is the bank's figure.
    expect(app(ReconciliationReads::class)->statementBalance($bank, CarbonImmutable::parse('2026-10-16'))?->equals(Money::ngultrum(1_000)))->toBeTrue();

    $check = array_values(array_filter(app(BankingCloseChecks::class)->forMonth(CarbonImmutable::parse('2026-11-01')), fn (CloseCheckResult $r): bool => $r->name === BankingCloseChecks::NAME))[0];
    expect($check->passed)->toBeTrue();
});

it('shows lines before the switch-over apart on the Reconcile screen, with no tick and no create links', function (): void {
    ['lines' => $lines] = btbNovember();

    $screen = Livewire::withQueryParams(['from' => '2026-10-01', 'to' => '2026-11-30'])->test(Account::class, ['account' => BankStatements::bank()])
        ->assertSee(__('banking.reconcile.section.before_books'))
        ->assertDontSee(__('banking.reconcile.pick_line', ['date' => '20 Oct 2026', 'description' => 'Cheque paid']));
    $sections = $screen->viewData('sections');
    assert(is_array($sections) && is_array($sections['before_books']) && is_array($sections['unmatched']));
    expect(array_column($sections['before_books'], 'id'))->toBe([$lines[0]->id, $lines[1]->id])
        ->and(array_column($sections['unmatched'], 'id'))->not->toContain($lines[1]->id)
        ->and(array_column($sections['before_books'], 'creates'))->toBe([[], []]);
});
