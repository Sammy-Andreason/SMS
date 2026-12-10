<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ApproveBudget;
use App\Modules\Ledger\Actions\RejectBudget;
use App\Modules\Ledger\Actions\SubmitBudget;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Livewire\Approvals\Budgets as BudgetApprovals;
use App\Modules\Ledger\Livewire\Budgets\Form as BudgetForm;
use App\Modules\Ledger\Livewire\Budgets\Index as BudgetIndex;
use App\Modules\Ledger\Livewire\Reports;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\BudgetLine;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Queries\BudgetReads;
use App\Modules\Ledger\Reports\BudgetAgainstActual;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Budgets;
use Tests\Support\LedgerChart;
use Tests\Support\RouteWalker;
use Tests\Support\ScreenPermissions;

/*
 * The budget screens (design 7.2, 3.13; D49; plan G3): the budgets by year and status, the grid of accounts by the
 * year or its twelve months with row and column totals, Submit, and the principal's approvals (approve, approve in
 * place of the budget in force, reject with a reason). The accountant's (ledger.budget.manage); the approvals the
 * principal's (ledger.budget.approve); never a facilitator's.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-20 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with its 2026 books and the ledger on, its principal, and its accountant signed in.
 *
 * @return array{School, User, User}
 */
function budgetScreens(): array
{
    $school = School::factory()->create();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $accountant = feesBooksOf($school);

    return [$school, $accountant, $principal];
}

/**
 * The routes of $user's nav in $school.
 *
 * @return list<string>
 */
function budgetNav(School $school, User $user): array
{
    return ScreenPermissions::navRoutes($school, $user);
}

/** A 2026 budget of fees and salaries for the year, saved by whoever is signed in. */
function screenBudget(string $name = 'Budget 2026'): Budget
{
    return Budgets::save([Budgets::yearly('4010', 1_200_000), Budgets::yearly('5010', 600_000)], '2026-01-01', $name);
}

it('shows the budgets to the accountant and their approvals to the principal, and to no one else', function (): void {
    [$school, $accountant, $principal] = budgetScreens();
    $budget = screenBudget();
    ActsInSchool::none();

    $pages = ['books/budgets', 'books/budgets/new', "books/budgets/{$budget->id}/edit"];
    $approvals = 'books/approvals/budgets';
    foreach ($pages as $path) {
        http()->actingAs($accountant)->get("/s/{$school->slug}/{$path}")->assertOk();
    }
    http()->actingAs($accountant)->get("/s/{$school->slug}/{$approvals}")->assertForbidden();
    http()->actingAs($principal)->get("/s/{$school->slug}/{$approvals}")->assertOk();
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator] as $role) {
        $user = $role === Role::Principal ? $principal : ActsInSchool::userWithRole($school, $role);
        foreach ($pages as $path) {
            http()->actingAs($user)->get("/s/{$school->slug}/{$path}")->assertForbidden();
        }
        if ($role !== Role::Principal) {
            http()->actingAs($user)->get("/s/{$school->slug}/{$approvals}")->assertForbidden();
        }
    }

    // The nav: Budgets for the accountant, Budget approvals for the principal.
    expect(budgetNav($school, $accountant))->toContain('ledger.budgets');
    expect(budgetNav($school, $accountant))->not->toContain('ledger.approvals.budgets');
    expect(budgetNav($school, $principal))->toContain('ledger.approvals.budgets');
    expect(budgetNav($school, $principal))->not->toContain('ledger.budgets');
});

it('saves the grid by the year or by month, with row and column totals, and submits it', function (): void {
    [$school, $accountant] = budgetScreens();
    $year = Budgets::year('2026-01-01');
    $fees = LedgerChart::account('4010')->id;
    $stationery = LedgerChart::account('5120')->id;
    $march = 'm3';
    $april = 'm4';

    $form = Livewire::test(BudgetForm::class)->assertOk()
        ->assertSet('budgetYear', $year->id)
        ->set('name', 'Budget 2026')
        ->set("cells.{$fees}.year", '1,200,000')
        ->set("cells.{$stationery}.{$march}", '5,000')
        ->set("cells.{$stationery}.{$april}", '2,500.50')
        // Row and column totals as typed.
        ->assertSee('1,207,500.50')->assertSee('7,500.50');
    $form->call('save')->assertHasNoErrors();
    $budget = Budget::query()->sole();
    expect($budget->total_amount->formatShort())->toBe('1,207,500.50')
        ->and($budget->lines()->count())->toBe(3);
    $form->assertRedirect(route('ledger.budgets.edit', ['school' => $school, 'budget' => $budget]));

    // Opened again, the grid holds what was saved; a deduction is typed with a minus.
    $edit = Livewire::test(BudgetForm::class, ['budget' => $budget])
        ->assertSet("cells.{$fees}.year", '1,200,000')->assertSet("cells.{$stationery}.{$april}", '2,500.50')
        ->set('cells.'.LedgerChart::account('4100')->id.'.year', '-60,000');
    $edit->call('save')->assertHasNoErrors();
    expect($budget->lines()->where('is_deduction', true)->count())->toBe(1);

    // A row typed both ways, or a figure that is not one, is refused in words; nothing changes.
    Livewire::test(BudgetForm::class, ['budget' => $budget])->set("cells.{$stationery}.year", '10,000')
        ->call('save')->assertHasErrors(['formError']);
    Livewire::test(BudgetForm::class, ['budget' => $budget])->set("cells.{$stationery}.{$march}", 'abc')
        ->call('save')->assertHasErrors(["cells.{$stationery}.{$march}"]);
    Livewire::test(BudgetForm::class)->set('name', ' ')->set("cells.{$fees}.year", '1')
        ->call('save')->assertHasErrors(['name']);
    expect($budget->lines()->count())->toBe(4);

    // Another year chosen: the figures stay in their columns, which are now that year's months (live test I1).
    $next = FiscalYear::factory()->create();
    Livewire::test(BudgetForm::class)->set("cells.{$fees}.year", '1,000')->set("cells.{$stationery}.{$march}", '5,000')
        ->set('budgetYear', $next->id)
        ->assertSet("cells.{$fees}", ['year' => '1,000'])->assertSet("cells.{$stationery}", [$march => '5,000']);

    // Submit saves and sends it; then the page is read only, with no Save or Submit.
    Livewire::test(BudgetForm::class, ['budget' => $budget])->call('submit')->assertHasNoErrors();
    expect($budget->refresh()->status)->toBe(BudgetStatus::Submitted);
    Livewire::test(BudgetForm::class, ['budget' => $budget])->assertSee(__('ledger.budget.status.submitted'))
        ->assertDontSeeHtml('wire:click="submit"')
        ->call('save')->assertHasErrors(['formError']);

    // The list shows it with its year, what it plans in plain words (income, expenditure, surplus, as on the approvals
    // page; live test M13) and its status; the form shows the lines added up, labelled so.
    Livewire::test(BudgetIndex::class)->assertSee('Budget 2026')->assertSee($year->name)
        ->assertSeeInOrder([__('ledger.budget.income'), __('ledger.budget.expenditure'), __('ledger.budget.surplus')])
        ->assertDontSee(__('ledger.budget.lines_check'))
        ->assertSee(__('ledger.budget.status.submitted'));
    Livewire::test(BudgetForm::class, ['budget' => $budget])->assertSeeInOrder([__('ledger.budget.lines_check'), 'Nu. 1,267,500.50']);
});

it('saves month figures under the months of the year chosen after the form opened (live test I1)', function (): void {
    budgetScreens();
    $stationery = LedgerChart::account('5120')->id;
    $next = Budgets::year('2027-01-01');

    // The form opens on 2026; a January figure is typed, then 2027 is chosen and a February figure typed. The grid's
    // cells are the year's months in order, so both figures now sit in 2027 (as the grid shows them), never in 2026.
    $form = Livewire::test(BudgetForm::class)->assertSet('budgetYear', Budgets::year('2026-01-01')->id)
        ->set('name', 'Budget 2027')
        ->set("cells.{$stationery}.m1", '5,000')
        ->set('budgetYear', $next->id)
        ->set("cells.{$stationery}.m2", '2,000')
        ->assertSee('7,000');
    $form->call('save')->assertHasNoErrors();

    $budget = Budget::query()->sole();
    expect($budget->fiscal_year_id)->toBe($next->id)
        ->and($budget->lines()->orderBy('amount')->pluck('fiscal_period_id')->all())->toBe([Budgets::month('2027-02')->id, Budgets::month('2027-01')->id]);

    // Opened again, the figures are back under the same months.
    Livewire::test(BudgetForm::class, ['budget' => $budget])
        ->assertSet("cells.{$stationery}", ['m1' => '5,000', 'm2' => '2,000']);
});

it('says at once when a cell is not a figure, and the totals say they leave it out (live test M11)', function (): void {
    budgetScreens();
    $stationery = LedgerChart::account('5120')->id;

    $form = Livewire::test(BudgetForm::class)->set("cells.{$stationery}.m1", '5,000');
    $form->set("cells.{$stationery}.m2", 'five')->assertSee(__('ui.money.totals_leave_out'))
        ->assertHasErrors(["cells.{$stationery}.m2" => __('ui.money.invalid')]);
    $form->set("cells.{$stationery}.m2", '-500')->assertDontSee(__('ui.money.totals_leave_out'))->assertSee('4,500')->assertHasNoErrors();
});

it('marks every cell that is not a figure under it, whatever else the grid holds (live re-test N2)', function (): void {
    budgetScreens();
    $stationery = LedgerChart::account('5120')->id;
    $fees = LedgerChart::account('4010')->id;
    $other = LedgerChart::account('5500')->id;

    // A figure already in one row: a new row typed in reaches the server as the whole grid, as the browser sends it.
    $form = Livewire::test(BudgetForm::class)->set("cells.{$stationery}.m1", '5000');
    $form->set('cells', [$stationery => ['m1' => '5000'], $fees => ['m3' => 'abc']])
        ->assertHasErrors(["cells.{$fees}.m3" => __('ui.money.invalid')]);
    $form->assertSeeHtml('aria-invalid="true"');
    // ... or as the one row, when only that row is new to it.
    $form->set("cells.{$other}", ['m3' => 'x1'])
        ->assertHasErrors(["cells.{$other}.m3" => __('ui.money.invalid'), "cells.{$fees}.m3" => __('ui.money.invalid')]);
    // Put right, each message goes; the figure in the first row never had one.
    $form->set('cells', [$stationery => ['m1' => '5000'], $fees => ['m3' => '100'], $other => ['m3' => 'x1']])
        ->assertHasNoErrors(["cells.{$fees}.m3", "cells.{$stationery}.m1"]);
    $form->assertHasErrors(["cells.{$other}.m3"]);
    $form->set("cells.{$other}", ['m3' => '7'])->assertHasNoErrors();
});

it('lets the principal approve, approve in place of the one in force, or reject; and the accountant copy', function (): void {
    [$school, $accountant, $principal] = budgetScreens();
    $first = app(SubmitBudget::class)->handle(screenBudget('First'));
    $second = app(SubmitBudget::class)->handle(screenBudget('Second'));

    ActsInSchool::signedIn($school, $principal);
    $page = Livewire::test(BudgetApprovals::class)->assertSee('First')->assertSee('Second')
        // What is decided: each account's figure for the year.
        ->assertSee('4010 Tuition fees: Nu. 1,200,000.00');
    $page->call('runRowAction', 'approve_budget', $first->id, null)->assertSee(__('ui.table.approved'));
    expect($first->refresh()->status)->toBe(BudgetStatus::Approved);

    // With one in force, the second is approved only in its place.
    $page = Livewire::test(BudgetApprovals::class)->assertDontSeeHtml("row-{$first->id}")->assertSee(__('ledger.budget.replaces', ['name' => 'First']));
    $page->assertDontSeeHtml("askRowAction('approve_budget'");
    // An Approve from a screen opened before the first was approved (G3 review M-4): refused in words, not a 403.
    Livewire::test(BudgetApprovals::class)->call('runRowAction', 'approve_budget', $second->id, null)
        ->assertHasErrors(['rowAction' => __('ledger.budget.already_approved')]);
    expect($second->refresh()->status)->toBe(BudgetStatus::Submitted);
    $page->call('runRowAction', 'replace_budget', $second->id, null);
    expect([$second->refresh()->status, $first->refresh()->superseded_at !== null])->toBe([BudgetStatus::Approved, true])
        ->and(BudgetReads::approved(Budgets::year('2026-01-01'))?->id)->toBe($second->id);

    // A rejection takes a reason; the accountant copies the rejected budget to a new draft.
    ActsInSchool::signedIn($school, $accountant);
    $third = app(SubmitBudget::class)->handle(screenBudget('Third'));
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(BudgetApprovals::class)->call('runRowAction', 'reject_budget', $third->id, 'Salaries are too low');
    expect($third->refresh()->status)->toBe(BudgetStatus::Rejected);

    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(BudgetForm::class, ['budget' => $third])->assertSee('Salaries are too low')->call('copy')->assertHasNoErrors();
    $copy = Budget::query()->where('name', 'Third')->where('status', BudgetStatus::Draft)->sole();
    expect($copy->lines()->count())->toBe(2);
    // An approved one copies too, to be revised.
    Livewire::test(BudgetForm::class, ['budget' => $second])->call('copy')->assertHasNoErrors();
    expect(Budget::query()->where('name', 'Second')->count())->toBe(2)
        ->and(BudgetLine::query()->count())->toBe(10);
});

it('shows the principal the income, the expenditure and the surplus planned, the total of the lines only as the check', function (): void {
    [$school, , $principal] = budgetScreens();
    app(SubmitBudget::class)->handle(Budgets::save([Budgets::yearly('4010', 1_200_000), ['account_id' => LedgerChart::account('4100')->id, 'fiscal_period_id' => null, 'amount' => Money::ngultrum(-60_000)], Budgets::yearly('5010', 600_000)], '2026-01-01', 'Budget 2026'));

    ActsInSchool::signedIn($school, $principal);
    Livewire::test(BudgetApprovals::class)
        ->assertSeeInOrder([__('ledger.budget.income'), __('ledger.budget.expenditure'), __('ledger.budget.surplus')])
        // Income less the concessions; the salaries; what is left (live test M13: no "lines added up" column).
        ->assertSeeInOrder(['Nu. 1,140,000.00', 'Nu. 600,000.00', 'Nu. 540,000.00'])
        ->assertDontSee(__('ledger.budget.lines_check'));
});

it('reads the approvals page in the same number of queries for one budget or several', function (): void {
    [$school, $accountant, $principal] = budgetScreens();
    $count = function () use ($school, $principal): int {
        ActsInSchool::signedIn($school, $principal);
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        Livewire::test(BudgetApprovals::class);

        return $queries;
    };
    $first = app(SubmitBudget::class)->handle(screenBudget('First'));
    $one = $count();

    // Two more waiting, one for a year whose budget is in force, each made by another hand too.
    ActsInSchool::signedIn($school, $principal);
    app(ApproveBudget::class)->handle($first);
    ActsInSchool::signedIn($school, $accountant);
    app(SubmitBudget::class)->handle(screenBudget('Second'));
    app(SubmitBudget::class)->handle(screenBudget('Third'));
    app(SubmitBudget::class)->handle(screenBudget('Fourth'));

    expect($count())->toBe($one);
});

it('shows budget against actual on the reports page, by financial year and month', function (): void {
    [$school, $accountant, $principal] = budgetScreens();
    $budget = app(SubmitBudget::class)->handle(screenBudget());
    ActsInSchool::signedIn($school, $principal);
    app(ApproveBudget::class)->handle($budget);

    Livewire::test(Reports::class, ['report' => BudgetAgainstActual::KEY])->assertOk()
        ->assertSet('year', Budgets::year('2026-01-01')->id)->assertSet('month', '2026-12')
        ->assertSee('Tuition fees')->assertSee('1,200,000')
        ->set('month', '2026-03')->assertSee('300,000')
        ->set('month', 'not a month')->assertSet('month', '2026-12');
    http()->actingAs($principal)->get("/s/{$school->slug}/books/reports?report=".BudgetAgainstActual::KEY)->assertOk();
});

it('refuses a rejection without a reason on the approvals page', function (): void {
    [$school, , $principal] = budgetScreens();
    $budget = app(SubmitBudget::class)->handle(screenBudget());
    ActsInSchool::signedIn($school, $principal);

    Livewire::test(BudgetApprovals::class)->call('runRowAction', 'reject_budget', $budget->id, ' ');
    expect($budget->refresh()->status)->toBe(BudgetStatus::Submitted)
        ->and(refusedWith(fn () => app(RejectBudget::class)->handle($budget, null)))->toBe('reason|ledger.budget.decision_reason_required');
});

it('opens budget against actual before the books have a financial year', function (): void {
    $school = School::factory()->create();
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    ActsInSchool::signedIn($school, ActsInSchool::setupAdmin($school));
    RouteWalker::switchModulesOn($school);
    ActsInSchool::signedIn($school, $accountant);

    Livewire::test(Reports::class, ['report' => BudgetAgainstActual::KEY])->assertOk()
        ->assertSet('year', '')->assertSee(__('ledger.budget.no_year'));
    Livewire::test(BudgetForm::class)->assertOk()->assertSet('budgetYear', '');
});
