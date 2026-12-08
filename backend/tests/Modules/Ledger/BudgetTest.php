<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApproveBudget;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\CopyBudget;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\RejectBudget;
use App\Modules\Ledger\Actions\SaveBudget;
use App\Modules\Ledger\Actions\SubmitBudget;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Modules\Ledger\Queries\BudgetReads;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\Budgets;
use Tests\Support\FeeConcessions;
use Tests\Support\LedgerChart;

/*
 * Budgets (design 3.13, 6.3; D49; plan G3, M8): the accountant's budget for a financial year, an amount per income or
 * expense account for the year or by month, submitted to the principal and approved by them, never by anyone who made
 * it. One approved budget a year; an approved budget is frozen; a revision is a new budget the principal approves in
 * place of the one in force.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2027-11-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with its 2027 and 2028 books, its principal, and its accountant signed in.
 *
 * @return array{School, User, User}
 */
function budgetBooks(): array
{
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    booksOf($school);
    app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2028-01-01'));
    ActsInSchool::signedIn($school, $accountant);

    return [$school, $accountant, $principal];
}

/**
 * A budget's lines as [code, month start or null, chhetrum, deduction].
 *
 * @return list<array{string, ?string, int, bool}>
 */
function budgetLines(Budget $budget): array
{
    return array_values($budget->lines()->with(['account', 'period'])->get()
        ->map(fn (BudgetLine $line): array => [$line->account->code, $line->period?->starts_on->toDateString(), $line->amount->chhetrum, $line->is_deduction])
        ->sortBy(fn (array $line): string => $line[0].($line[1] ?? ''))->values()->all());
}

/**
 * The audit actions written about $subjectId, in order.
 *
 * @return list<string>
 */
function budgetAudit(string $subjectId): array
{
    return dbStrings('select action from audit_events where subject_id = ? order by occurred_at, id', [$subjectId]);
}

it('one approved budget per year', function (): void {
    [$school, $accountant, $principal] = budgetBooks();
    $first = Budgets::submitted('First');
    $second = Budgets::submitted('Second');
    $next = app(SubmitBudget::class)->handle(Budgets::save([Budgets::yearly('4010', 1_300_000)], '2028-01-01', 'Budget 2028'));

    ActsInSchool::signedIn($school, $principal);
    app(ApproveBudget::class)->handle($first);
    expect($first->status)->toBe(BudgetStatus::Approved)
        ->and($first->total_amount->equals(Money::ngultrum(1_812_000)))->toBeTrue()
        ->and(budgetAudit($first->id))->toContain('ledger.budget.approved')
        // A second for the same year is refused while the first is in force, and still waits.
        ->and(refusedWith(fn () => app(ApproveBudget::class)->handle($second)))->toBe('form|ledger.budget.already_approved')
        ->and($second->refresh()->status)->toBe(BudgetStatus::Submitted)
        // Another year has its own.
        ->and(app(ApproveBudget::class)->handle($next)->status)->toBe(BudgetStatus::Approved)
        ->and(BudgetReads::approved(Budgets::year())?->id)->toBe($first->id)
        ->and(BudgetReads::approved(Budgets::year('2028-01-01'))?->id)->toBe($next->id);

    // As sms_app: the second cannot be written approved past the Action.
    expect(DB::connection()->getConfig('username'))->toBe('sms_app');
    expectViolation(fn () => DB::table('budgets')->where('id', $second->id)->update(['status' => 'approved', 'decision' => 'approved', 'decided_by_user_id' => $principal->id, 'decided_at' => now()]), 'budgets_one_approved');
    // Nor rejected and then stamped superseded, nor a draft stamped.
    expectViolation(fn () => DB::table('budgets')->where('id', $second->id)->update(['superseded_at' => now()]), 'budgets_superseded_only_approved');
});

it('the maker cannot approve their own budget', function (): void {
    [$school, $accountant, $principal] = budgetBooks();
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);

    // The accountant holds no approval.
    $own = Budgets::submitted();
    expect(refusedWith(fn () => app(ApproveBudget::class)->handle($own)))->toBe('decision|'.ApprovalRefused::PERMISSION)
        ->and(refusedWith(fn () => app(RejectBudget::class)->handle($own, 'No')))->toBe('decision|'.ApprovalRefused::PERMISSION);

    // One holding both roles: never their own as submitter, as author, or as an editor someone else submitted.
    ActsInSchool::signedIn($school, $both);
    $submitted = Budgets::submitted('Submitted by both');
    $authored = Budgets::usual('Written by both');
    $edited = (function () use ($school, $accountant, $both): Budget {
        ActsInSchool::signedIn($school, $accountant);
        $budget = Budgets::usual('Edited by both');
        ActsInSchool::signedIn($school, $both);
        $budget = Budgets::save([Budgets::yearly('4010', 900_000)], name: 'Edited by both', budget: $budget);
        ActsInSchool::signedIn($school, $accountant);

        return Budgets::save([Budgets::yearly('4010', 900_000)], name: 'Edited by both', budget: $budget);
    })();
    ActsInSchool::signedIn($school, $accountant);
    app(SubmitBudget::class)->handle($authored);
    app(SubmitBudget::class)->handle($edited);
    expect([$edited->created_by_user_id, $edited->updated_by_user_id, $edited->editor_user_ids, $edited->submitted_by_user_id])->toBe([$accountant->id, $accountant->id, [$accountant->id, $both->id], $accountant->id]);

    ActsInSchool::signedIn($school, $both);
    foreach ([$submitted, $authored, $edited] as $budget) {
        expect(refusedWith(fn () => app(ApproveBudget::class)->handle($budget)))->toBe('decision|'.ApprovalRefused::MAKER)
            ->and(refusedWith(fn () => app(ApproveBudget::class)->handle($budget, replace: true)))->toBe('decision|'.ApprovalRefused::MAKER)
            ->and(refusedWith(fn () => app(RejectBudget::class)->handle($budget, 'No')))->toBe('decision|'.ApprovalRefused::MAKER);
    }
    // Their waiting list never holds one they made; it holds the accountant's own.
    expect(BudgetReads::waiting()->pluck('id')->all())->toBe([$own->id]);

    // As sms_app: once submitted, the makers are fixed.
    expectViolation(fn () => DB::table('budgets')->where('id', $edited->id)->update(['editor_user_ids' => json_encode([$accountant->id])]), 'budgets_editors');

    // The principal, who made none of them, decides; a second click finds it decided.
    ActsInSchool::signedIn($school, $principal);
    expect(BudgetReads::waiting()->count())->toBe(4);
    app(ApproveBudget::class)->handle($edited);
    expect($edited->status)->toBe(BudgetStatus::Approved)
        ->and($edited->decided_by_user_id)->toBe($principal->id)
        ->and(refusedWith(fn () => app(ApproveBudget::class)->handle($edited)))->toBe('decision|ledger.budget.not_submitted')
        ->and(refusedWith(fn () => app(RejectBudget::class)->handle($submitted, ' ')))->toBe('reason|ledger.budget.decision_reason_required');
    app(RejectBudget::class)->handle($submitted, 'Fees are too high');
    expect([$submitted->status, $submitted->decision_reason])->toBe([BudgetStatus::Rejected, 'Fees are too high'])
        ->and(budgetAudit($submitted->id))->toContain('ledger.budget.rejected');
});

it('an approved budget cannot be changed', function (): void {
    [$school, $accountant, $principal] = budgetBooks();
    $budget = Budgets::submitted();
    $line = $budget->lines()->firstOrFail();

    // Waiting for the principal it is held already: the Action says so, and so does the database.
    expect(refusedWith(fn () => Budgets::save([Budgets::yearly('4010', 1)], budget: $budget)))->toBe('form|ledger.budget.not_a_draft')
        ->and(refusedWith(fn () => app(SubmitBudget::class)->handle($budget)))->toBe('form|ledger.budget.not_a_draft');
    expect(DB::connection()->getConfig('username'))->toBe('sms_app');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['name' => 'Changed while waiting']), 'budgets_freeze');
    expectViolation(fn () => DB::table('budget_lines')->where('id', $line->id)->update(['amount' => 1]), 'budget_lines_draft');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['total_amount' => 1]), 'budgets_freeze');
    expectViolation(fn () => BudgetLine::factory()->create(['budget_id' => $budget->id, 'account_id' => LedgerChart::account('5220')->id]), 'budget_lines_draft');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['status' => 'draft']), 'budgets_status_as_decided');

    ActsInSchool::signedIn($school, $principal);
    app(ApproveBudget::class)->handle($budget);
    ActsInSchool::signedIn($school, $accountant);

    expect(refusedWith(fn () => Budgets::save([Budgets::yearly('4010', 1)], budget: $budget)))->toBe('form|ledger.budget.not_a_draft');
    // As sms_app: the budget and its lines are frozen whole; only superseded_at is set, once.
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['name' => 'Changed']), 'budgets_freeze');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['total_amount' => 1]), 'budgets_decided');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['status' => 'rejected']), 'budgets_status_as_decided');
    expectViolation(fn () => DB::table('budget_lines')->where('id', $line->id)->update(['amount' => 1]), 'budget_lines_draft');
    expectViolation(fn () => DB::table('budget_lines')->where('id', $line->id)->delete(), 'budget_lines_draft');
    expectViolation(fn () => BudgetLine::factory()->create(['budget_id' => $budget->id, 'account_id' => LedgerChart::account('5220')->id]), 'budget_lines_draft');
    expect(fn () => DB::transaction(fn () => DB::table('budgets')->where('id', $budget->id)->delete()))->toThrow(QueryException::class, 'permission denied');

    DB::table('budgets')->where('id', $budget->id)->update(['superseded_at' => now()]);
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['superseded_at' => now()->addDay()]), 'budgets_freeze');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['superseded_at' => null]), 'budgets_freeze');
});

it('a revised budget replaces the approved one only when the principal approves it', function (): void {
    [$school, $accountant, $principal] = budgetBooks();
    $first = Budgets::submitted('Budget 2027');
    ActsInSchool::signedIn($school, $principal);
    app(ApproveBudget::class)->handle($first);

    // The accountant revises it: a copy of the approved budget, changed and submitted. The first stays in force.
    ActsInSchool::signedIn($school, $accountant);
    $revision = app(CopyBudget::class)->handle($first);
    expect([$revision->status, $revision->name, $revision->fiscal_year_id])->toBe([BudgetStatus::Draft, 'Budget 2027', $first->fiscal_year_id])
        ->and(budgetLines($revision))->toBe(budgetLines($first));
    $revision = Budgets::save([Budgets::yearly('4010', 1_250_000), Budgets::yearly('5010', 600_000)], name: 'Budget 2027 revised', budget: $revision);
    app(SubmitBudget::class)->handle($revision);
    expect(BudgetReads::approved(Budgets::year())?->id)->toBe($first->id);

    // Approved without saying it replaces: refused. Rejected: the first stays.
    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(ApproveBudget::class)->handle($revision)))->toBe('form|ledger.budget.already_approved')
        ->and(BudgetReads::approved(Budgets::year())?->id)->toBe($first->id);

    // Approved in place of the first: the first gains only superseded_at; the revision is the year's budget.
    app(ApproveBudget::class)->handle($revision, replace: true);
    $first->refresh();
    expect($revision->status)->toBe(BudgetStatus::Approved)
        ->and([$first->status, $first->superseded_at?->toDateTimeString()])->toBe([BudgetStatus::Approved, '2027-11-20 10:00:00'])
        ->and(BudgetReads::approved(Budgets::year())?->id)->toBe($revision->id)
        ->and(BudgetReads::byAccountAndMonth(Budgets::year())[LedgerChart::account('4010')->id][Budgets::month('2027-03')->id]->chhetrum)->toBe(10_416_666)
        ->and(dbStrings("select coalesce(reason, '') from audit_events where subject_id = ? and action = 'ledger.budget.updated'", [$first->id]))->toBe([__('ledger.budget.superseded_by', ['name' => 'Budget 2027 revised'])])
        ->and(budgetAudit($revision->id))->toContain('ledger.budget.approved');

    // A rejected revision leaves the one in force as it is.
    ActsInSchool::signedIn($school, $accountant);
    $third = app(CopyBudget::class)->handle($revision);
    app(SubmitBudget::class)->handle($third);
    ActsInSchool::signedIn($school, $principal);
    app(RejectBudget::class)->handle($third, 'Not now');
    expect(BudgetReads::approved(Budgets::year())?->id)->toBe($revision->id);

    // Replacing where the year has none approves it, as a first budget.
    ActsInSchool::signedIn($school, $accountant);
    $next = app(SubmitBudget::class)->handle(Budgets::save([Budgets::yearly('4010', 1)], '2028-01-01', 'Budget 2028'));
    ActsInSchool::signedIn($school, $principal);
    expect(app(ApproveBudget::class)->handle($next, replace: true)->status)->toBe(BudgetStatus::Approved);
});

it('an account cannot have a yearly line and monthly lines together', function (): void {
    budgetBooks();

    expect(refusedWith(fn () => Budgets::save([Budgets::yearly('5120', 12_000), Budgets::monthly('5120', '2027-03', 1_000)])))->toBe('lines|ledger.budget.yearly_and_monthly')
        ->and(refusedWith(fn () => Budgets::save([Budgets::yearly('5120', 12_000), Budgets::yearly('5120', 1_000)])))->toBe('lines|ledger.budget.line_twice')
        ->and(refusedWith(fn () => Budgets::save([Budgets::monthly('5120', '2027-03', 1_000), Budgets::monthly('5120', '2027-03', 2_000)])))->toBe('lines|ledger.budget.line_twice');

    // The rest of what a line must be.
    expect(refusedWith(fn () => Budgets::save([])))->toBe('lines|ledger.budget.no_lines')
        ->and(refusedWith(fn () => Budgets::save([Budgets::yearly('5120', 0)])))->toBe('lines|ledger.budget.amount_zero')
        ->and(refusedWith(fn () => Budgets::save([Budgets::yearly('1100', 1_000)])))->toBe('lines|ledger.budget.account_invalid')
        ->and(refusedWith(fn () => Budgets::save([Budgets::yearly('5000', 1_000)])))->toBe('lines|ledger.budget.account_invalid')
        ->and(refusedWith(fn () => Budgets::save([['account_id' => (string) Str::uuid7(), 'fiscal_period_id' => null, 'amount' => Money::ngultrum(1)]])))->toBe('lines|ledger.budget.account_invalid')
        ->and(refusedWith(fn () => Budgets::save([Budgets::monthly('5120', '2028-03', 1_000)])))->toBe('lines|ledger.budget.month_invalid')
        ->and(refusedWith(fn () => Budgets::save([Budgets::yearly('5120', 1_000)], name: ' ')))->toBe('name|ledger.budget.name_required')
        ->and(refusedWith(fn () => app(SaveBudget::class)->handle(null, (string) Str::uuid7(), 'Budget', [Budgets::yearly('5120', 1_000)])))->toBe('fiscal_year_id|ledger.budget.year_invalid')
        ->and(Budget::query()->count())->toBe(0);

    // A deduction (fee concessions) is typed below nothing and kept as one; the total counts its size.
    $budget = Budgets::save([Budgets::yearly('4010', 1_000_000), ['account_id' => LedgerChart::account('4100')->id, 'fiscal_period_id' => null, 'amount' => Money::ngultrum(-50_000)], Budgets::monthly('5120', '2027-03', 1_000), Budgets::monthly('5120', '2027-04', 2_000)]);
    expect(budgetLines($budget))->toBe([['4010', null, 100_000_000, false], ['4100', null, 5_000_000, true], ['5120', '2027-03-01', 100_000, false], ['5120', '2027-04-01', 200_000, false]])
        ->and($budget->total_amount->chhetrum)->toBe(105_300_000)
        ->and(BudgetReads::byAccountAndMonth(Budgets::year()))->toBe([]);

    // The save's own queued checks run now, as its commit would: each refusal at commit below is then the write's own,
    // not a check the save queued (which would refuse the same state and hide a write that queues none).
    runDeferredChecks();

    // As sms_app: the database refuses the same, past the Action.
    $open = $budget->lines()->whereNull('fiscal_period_id')->firstOrFail();
    $monthly = fn (string $month): array => ['budget_id' => $budget->id, 'account_id' => LedgerChart::account('5120')->id, 'fiscal_period_id' => Budgets::month($month)->id, 'amount' => Money::chhetrum(5)];
    expectViolation(fn () => BudgetLine::factory()->create(['budget_id' => $budget->id, 'account_id' => LedgerChart::account('5120')->id, 'fiscal_period_id' => null]), 'budget_lines_yearly_or_monthly');
    expectViolation(fn () => BudgetLine::factory()->create(['budget_id' => $budget->id, 'account_id' => $open->account_id, 'fiscal_period_id' => Budgets::month('2027-05')->id]), 'budget_lines_yearly_or_monthly');
    expectViolation(fn () => BudgetLine::factory()->create($monthly('2027-03')), 'budget_lines_once');
    expectViolation(fn () => BudgetLine::factory()->create(['budget_id' => $budget->id, 'account_id' => $open->account_id, 'fiscal_period_id' => null]), 'budget_lines_yearly_once');
    expectViolation(fn () => BudgetLine::factory()->create($monthly('2028-03')), 'budget_lines_same_year');
    expectViolation(fn () => BudgetLine::factory()->create(['budget_id' => $budget->id, 'account_id' => LedgerChart::account('1100')->id]), 'budget_lines_income_or_expense');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['fiscal_year_id' => Budgets::year('2028-01-01')->id]), 'budgets_lines_same_year', atCommit: true);
    expectViolation(function () use ($budget, $monthly): void {
        DB::table('budgets')->where('id', $budget->id)->update(['total_amount' => 1]);
        BudgetLine::factory()->create($monthly('2027-06'));
    }, 'budget_lines_sum', atCommit: true);
});

it('keeps a draft budget\'s total equal to its lines at commit, whatever writes it', function (): void {
    [$school, $accountant, $principal] = budgetBooks();
    $budget = Budgets::usual();
    $line = $budget->lines()->whereNull('fiscal_period_id')->orderBy('amount')->firstOrFail();
    expect(DB::connection()->getConfig('username'))->toBe('sms_app');
    // The save's own checks run now, as its commit would: what follows is checked as later writes to a saved draft.
    runDeferredChecks();

    // As sms_app, on a draft (its lines still open to change): each raw write that leaves the total apart from the
    // lines is refused at commit, so a submitted budget's total is always its lines' sum.
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['total_amount' => 1]), 'budget_lines_sum', atCommit: true);
    expectViolation(fn () => DB::table('budget_lines')->where('id', $line->id)->update(['amount' => 1]), 'budget_lines_sum', atCommit: true);
    expectViolation(fn () => DB::table('budget_lines')->where('id', $line->id)->delete(), 'budget_lines_sum', atCommit: true);
    // Every line gone: too few lines.
    expectViolation(fn () => DB::table('budget_lines')->where('budget_id', $budget->id)->delete(), 'budget_lines_sum_count', atCommit: true);

    // A write that keeps them together goes through.
    DB::transaction(function () use ($budget, $line): void {
        DB::table('budget_lines')->where('id', $line->id)->update(['amount' => $line->amount->plus(Money::chhetrum(5))->chhetrum]);
        DB::table('budgets')->where('id', $budget->id)->update(['total_amount' => $budget->total_amount->plus(Money::chhetrum(5))->chhetrum]);
        runDeferredChecks();
    });

    // SaveBudget's own edit (every line rewritten, the total with them) still passes, then submits and is approved.
    Budgets::save([Budgets::yearly('4010', 900_000), Budgets::monthly('5120', '2027-05', 3_000)], budget: $budget->refresh());
    runDeferredChecks();
    app(SubmitBudget::class)->handle($budget);
    ActsInSchool::signedIn($school, $principal);
    app(ApproveBudget::class)->handle($budget);
    runDeferredChecks();
    expect($budget->refresh()->total_amount->formatShort())->toBe('903,000');
});

it('a yearly line spreads evenly with the remainder last', function (): void {
    [$school, $accountant, $principal] = budgetBooks();
    $budget = app(SubmitBudget::class)->handle(Budgets::save([
        Budgets::yearly('4010', 100_000),
        ['account_id' => LedgerChart::account('4100')->id, 'fiscal_period_id' => null, 'amount' => Money::chhetrum(-1_200)],
        Budgets::monthly('5120', '2027-03', 1_000),
        Budgets::monthly('5120', '2027-12', 2_500),
    ]));
    ActsInSchool::signedIn($school, $principal);
    app(ApproveBudget::class)->handle($budget);

    $months = Budgets::monthIds();
    $read = BudgetReads::byAccountAndMonth(Budgets::year());
    $of = fn (string $code): array => array_map(fn (string $month): ?int => ($read[LedgerChart::account($code)->id][$month] ?? null)?->chhetrum, $months);

    expect($of('4010'))->toBe([...array_fill(0, 11, 833_333), 833_337])
        ->and($of('4100'))->toBe(array_fill(0, 12, -100))
        ->and($of('5120'))->toBe([null, null, 100_000, null, null, null, null, null, null, null, null, 250_000])
        ->and(array_keys($read))->toEqualCanonicalizing([LedgerChart::account('4010')->id, LedgerChart::account('4100')->id, LedgerChart::account('5120')->id])
        // A year with no approved budget has none.
        ->and(BudgetReads::byAccountAndMonth(Budgets::year('2028-01-01')))->toBe([]);
});

it('a rejected budget is final and is corrected by a copy that keeps its makers', function (): void {
    [$school, $accountant, $principal] = budgetBooks();
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $budget = Budgets::usual();
    ActsInSchool::signedIn($school, $both);
    $budget = Budgets::save([Budgets::yearly('4010', 1_100_000)], budget: $budget);
    ActsInSchool::signedIn($school, $accountant);
    app(SubmitBudget::class)->handle($budget);
    expect(refusedWith(fn () => app(CopyBudget::class)->handle($budget)))->toBe('form|ledger.budget.copy_decided_only');

    ActsInSchool::signedIn($school, $principal);
    app(RejectBudget::class)->handle($budget, 'Too low');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['name' => 'Fixed']), 'budgets_freeze');
    expectViolation(fn () => DB::table('budgets')->where('id', $budget->id)->update(['status' => 'draft']), 'budgets_status_as_decided');

    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => Budgets::save([Budgets::yearly('4010', 1)], budget: $budget)))->toBe('form|ledger.budget.not_a_draft');
    $copy = app(CopyBudget::class)->handle($budget);
    expect(budgetLines($copy))->toBe(budgetLines($budget))
        ->and($copy->total_amount->equals($budget->total_amount))->toBeTrue()
        ->and($copy->makers())->toEqualCanonicalizing([$accountant->id, $both->id]);
    app(SubmitBudget::class)->handle($copy);
    ActsInSchool::signedIn($school, $both);
    expect(refusedWith(fn () => app(ApproveBudget::class)->handle($copy)))->toBe('decision|'.ApprovalRefused::MAKER);
});

it('refuses at approval an account that stopped taking postings after submit', function (): void {
    [$school, , $principal] = budgetBooks();
    $budget = app(SubmitBudget::class)->handle(Budgets::save([Budgets::yearly('5220', 10_000)]));
    app(ArchiveAccount::class)->handle(LedgerChart::account('5220'));

    ActsInSchool::signedIn($school, $principal);
    expect(refusedWith(fn () => app(ApproveBudget::class)->handle($budget)))->toBe('lines|ledger.budget.account_not_postable')
        ->and($budget->refresh()->status)->toBe(BudgetStatus::Submitted);
});

it('makes a factory budget with lines that add up to its total', function (): void {
    budgetBooks();
    $budget = Budget::factory()->create(['fiscal_year_id' => Budgets::year()->id]);
    runDeferredChecks();

    expect($budget->lines()->count())->toBe(1)
        ->and(Money::sum($budget->lines()->get()->map(fn (BudgetLine $line): Money => $line->amount)->all())->equals($budget->total_amount))->toBeTrue();
    // A line made on its own brings a budget of its size.
    $line = BudgetLine::factory()->create();
    runDeferredChecks();
    expect($line->budget->total_amount->equals($line->amount))->toBeTrue()
        ->and($line->budget->lines()->count())->toBe(1);
});

it('makes a factory budget in another status as the Actions do: a draft with its line, then moved on (wave A re-review m2)', function (): void {
    [, $accountant] = budgetBooks();
    // The database takes lines only on a draft, so the factory adds the line first and then moves the budget on.
    $budget = Budget::factory()->create([
        'fiscal_year_id' => Budgets::year()->id, 'status' => BudgetStatus::Submitted,
        'submitted_by_user_id' => $accountant->id, 'submitted_at' => now(),
    ]);

    $stored = $budget->fresh() ?? throw new LogicException('No budget.');
    expect($stored->status)->toBe(BudgetStatus::Submitted)
        ->and($stored->submitted_by_user_id)->toBe($accountant->id)
        ->and((int) $stored->lines()->sum('amount'))->toBe($stored->total_amount->chhetrum);
});

it('refuses at submit an account that no longer takes postings', function (): void {
    budgetBooks();
    $budget = Budgets::save([Budgets::yearly('5220', 10_000)]);
    app(ArchiveAccount::class)->handle(LedgerChart::account('5220'));

    expect(refusedWith(fn () => app(SubmitBudget::class)->handle($budget)))->toBe('lines|ledger.budget.account_not_postable')
        ->and($budget->refresh()->status)->toBe(BudgetStatus::Draft);
});
