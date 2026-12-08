<?php

declare(strict_types=1);

use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\Money\ChecksBooksAfterEach;
use Tests\Support\Periods;
use Tests\Support\Postings;

/*
 * Fees outstanding as of a day (plan G5; fees plan C14 carry; D52): by the class each student was in on that day, what
 * the ledger's party balances on Fees receivable held then; the total, the books' Fees receivable on that day (the
 * account's own balance, read apart), and the difference, which must be nothing. The month-end pack prints it.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The report's rows for $params, keyed by their name.
 *
 * @param  array<string, mixed>  $params
 * @return array<string, string> name => outstanding, formatted
 */
function oaoRows(array $params): array
{
    $rows = [];
    foreach (app(ReportRegistry::class)->get(FeeReports::OUTSTANDING_AS_OF)->rows($params) as $row) {
        $name = $row['name'] ?? null;
        $amount = $row['outstanding'] ?? null;
        $rows[is_string($name) ? $name : ''] = $amount instanceof Money ? $amount->format() : '';
    }

    return $rows;
}

it('outstanding as of a closed month end equals fees receivable on that day', function (): void {
    ['section' => $section] = FeeDues::school();
    $five = SchoolClass::query()->where('name', 'V')->sole();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    // March to June charged to both (Nu. 56,000 each); Pema pays Nu. 20,000 in March.
    FeeDues::generate($pema, '2026-06-01');
    FeeDues::generate($karma, '2026-06-01');
    FeePayments::record([[$pema->student_id, 20_000]]);
    foreach (FiscalPeriod::query()->whereBetween('starts_on', ['2026-03-01', '2026-06-01'])->orderBy('starts_on')->get() as $month) {
        Periods::close($month);
    }
    // After June: more months charged, and Karma pays in November.
    FeeDues::generate($pema, '2026-11-01');
    FeeDues::generate($karma, '2026-11-01');
    FeePayments::record([[$karma->student_id, 30_000]], on: '2026-11-12', ref: 'MB-2002');

    $june = '2026-06-30';
    $receivable = Money::sum(app(PartyBalances::class)->balances(ChargeIssued::RECEIVABLE, PartyKind::Student, CarbonImmutable::parse($june)));
    $account = app(AccountTotals::class)->balance((string) app(ChartAccounts::class)->idForMapping(ChargeIssued::RECEIVABLE), CarbonImmutable::parse($june));

    expect($receivable->format())->toBe('Nu. 92,000.00')
        ->and($account->format())->toBe('Nu. 92,000.00')
        ->and(oaoRows(['day' => $june]))->toBe([
            $five->name => 'Nu. 92,000.00',
            __('fees.reports.total') => 'Nu. 92,000.00',
            __('fees.reports.books_receivable') => 'Nu. 92,000.00',
            __('fees.reports.difference') => 'Nu. 0.00',
        ])
        // Today the figure is another: the report reads the day asked for, not today.
        ->and(oaoRows(['day' => '2026-11-15'])[__('fees.reports.total')])->not->toBe('Nu. 92,000.00')
        ->and(app(ReportRegistry::class)->get(FeeReports::OUTSTANDING_AS_OF)->period(['day' => $june]))->toBe('As of 30 Jun 2026');
});

it('groups each student under the class they were in on the day, and names a balance with no class then', function (): void {
    ['section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeDues::generate($pema, '2026-04-01');
    // Pema is in class VI from 2027 (a later year's enrolment, made as a fixture: no fee is charged by it).
    $year = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-02-01', 'ends_on' => '2027-12-15']);
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $six->id, 'name' => 'A']);
    Enrolment::factory()->create(['student_id' => $pema->student_id, 'academic_year_id' => $year->id, 'class_id' => $six->id, 'joined_on' => '2027-02-01']);
    // A balance for a student never enrolled, written round the Actions (so the books are left unchecked).
    ChecksBooksAfterEach::leaveUnchecked('a receivable balance for a student with no enrolment, posted round Fees');
    $stray = Student::factory()->create(['first_name' => 'Tshering', 'last_name' => 'Wangmo']);
    Postings::post(Postings::charge($stray->id, 500_00, '2026-04-10'));

    expect(oaoRows(['day' => '2026-04-30']))->toBe([
        'V' => 'Nu. 28,000.00',
        __('fees.reports.outstanding_as_of.no_class') => 'Nu. 500.00',
        __('fees.reports.total') => 'Nu. 28,500.00',
        __('fees.reports.books_receivable') => 'Nu. 28,500.00',
        __('fees.reports.difference') => 'Nu. 0.00',
    ]);

    Carbon::setTestNow('2027-03-05 10:00:00');
    expect(oaoRows(['day' => '2027-03-01']))->toMatchArray(['VI' => 'Nu. 28,000.00'])
        ->and(oaoRows(['day' => '2027-03-01']))->not->toHaveKey('V');
});

it('reads a day it cannot read as today, and is exported for fees.report.view', function (): void {
    ['section' => $section] = FeeDues::school();
    FeeDues::generate(FeeEnrolments::enrol($section, 'Pema'), '2026-03-01');
    $report = app(ReportRegistry::class)->get(FeeReports::OUTSTANDING_AS_OF);

    expect(FeeReports::resolve(FeeReports::OUTSTANDING_AS_OF, ['day' => 'not a day']))->toBe(['day' => '2026-11-15'])
        ->and(oaoRows(['day' => 'not a day']))->toBe(oaoRows(['day' => '2026-11-15']))
        ->and($report->permission())->toBe('fees.report.view')
        ->and(__($report->title()))->toBe('Fees outstanding as of a day');
});
