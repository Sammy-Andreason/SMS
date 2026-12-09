<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\SwitchBankingOn;
use App\Modules\Ledger\Documents\MonthEndPack;
use App\Modules\Ledger\Livewire\MonthEndPackPanel;
use App\Modules\Ledger\Livewire\Periods as PeriodsScreen;
use App\Modules\Ledger\Livewire\Reports as ReportsScreen;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Reports\MonthEndPackReport;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Files\FileStore;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\Actions\RunReport;
use App\Platform\Reporting\Jobs\RunReportJob;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportOutput;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Reporting\ReportStatus;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Smalot\PdfParser\Parser;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\Periods;

/*
 * The month-end pack (design 8.1, 8.2; plan G5, M14; D52): one PDF of the trial balance, income and expenditure, the
 * balance sheet, the cash flow, each bank's reconciliation statement (live, as of the month's last day) and the fees
 * outstanding as of that day, each the registered report at the month's params, after a contents page; a report whose
 * module is off, or that the requester may not see, is left out and named there. A heavy export: a report_runs job,
 * audited.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * Fees from March 2026 (FeeDues), Banking switched on: Pema charged March, Nu. 20,000 paid into the bank on 12 March,
 * Nu. 5,000 of cash banked on 20 March; March closed.
 */
function mepSchool(): FiscalPeriod
{
    ['section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-03-01');
    FeePayments::record([[$pema->student_id, 20_000]]);
    app(SwitchBankingOn::class)->handle();
    Banking::transfer('1010', '1100', 5_000, on: '2026-03-20');
    $march = FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole();
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-01-01')->sole());
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-02-01')->sole());

    return Periods::close($march);
}

/**
 * The pack's sections, each as [key, period, the table's rows as text, or the reason it is left out].
 *
 * @return list<array{string, string, list<string>|string}>
 */
function mepSections(FiscalPeriod $month, ?AccessContext $access = null): array
{
    return array_map(fn (array $section): array => [
        $section['key'],
        $section['period'],
        $section['table'] === null ? (string) $section['left_out'] : array_map(fn (array $cells): string => implode(' | ', array_column($cells, 0)), $section['table']['rows']),
    ], app(MonthEndPack::class)->sections($month, $access ?? AccessContext::current() ?? throw new LogicException('Nobody is signed in.')));
}

/**
 * The single report $key's rows at $params, as mepSections gives a section's.
 *
 * @param  array<string, mixed>  $params
 * @return list<string>
 */
function mepSingle(string $key, array $params): array
{
    return array_map(fn (array $cells): string => implode(' | ', array_column($cells, 0)), app(ReportOutput::class)->table(app(ReportRegistry::class)->get($key), $params)['rows']);
}

/**
 * The screen $screen renders the month-end pack panel as its own component (Phase G review M-3).
 *
 * @param  Testable<covariant Component>  $screen
 */
function mepShowsPanel(Testable $screen): void
{
    $name = app('livewire.factory')->resolveComponentName(MonthEndPackPanel::class);
    $screen->assertSeeHtml(trim(htmlspecialchars((string) json_encode(['name' => $name])), '{}'));
}

it("the pack's figures equal the single reports", function (): void {
    $march = mepSchool();
    $bank = FeePayments::account('1100');

    $sections = mepSections($march);
    expect(array_column($sections, 0))->toBe(['ledger.trial_balance', 'ledger.income_and_expenditure', 'ledger.balance_sheet', 'ledger.cash_flow', 'banking.reconciliation_statement', 'fees.outstanding_as_of'])
        ->and(array_column($sections, 1))->toBe([
            'As of 31 Mar 2026', '1 Mar 2026 to 31 Mar 2026', 'As of 31 Mar 2026', '1 Mar 2026 to 31 Mar 2026', 'Bank of Bhutan, as of 31 Mar 2026', 'As of 31 Mar 2026',
        ]);
    // Each is the single report at the month's params, as the screens would ask for it.
    expect($sections[0][2])->toBe(mepSingle('ledger.trial_balance', ['from' => '', 'to' => '2026-03-31']))
        ->and($sections[1][2])->toBe(mepSingle('ledger.income_and_expenditure', ['from' => '2026-03-01', 'to' => '2026-03-31', 'compare' => 'none']))
        ->and($sections[2][2])->toBe(mepSingle('ledger.balance_sheet', ['as_of' => '2026-03-31']))
        ->and($sections[3][2])->toBe(mepSingle('ledger.cash_flow', ['from' => '2026-03-01', 'to' => '2026-03-31']))
        ->and($sections[4][2])->toBe(mepSingle('banking.reconciliation_statement', ['account' => $bank, 'as_of' => '2026-03-31']))
        ->and($sections[5][2])->toBe(mepSingle('fees.outstanding_as_of', ['day' => '2026-03-31']));
    // The figures themselves: Nu. 25,000 in the bank (live, as of the month's end), Nu. 14,000 of tuition earned.
    expect($sections[2][2])->toBeArray()->and($sections[1][2])->toBeArray();
    expect(implode("\n", (array) $sections[2][2]))->toContain('Nu. 25,000.00')
        ->and(implode("\n", (array) $sections[1][2]))->toContain('Nu. 14,000.00')
        ->and($sections[5][2])->toContain('Fees receivable in the books | Nu. 0.00');

    // A later entry in April does not move March's pack.
    Banking::transfer('1010', '1100', 1_000, on: '2026-04-02');
    expect(mepSections($march)[2][2])->toBe($sections[2][2]);

    // Queued from the Periods screen, run by the job with nobody signed in: one PDF, audited, printed for the requester.
    Queue::fake();
    $accountant = Auth::user();
    mepShowsPanel(Livewire::test(PeriodsScreen::class));
    $panel = Livewire::test(MonthEndPackPanel::class)->call('requestPack', $march->id)->assertSee(__('ui.export.preparing'))->assertSeeHtml('wire:poll')
        ->assertDontSee(__('ui.export.still_waiting'));
    // Still queued two minutes on: it says so, and who to ask (live test M12).
    $frozen = Carbon::getTestNow();
    Carbon::setTestNow(now()->addMinutes(2)->addSecond());
    $panel->call('$refresh')->assertSee(__('ui.export.still_waiting'));
    Carbon::setTestNow($frozen);
    $run = ReportRun::query()->sole();
    expect($run->report_key)->toBe(MonthEndPackReport::KEY)
        ->and($run->params)->toBe(['month' => '2026-03'])
        ->and($run->format)->toBe(ReportFormat::Pdf);
    Queue::assertPushed(RunReportJob::class);
    expect(AuditEvent::query()->where('action', ExportReport::AUDIT_ACTION)->where('subject_id', $run->id)->sole()->after)
        ->toEqual(['report' => MonthEndPackReport::KEY, 'params' => ['month' => '2026-03'], 'format' => 'pdf']);

    Auth::forgetUser();
    app()->forgetInstance(AccessContext::class);
    app(RunReport::class)->handle($run->id);
    $run->refresh();
    expect($run->status)->toBe(ReportStatus::Done);
    $text = implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent(app(FileStore::class)->contents($run->file()->firstOrFail()))->getPages()));
    expect($text)->toContain('Month-end pack', 'March 2026', 'Contents', 'Trial balance', 'Income and expenditure', 'Balance sheet', 'Cash flow',
        'Bank reconciliation statement', 'Fees outstanding as of a day', 'Nu. 25,000.00', is_string($accountant?->display_name) ? $accountant->display_name : 'no one');
});

it('the pack leaves out and names a report of a module that is off', function (): void {
    // Fees on, Banking never switched on: the reconciliation statement is left out and named.
    ['section' => $section] = FeeDues::school();
    FeeDues::generate(FeeEnrolments::enrol($section, 'Pema'), '2026-03-01');
    $march = FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole();

    $sections = mepSections($march);
    expect(array_column($sections, 0))->toBe(['ledger.trial_balance', 'ledger.income_and_expenditure', 'ledger.balance_sheet', 'ledger.cash_flow', 'banking.reconciliation_statement', 'fees.outstanding_as_of'])
        ->and($sections[4][2])->toBe(__('ledger.pack.left_out.module_off'))
        ->and($sections[5][2])->toBeArray();

    // A requester without a report's permission: each is named as one they may not see.
    $none = AccessContext::none('nobody', app(PermissionRegistry::class));
    $denied = __('ledger.pack.left_out.permission');
    expect(array_column(mepSections($march, $none), 2))->toBe([$denied, $denied, $denied, $denied, __('ledger.pack.left_out.module_off'), $denied]);

    // The contents page names them, in the PDF.
    $text = implode("\n", array_map(fn ($page): string => $page->getText(), (new Parser)->parseContent(app(MonthEndPack::class)->render($march, AccessContext::current() ?? throw new LogicException('Nobody is signed in.')))->getPages()));
    expect($text)->toContain('Contents', 'Bank reconciliation statement', __('ledger.pack.left_out.module_off'));

    // Banking on and Fees off (a school of Payables and Banking only): the fees outstanding is left out and named.
    Banking::books();
    $november = FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole();
    $sections = mepSections($november);
    expect($sections[5])->toBe(['fees.outstanding_as_of', '', __('ledger.pack.left_out.module_off')])
        ->and($sections[4][2])->toBeArray();
});

it('is offered for a closed month on the Periods and Reports screens, to whoever may see the reports', function (): void {
    $march = mepSchool();
    $april = FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole();
    Queue::fake();

    mepShowsPanel(Livewire::test(PeriodsScreen::class));
    mepShowsPanel(Livewire::test(ReportsScreen::class));
    Livewire::test(MonthEndPackPanel::class)->assertSee(__('ledger.pack.button'))->assertSee(__('ledger.pack.title'))
        ->call('requestPack', $april->id)->assertForbidden();
    Livewire::test(MonthEndPackPanel::class)->assertSee('March 2026')->assertDontSeeHtml('wire:poll')
        ->call('requestPack', $march->id)->assertSee(__('ui.export.preparing'));
    expect(ReportRun::query()->where('report_key', MonthEndPackReport::KEY)->count())->toBe(1);

    // The panel follows the Periods screen's close and reopen (wave A re-review m4): told the months changed, it lists
    // the closed months afresh, without a reload.
    $school = app(CurrentSchool::class)->require();
    $accountant = Auth::user() ?? throw new LogicException('Nobody is signed in.');
    $panel = Livewire::test(MonthEndPackPanel::class)->assertSee('March 2026')->assertDontSee('April 2026');
    Periods::close($april);
    $panel->dispatch(MonthEndPackPanel::MONTHS_CHANGED);
    $panel->assertSee('April 2026');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    Periods::reopen($april);
    ActsInSchool::signedIn($school, $accountant);
    $panel->dispatch(MonthEndPackPanel::MONTHS_CHANGED);
    $panel->assertSee('March 2026')->assertDontSee('April 2026');

    // A malformed month id (a stale or tampered call) is refused in words, not with a database error.
    Livewire::test(MonthEndPackPanel::class)->call('requestPack', 'not-a-month')->assertHasErrors(['pack' => __('ledger.pack.month_invalid')]);
    expect(ReportRun::query()->where('report_key', MonthEndPackReport::KEY)->count())->toBe(1);

    // A facilitator sees neither.
    $school = app(CurrentSchool::class)->require();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));
    Livewire::test(MonthEndPackPanel::class)->assertForbidden();
    expect(fn () => app(ExportReport::class)->queue(app(ReportRegistry::class)->get(MonthEndPackReport::KEY), ['month' => '2026-03'], ReportFormat::Pdf))
        ->toThrow(AuthorizationException::class);
});
