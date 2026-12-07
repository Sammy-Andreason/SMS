<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\CompleteReconciliation;
use App\Modules\Banking\Actions\MatchByHand;
use App\Modules\Banking\Actions\SetLineAside;
use App\Modules\Banking\Actions\VoidLineSetAside;
use App\Modules\Banking\Ledger\BankingCloseChecks;
use App\Modules\Banking\Livewire\Reconcile\Account;
use App\Modules\Banking\Models\BankLineSetAside;
use App\Modules\Banking\Models\BankReconciliation;
use App\Modules\Banking\Models\BankStatementLine;
use App\Modules\Banking\Queries\MatchReads;
use App\Modules\Banking\Queries\ReconciliationReads;
use App\Modules\Banking\Reports\UnmatchedItems;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\BankMatches;
use Tests\Support\BankStatements;
use Tests\Support\LedgerChart;
use Tests\Support\LockOrder;

/*
 * Setting a statement line aside (Phase F review I-4, ruling; revisits F2's I2): a line that should not be there (a
 * line doubled by an overlapping import) is set aside with a reason by whoever reconciles, under the bank's lock, and
 * only while nothing is matched to it. It is then out of matching, of the unmatched reads and of the figures, and the
 * unmatched items report lists it. Undoing it is a void, with a reason. Nothing is deleted.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-05 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The refusal $run throws, as `field|key`; '' when none. */
function saRefusal(Closure $run): string
{
    try {
        $run();
    } catch (FieldError $e) {
        return $e->field.'|'.$e->messageKey;
    }

    return '';
}

/**
 * November on the bank 1100: Nu. 250,000 banked on 2 Nov, on a statement of 1 to 15 Nov (matched), and the same deposit
 * again on an overlapping statement of 1 to 30 Nov, read differently (a doubled line).
 *
 * @return array{school: School, line: BankStatementLine, twin: BankStatementLine}
 */
function saNovember(): array
{
    [$school] = Banking::books();
    $deposit = Banking::transfer('1010', '1100', 250_000, on: '2026-11-02');
    [, [$line]] = BankMatches::statement('2026-11-01', '2026-11-15', 250_000, [[250_000, 0, '2026-11-03']]);
    [, [$twin]] = BankMatches::statement('2026-11-01', '2026-11-30', 250_000, [[250_000, 0, '2026-11-03', 'FT 1']]);
    app(MatchByHand::class)->handle($line, [BankMatches::ledgerLine($deposit->id)->id => Money::ngultrum(250_000)]);

    return ['school' => $school, 'line' => $line, 'twin' => $twin];
}

function saComplete(): BankReconciliation
{
    return app(CompleteReconciliation::class)->handle(BankStatements::bank(), CarbonImmutable::parse('2026-11-30'));
}

function saCloseCheck(): CloseCheckResult
{
    return array_values(array_filter(app(BankingCloseChecks::class)->forMonth(CarbonImmutable::parse('2026-11-01')), fn (CloseCheckResult $r): bool => $r->name === BankingCloseChecks::NAME))[0];
}

it('a doubled line set aside leaves matching, the unmatched reads and the figures, and the month completes', function (): void {
    ['line' => $line, 'twin' => $twin] = saNovember();
    $bank = BankStatements::bank();
    expect(saRefusal(fn () => saComplete()))->toBe('form|banking.reconcile.unmatched');

    $aside = app(SetLineAside::class)->handle($twin, 'Imported twice: the overlap was ticked by mistake');

    expect($aside->bank_statement_line_id)->toBe($twin->id)
        ->and($aside->bank_account_id)->toBe($bank->id)
        ->and($aside->reason)->toBe('Imported twice: the overlap was ticked by mistake')
        ->and($aside->set_aside_by_user_id)->toBe(auth()->id())
        ->and(AuditEvent::query()->where('action', SetLineAside::AUDIT)->sole()->reason)->toBe('Imported twice: the overlap was ticked by mistake')
        ->and(app(MatchReads::class)->unmatchedCount($bank))->toBe(0)
        ->and(app(ReconciliationReads::class)->items($bank, CarbonImmutable::parse('2026-11-30'))['unmatched'])->toBe([]);

    // It cannot be matched while set aside.
    $other = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 250_000, on: '2026-11-04')->id)->id;
    expect(saRefusal(fn () => app(MatchByHand::class)->handle($twin, [$other => Money::ngultrum(250_000)])))->toBe('line|banking.match.set_aside');

    // The books read 500,000 with the second deposit not yet on the statement; the statement 250,000; no difference.
    $done = saComplete();
    expect($done->difference_amount->isZero())->toBeTrue()
        ->and($done->uncleared_in_amount->equals(Money::ngultrum(250_000)))->toBeTrue()
        ->and($done->unmatched_in_amount->isZero())->toBeTrue()
        ->and(app(MatchReads::class)->standing($line->id, BankMatches::ledgerLines()[0]->id))->toBeTrue();
});

it('lists the lines set aside on the unmatched items report', function (): void {
    ['twin' => $twin] = saNovember();
    app(SetLineAside::class)->handle($twin, 'Imported twice');

    $rows = iterator_to_array(app(UnmatchedItems::class)->rows(['account' => BankStatements::bank()->ledger_account_id, 'as_of' => '2026-11-30']), false);
    expect(array_column($rows, 'side'))->toBe([__('banking.reports.side.set_aside')])
        ->and($rows[0]['description'])->toBe(__('banking.reports.set_aside_description', ['description' => 'Deposit', 'reason' => 'Imported twice']))
        ->and($rows[0]['money_in'])->toEqual(Money::ngultrum(250_000));
});

it('refuses without a reason, while the line is matched, twice, and to anyone who may not reconcile', function (): void {
    ['school' => $school, 'line' => $line, 'twin' => $twin] = saNovember();

    expect(saRefusal(fn () => app(SetLineAside::class)->handle($twin, '  ')))->toBe('reason|banking.set_aside.reason_required')
        ->and(saRefusal(fn () => app(SetLineAside::class)->handle($line, 'Not ours')))->toBe('line|banking.set_aside.matched');
    app(SetLineAside::class)->handle($twin, 'Imported twice');
    expect(saRefusal(fn () => app(SetLineAside::class)->handle($twin, 'Again')))->toBe('line|banking.set_aside.already');

    foreach ([Role::Principal, Role::SchoolAdmin] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => app(SetLineAside::class)->handle($line, 'No'))->toThrow(AuthorizationException::class)
            ->and(fn () => app(VoidLineSetAside::class)->handle(BankLineSetAside::query()->sole(), 'No'))->toThrow(AuthorizationException::class);
    }
});

it('undoing it is a void with a reason: the line is back, and a reconciliation that left it out is in doubt', function (): void {
    ['twin' => $twin] = saNovember();
    $aside = app(SetLineAside::class)->handle($twin, 'Imported twice');
    $done = saComplete();
    expect(saCloseCheck()->passed)->toBeTrue();

    Carbon::setTestNow(Carbon::now()->addMinute());
    expect(saRefusal(fn () => app(VoidLineSetAside::class)->handle($aside, '')))->toBe('reason|banking.set_aside.void.reason_required');
    app(VoidLineSetAside::class)->handle($aside, 'It was a real deposit');

    expect($aside->refresh()->voided_at)->not->toBeNull()
        ->and($aside->void_reason)->toBe('It was a real deposit')
        ->and(AuditEvent::query()->where('action', VoidLineSetAside::AUDIT)->sole()->reason)->toBe('It was a real deposit')
        ->and(app(MatchReads::class)->unmatchedCount(BankStatements::bank()))->toBe(1)
        ->and(app(MatchReads::class)->inDoubt($done))->toBeTrue()
        ->and(saCloseCheck()->passed)->toBeFalse()
        ->and(saRefusal(fn () => app(VoidLineSetAside::class)->handle($aside, 'Again')))->toBe('aside|banking.set_aside.void.already_voided');

    // Set aside again (a new fact): the statement as of the day is what was reconciled, so it is sound again.
    app(SetLineAside::class)->handle($twin, 'Imported twice after all');
    expect(app(MatchReads::class)->inDoubt($done))->toBeFalse()
        ->and(saCloseCheck()->passed)->toBeTrue()
        ->and(BankLineSetAside::query()->count())->toBe(2);
});

it('leaves a line set aside out of the statement balance between statement ends (re-review minor 1)', function (): void {
    ['twin' => $twin] = saNovember();
    $reads = app(ReconciliationReads::class);
    $tenth = CarbonImmutable::parse('2026-11-10');
    // Before any statement ends: the first statement's opening balance plus the lines to the day, the twin counted twice.
    expect($reads->statementBalance(BankStatements::bank(), $tenth)?->equals(Money::ngultrum(500_000)))->toBeTrue();

    app(SetLineAside::class)->handle($twin, 'Imported twice');

    expect($reads->statementBalance(BankStatements::bank(), $tenth)?->equals(Money::ngultrum(250_000)))->toBeTrue();
});

it('counts a bank whose only lines in the month are set aside as used, so the close asks for its reconciliation (re-review minor 6)', function (): void {
    Banking::books();
    [, [$charge]] = BankMatches::statement('2026-11-01', '2026-11-30', -50, [[0, 50, '2026-11-10']]);
    app(SetLineAside::class)->handle($charge, 'Not ours');

    $check = saCloseCheck();
    expect($check->passed)->toBeFalse()
        ->and($check->message)->toContain(__('banking.close.not_reconciled', ['account' => LedgerChart::account('1100')->name, 'day' => '30 Nov 2026']));
});

it('takes the bank\'s details row to set aside, and the set-aside row then the bank\'s to undo it', function (): void {
    ['twin' => $twin] = saNovember();

    expect(LockOrder::record(fn () => app(SetLineAside::class)->handle($twin, 'Imported twice')))->toBe(['bank_accounts update']);
    $aside = BankLineSetAside::query()->sole();
    expect(LockOrder::record(fn () => app(VoidLineSetAside::class)->handle($aside, 'Real after all')))->toBe(['bank_line_set_asides update', 'bank_accounts update']);
});

it('a line set aside cannot be changed or removed, and only one stands per line', function (): void {
    ['twin' => $twin] = saNovember();
    $aside = app(SetLineAside::class)->handle($twin, 'Imported twice');

    expect(fn () => DB::transaction(fn () => DB::table('bank_line_set_asides')->where('id', $aside->id)->update(['reason' => 'Other'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('bank_line_set_asides')->where('id', $aside->id)->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('bank_line_set_asides')->insert([
            'id' => (string) Str::uuid7(), 'school_id' => $aside->school_id, 'bank_statement_line_id' => $twin->id, 'bank_account_id' => $aside->bank_account_id,
            'reason' => 'Again', 'set_aside_by_user_id' => auth()->id(), 'set_aside_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ])))->toThrow(QueryException::class);
});

it('a line set aside is refused a match by the database too, whatever writes it (wave C item 6)', function (): void {
    ['twin' => $twin] = saNovember();
    $other = BankMatches::ledgerLine(Banking::transfer('1010', '1100', 250_000, on: '2026-11-03')->id)->id;
    $aside = app(SetLineAside::class)->handle($twin, 'Imported twice');

    expectViolation(fn () => BankMatches::raw($twin, $other, 250_000), 'bank_matches_within_set_aside');

    // Put back, it may be matched again.
    app(VoidLineSetAside::class)->handle($aside, 'Real after all');
    BankMatches::raw($twin, $other, 250_000);
    expect(DB::table('bank_matches')->where('bank_statement_line_id', $twin->id)->whereNull('voided_at')->count())->toBe(1);
});

it('sets a line aside and undoes it from the Reconcile screen', function (): void {
    ['school' => $school, 'line' => $line, 'twin' => $twin] = saNovember();
    $screen = Livewire::withQueryParams(['from' => '2026-11-01', 'to' => '2026-11-30'])->test(Account::class, ['account' => BankStatements::bank()]);

    $screen->call('askSetAside', $twin->id)->assertSet('asking', 'set_aside');
    $screen->call('setAside')->assertHasErrors('reason');
    $screen->set('reason', 'Imported twice')->call('setAside');
    $screen->assertHasNoErrors();
    $screen->assertSet('asking', '');
    $aside = BankLineSetAside::query()->sole();
    $sections = $screen->viewData('sections');
    assert(is_array($sections) && is_array($sections['set_aside']) && is_array($sections['unmatched']));
    expect(array_column($sections['set_aside'], 'id'))->toBe([$twin->id])
        ->and(array_column($sections['unmatched'], 'id'))->toBe([]);
    $screen->assertSee('Imported twice');

    $screen->call('askUndoSetAside', $aside->id)->assertSet('asking', 'undo_set_aside')
        ->set('reason', 'Real after all')->call('undoSetAside')->assertHasNoErrors();
    expect($aside->refresh()->voided_at)->not->toBeNull();

    // A line with a match is not offered; a reader may do neither.
    $screen->call('askSetAside', $line->id)->assertForbidden();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    Livewire::withQueryParams(['from' => '2026-11-01', 'to' => '2026-11-30'])->test(Account::class, ['account' => BankStatements::bank()])
        ->call('askSetAside', $twin->id)->assertForbidden();
});
