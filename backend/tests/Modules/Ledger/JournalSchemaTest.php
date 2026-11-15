<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalLine;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * More of the ledger's schema, as sms_app: the posted-account guard's full list, the balance check at the edge of
 * bigint, and the line factory's numbering.
 */

/** A new school's January 2027, current. */
function januaryOfNewBooks(): FiscalPeriod
{
    ActsInSchool::as(School::factory()->create());
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));
    LedgerChart::switchOverOn('2027-01-01');

    return FiscalPeriod::query()->where('starts_on', '2027-01-01')->firstOrFail();
}

it('keeps a posted account\'s money kind and control flag, but not its place, name or code', function (): void {
    $january = januaryOfNewBooks();
    $bank = LedgerAccount::factory()->create(['type' => 'asset', 'money_kind' => MoneyKind::Bank]);
    $other = LedgerAccount::factory()->create(['type' => 'asset']);
    $group = LedgerAccount::factory()->create(['type' => 'asset', 'is_postable' => false]);
    $journal = Journal::factory()->forPeriod($january)->numbered()->create();
    JournalLine::factory()->create(['journal_id' => $journal->id, 'account_id' => $bank->id]);
    JournalLine::factory()->create(['journal_id' => $journal->id, 'account_id' => $other->id, 'debit_amount' => Money::zero(), 'credit_amount' => Money::chhetrum(100)]);

    expectViolation(fn () => $bank->fresh()?->forceFill(['money_kind' => MoneyKind::Cash])->save(), 'ledger_accounts_posted');
    expectViolation(fn () => $bank->fresh()?->forceFill(['money_kind' => null])->save(), 'ledger_accounts_posted');
    expectViolation(fn () => $other->fresh()?->forceFill(['is_control' => true])->save(), 'ledger_accounts_posted');

    // Its parent, name and code may change.
    $bank->fresh()?->forceFill(['parent_id' => $group->id, 'name' => 'Main bank', 'code' => 'B1'])->save();
    expect($bank->fresh()?->only(['parent_id', 'name', 'code']))->toBe(['parent_id' => $group->id, 'name' => 'Main bank', 'code' => 'B1']);
});

it('refuses lines whose sum passes bigint as not adding up', function (): void {
    $january = januaryOfNewBooks();
    [$debit, $credit] = [LedgerAccount::factory()->create(), LedgerAccount::factory()->create()];

    // Two debits of the largest bigint sum past it: the check compares the sums in numeric, so the refusal is the
    // balance check's own, never an overflow.
    expectViolation(function () use ($january, $debit, $credit): void {
        $journal = Journal::factory()->forPeriod($january)->numbered()->create(['total_amount' => Money::chhetrum(PHP_INT_MAX)]);
        JournalLine::factory()->create(['journal_id' => $journal->id, 'account_id' => $debit->id, 'debit_amount' => Money::chhetrum(PHP_INT_MAX)]);
        JournalLine::factory()->create(['journal_id' => $journal->id, 'account_id' => $debit->id, 'debit_amount' => Money::chhetrum(PHP_INT_MAX)]);
        JournalLine::factory()->create(['journal_id' => $journal->id, 'account_id' => $credit->id, 'debit_amount' => Money::zero(), 'credit_amount' => Money::chhetrum(PHP_INT_MAX)]);
        DB::statement('set constraints journal_lines_sum immediate');
    }, 'journal_lines_sum');
});

it('numbers the lines of a batch made at once without a clash', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('a batch of debit lines is kept, unbalanced, to show the line numbering');
    $january = januaryOfNewBooks();
    $journal = Journal::factory()->forPeriod($january)->numbered()->create();

    JournalLine::factory()->count(2)->create(['journal_id' => $journal->id]);
    JournalLine::factory()->create(['journal_id' => $journal->id]);

    expect(JournalLine::query()->where('journal_id', $journal->id)->orderBy('line_no')->pluck('line_no')->all())->toBe([1, 2, 3]);
});
