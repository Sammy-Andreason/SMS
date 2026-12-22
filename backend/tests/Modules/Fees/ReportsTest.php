<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RejectRefund;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\Livewire\Reports as ReportsScreen;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Models\FeeReminder;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\AdjustmentJournal;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Queries\Defaulters;
use App\Modules\Fees\RefundStatus;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Fees\Reports\SecurityDepositsHeld;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Reporting\Actions\ExportReport;
use App\Platform\Reporting\Models\ReportRun;
use App\Platform\Reporting\ReportFormat;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases as DepositReleaseFixtures;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;
use Tests\Support\LedgerChart;
use Tests\Support\Periods;
use Tests\Support\Postings;

/*
 * The fee reports (design 8.1; C14): each a Report for fees.report.view, on screen at /fees/reports and exported to
 * Excel and PDF, audited; those that claim to tie to the books print the books' figure and the difference.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * Class V of 2026: Pema (V-A) charged March to June, Nu. 20,000 paid by mBoB on 12 March; Karma (V-A) charged March
 * to November, Nu. 130,000 paid by mBoB on 12 November (Nu. 4,000 in advance; Nu. 1,000 of it refunded on 15 November,
 * Nu. 1,000 more asked back); Dawa (V-B) charged March to November, Nu. 5,000 paid in cash on 12 November, and a
 * payment of Nu. 2,000 by mBoB that day voided (its reversal lands on 12 November, the month being open).
 *
 * @return array{school: School, accountant: User, five: SchoolClass, pema: Enrolment, karma: Enrolment, dawa: Enrolment, voided: FeePayment}
 */
function rpSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'section' => $a, 'pema' => $pema] = FeePayments::school();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $five = SchoolClass::query()->findOrFail($a->class_id);
    FeePayments::record([[$pema->student_id, 20_000]]);
    FeeDues::generate($pema, '2026-06-01');

    $karma = FeeEnrolments::enrol($a, 'Karma');
    FeeDues::generate($karma, '2026-11-01');
    $paid = FeePayments::record([[$karma->student_id, 130_000]], ref: 'MB-2002', on: '2026-11-12');
    $line = $paid->lines()->sole();
    FeeRefunds::markPaid(FeeRefunds::approve($school, FeeRefunds::request($line, 1_000), $principal, $accountant));
    FeeRefunds::request($line->refresh(), 1_000);

    $dawa = FeeEnrolments::enrol(sectionIn($a->academicYear()->firstOrFail(), $five, 'B'), 'Dawa');
    FeeDues::generate($dawa, '2026-11-01');
    FeePayments::record([[$dawa->student_id, 5_000]], on: '2026-11-12', method: PaymentMethod::Cash, ref: null);
    $voided = FeePayments::record([[$dawa->student_id, 2_000]], ref: 'MB-3003', on: '2026-11-12');
    app(VoidPayment::class)->handle($voided, 'Entered against the wrong student');

    return ['school' => $school, 'accountant' => $accountant, 'five' => $five, 'pema' => $pema, 'karma' => $karma, 'dawa' => $dawa, 'voided' => $voided->refresh()];
}

/**
 * The report's rows for $params, as the export reads them.
 *
 * @param  array<string, mixed>  $params
 * @return list<array<string, mixed>>
 */
function rpRows(string $key, array $params = []): array
{
    return array_values([...app(ReportRegistry::class)->get($key)->rows($params)]);
}

/**
 * The row whose name is $name.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function rpRow(array $rows, string $name): array
{
    foreach ($rows as $row) {
        if (($row['name'] ?? null) === $name) {
            return $row;
        }
    }

    throw new LogicException("No row named [{$name}].");
}

/** A cell as the screen shows it: Money formatted, anything else as text. */
function rpCell(mixed $value): string
{
    return $value instanceof Money ? $value->format() : (is_scalar($value) ? (string) $value : '');
}

/**
 * A receipt written round RecordPayment (no journal, no number from the counter), as old or broken data might be;
 * voided, so it holds no money the books would have to hold too.
 */
function rpStrayReceipt(string $number, string $studentId): void
{
    $voidedBy = User::factory()->create()->id;
    $payment = FeePayment::factory()->create(['receipt_no' => $number, 'entry_date' => '2026-11-14', 'received_on' => '2026-11-14', 'deposit_account_id' => LedgerChart::account('1010')->id, 'amount' => Money::ngultrum(100),
        'voided_at' => now(), 'voided_by_user_id' => $voidedBy, 'void_reason' => 'Written round the Action']);
    FeePaymentLine::factory()->create(['fee_payment_id' => $payment->id, 'student_id' => $studentId, 'amount' => Money::ngultrum(100)]);
}

function rpDay(string $day): CarbonImmutable
{
    return CarbonImmutable::parse($day);
}

it('outstanding by class equals fees receivable', function (): void {
    ['five' => $five] = rpSchool();
    $rows = rpRows(FeeReports::OUTSTANDING_BY_CLASS);
    $receivable = Money::sum(app(PartyBalances::class)->balances(ChargeIssued::RECEIVABLE, PartyKind::Student));

    // 308,000 charged, 151,000 paid on charges (Karma's 4,000 and the void are not): Nu. 157,000 owed, all in class V.
    expect(rpCell(rpRow($rows, $five->name)['outstanding']))->toBe('Nu. 157,000.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.total'))['outstanding']))->toBe($receivable->format())
        ->and(rpCell(rpRow($rows, __('fees.reports.books_receivable'))['outstanding']))->toBe('Nu. 157,000.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.difference'))['outstanding']))->toBe('Nu. 0.00');
});

it('ages outstanding charges into the five columns', function (): void {
    Carbon::setTestNow('2026-07-01 10:00:00');
    ['section' => $section] = FeeDues::school(startMonth: '2026-07-01');
    $dawa = FeeEnrolments::enrol($section, 'Dawa', '2026-07-01');
    // A month's tuition issued on the first of each month from July to November, each due on the 10th.
    foreach (['07', '08', '09', '10', '11'] as $month) {
        FeeCancellations::generateOn($dawa, "2026-{$month}-01", "2026-{$month}-01 10:00:00");
    }
    expect(FeeCharge::query()->orderBy('due_on')->get()->map(fn (FeeCharge $charge): string => $charge->due_on->toDateString())->all())
        ->toBe(['2026-07-10', '2026-08-10', '2026-09-10', '2026-10-10', '2026-11-10']);

    // On 5 November: November's is not due; October's 26 days overdue, September's 56, August's 87, July's 118.
    Carbon::setTestNow('2026-11-05 10:00:00');
    $five = rpRow(rpRows(FeeReports::OUTSTANDING_BY_CLASS), 'V');
    expect(array_map(rpCell(...), array_intersect_key($five, array_flip(['not_due', 'days_1_30', 'days_31_60', 'days_61_90', 'over_90', 'outstanding']))))
        ->toBe(['not_due' => 'Nu. 14,000.00', 'days_1_30' => 'Nu. 14,000.00', 'days_31_60' => 'Nu. 14,000.00', 'days_61_90' => 'Nu. 14,000.00', 'over_90' => 'Nu. 14,000.00', 'outstanding' => 'Nu. 70,000.00']);

    // The buckets start from the due day plus the grace days (fees.grace_days), as overdue does: with 4 days of grace
    // October's is 22 days late and September's 52; on the 14th November's is still not due, on the 15th 1 day late.
    app(SaveSetting::class)->handle('fees.grace_days', 4);
    $graced = rpRow(rpRows(FeeReports::OUTSTANDING_BY_CLASS), 'V');
    expect(rpCell($graced['not_due']))->toBe('Nu. 14,000.00')->and(rpCell($graced['over_90']))->toBe('Nu. 14,000.00');
    Carbon::setTestNow('2026-11-14 10:00:00');
    expect(rpCell(rpRow(rpRows(FeeReports::OUTSTANDING_BY_CLASS), 'V')['not_due']))->toBe('Nu. 14,000.00');
    Carbon::setTestNow('2026-11-15 10:00:00');
    $late = rpRow(rpRows(FeeReports::OUTSTANDING_BY_CLASS), 'V');
    expect(rpCell($late['not_due']))->toBe('Nu. 0.00')
        // November's 1 day late, October's 32 days, September's 62, August's 93 and July's 124.
        ->and(rpCell($late['days_1_30']))->toBe('Nu. 14,000.00')
        ->and(rpCell($late['days_31_60']))->toBe('Nu. 14,000.00')
        ->and(rpCell($late['days_61_90']))->toBe('Nu. 14,000.00')
        ->and(rpCell($late['over_90']))->toBe('Nu. 28,000.00');
});

it('collections by method equal the deposit accounts\' debits', function (): void {
    ['voided' => $voided] = rpSchool();
    $rows = rpRows(FeeReports::DAILY_COLLECTION, ['day' => '2026-11-12']);
    $totals = app(AccountTotals::class);
    $day = rpDay('2026-11-12');
    $bank = LedgerChart::account('1100');
    $cash = LedgerChart::account('1010');

    // Recorded that day: mBoB 130,000 and 2,000 (since voided), cash 5,000; by account the same money.
    expect(rpCell(rpRow($rows, __('fees.payment.method.mbob'))['amount']))->toBe('Nu. 132,000.00')
        ->and(rpCell(rpRow($rows, __('fees.payment.method.mbob'))['voided']))->toBe('Nu. 2,000.00')
        ->and(rpCell(rpRow($rows, __('fees.payment.method.cash'))['amount']))->toBe('Nu. 5,000.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.total'))['amount']))->toBe('Nu. 137,000.00');

    // Each deposit account's row is the books' debits that day, with no difference.
    foreach ([[$bank, 'Nu. 132,000.00'], [$cash, 'Nu. 5,000.00']] as [$account, $amount]) {
        $row = rpRow($rows, $account->code.' '.$account->name);
        expect(rpCell($row['amount']))->toBe($amount)
            ->and(rpCell($row['books']))->toBe($totals->debitsByAccount([$account->id], $day, $day)[$account->id]->format())
            ->and(rpCell($row['difference']))->toBe('Nu. 0.00');
    }

    // The receipts, the voided one marked.
    $receipt = rpRow($rows, $voided->receipt_no);
    expect(rpCell($receipt['amount']))->toBe('Nu. 2,000.00')->and(rpCell($receipt['voided']))->toBe('Nu. 2,000.00')
        ->and($receipt['student'])->toBe('Dawa Dorji');

    // The same days by method over the month, with the void placed on the day the books reversed it.
    $month = rpRows(FeeReports::COLLECTIONS, ['from' => '2026-11-01', 'to' => '2026-11-30', 'by' => 'method']);
    $mbob = rpRow($month, __('fees.payment.method.mbob'));
    expect(rpCell($mbob['recorded']))->toBe('Nu. 132,000.00')->and(rpCell($mbob['voided']))->toBe('Nu. 2,000.00')->and(rpCell($mbob['net']))->toBe('Nu. 130,000.00')
        ->and(rpCell(rpRow($month, __('fees.reports.books_debits'))['recorded']))->toBe(Money::sum($totals->debitsByAccount([$bank->id, $cash->id], rpDay('2026-11-01'), rpDay('2026-11-30')))->format())
        ->and(rpCell(rpRow($month, __('fees.reports.difference'))['recorded']))->toBe('Nu. 0.00');
});

it('ties collections to the fee payments\' journals and prints the accounts\' other debits apart (C14 review I2)', function (): void {
    rpSchool();
    // Karma's paid refund voided on 15 November: its reversal debits the bank Nu. 1,000. A manual journal puts
    // Nu. 500 of sundry income into the bank on 12 November. Neither is a collection.
    app(VoidRefund::class)->handle(FeeRefund::query()->where('status', RefundStatus::Paid)->sole(), 'Paid back by mistake');
    Postings::post(Postings::request([Postings::line('1100', Side::Debit, 50_000), Postings::line('4290', Side::Credit, 50_000)], '2026-11-12'));

    $month = rpRows(FeeReports::COLLECTIONS, ['from' => '2026-11-01', 'to' => '2026-11-30', 'by' => 'method']);
    expect(rpCell(rpRow($month, __('fees.reports.books_debits'))['recorded']))->toBe('Nu. 137,000.00')
        ->and(rpCell(rpRow($month, __('fees.reports.difference'))['recorded']))->toBe('Nu. 0.00')
        ->and(rpCell(rpRow($month, __('fees.reports.other_debits'))['recorded']))->toBe('Nu. 1,500.00');

    $bank = LedgerChart::account('1100');
    $day = rpRow(rpRows(FeeReports::DAILY_COLLECTION, ['day' => '2026-11-12']), $bank->code.' '.$bank->name);
    expect(rpCell($day['books']))->toBe('Nu. 132,000.00')->and(rpCell($day['difference']))->toBe('Nu. 0.00')->and(rpCell($day['other']))->toBe('Nu. 500.00');
});

it('splits collections by head and class as each receipt was recorded', function (): void {
    ['five' => $five] = rpSchool();
    $byHead = rpRows(FeeReports::COLLECTIONS, ['from' => '2026-03-01', 'to' => '2026-11-30', 'by' => 'head']);
    $tuition = FeeDues::head('TUI')->name;

    // On charges at receipt: 14,000 (Pema, March; her 6,000 more went to advance and was applied later), 126,000
    // (Karma), 5,000 and the voided 2,000 (Dawa). In advance at receipt: Pema's 6,000 and Karma's 4,000.
    expect(rpCell(rpRow($byHead, $tuition)['recorded']))->toBe('Nu. 147,000.00')
        ->and(rpCell(rpRow($byHead, $tuition)['voided']))->toBe('Nu. 2,000.00')
        ->and(rpCell(rpRow($byHead, __('fees.reports.in_advance'))['recorded']))->toBe('Nu. 10,000.00')
        ->and(rpCell(rpRow($byHead, __('fees.reports.total'))['net']))->toBe('Nu. 155,000.00');
    $byClass = rpRows(FeeReports::COLLECTIONS, ['from' => '2026-03-01', 'to' => '2026-11-30', 'by' => 'class']);
    expect(rpCell(rpRow($byClass, $five->name)['recorded']))->toBe('Nu. 147,000.00')
        ->and(rpCell(rpRow($byClass, $five->name)['receipts']))->toBe('4')
        ->and(rpCell(rpRow($byClass, __('fees.reports.in_advance'))['recorded']))->toBe('Nu. 10,000.00');

    // By month: March's 20,000 and November's 137,000, less its void.
    $byMonth = rpRows(FeeReports::COLLECTIONS, ['from' => '2026-03-01', 'to' => '2026-11-30', 'by' => 'month']);
    expect(rpCell(rpRow($byMonth, 'March 2026')['recorded']))->toBe('Nu. 20,000.00')
        ->and(rpCell(rpRow($byMonth, 'November 2026')['net']))->toBe('Nu. 135,000.00');
});

it('fee income by head equals each income account', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'dawa' => $dawa, 'five' => $five] = rpSchool();
    // Sonam (V-A) has a 25% concession from March, then her March to November tuition: Nu. 3,500 off each month.
    $sonam = FeeEnrolments::enrol(Section::query()->where('name', 'A')->sole(), 'Sonam');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    FeeConcessions::approve($school, FeeConcessions::propose($sonam), $principal, $accountant);
    FeeDues::generate($sonam, '2026-11-01');
    // Dawa's and Sonam's November tuition cancelled in full on 15 November (at once, or the principal approving):
    // Sonam's cancellation reverses her November concession first, so tuition is down 28,000 and the concessions 3,500.
    foreach ([$dawa, $sonam] as $enrolment) {
        $cancelled = app(CancelCharge::class)->handle(FeeCancellations::chargeFor($enrolment, '2026-11-01'), null, null, 'Charged by mistake');
        if ($cancelled instanceof FeeAdjustmentRequest) {
            FeeCancellations::approve($school, $cancelled, $principal, $accountant);
        }
    }
    $rows = rpRows(FeeReports::INCOME, ['from' => '2026-01-01', 'to' => '2026-11-30']);
    $totals = app(AccountTotals::class);
    $range = [rpDay('2026-01-01'), rpDay('2026-11-30')];

    $head = rpRow($rows, FeeDues::head('TUI')->name);
    expect(array_map(rpCell(...), array_intersect_key($head, array_flip(['charged', 'cancelled', 'income', 'concessions', 'net']))))->toBe([
        'charged' => 'Nu. 434,000.00', 'cancelled' => 'Nu. 28,000.00', 'income' => 'Nu. 406,000.00', 'concessions' => 'Nu. 28,000.00', 'net' => 'Nu. 378,000.00',
    ]);
    // The class is the subledger's view of the same income.
    expect(rpCell(rpRow($rows, $five->name)['net']))->toBe('Nu. 378,000.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.income.total_by_class'))['net']))->toBe(rpCell(rpRow($rows, __('fees.reports.income.total_by_head'))['net']));

    // The ties: tuition's income account, and the concession account (a contra income, so its net is negative),
    // each beside its net movement in the books, with no difference.
    foreach ([['4010', 'Nu. 406,000.00'], ['4100', '-Nu. 28,000.00']] as [$code, $fees]) {
        $account = LedgerChart::account($code);
        $tie = rpRow($rows, $account->code.' '.$account->name);
        expect(rpCell($tie['income']))->toBe($fees)
            ->and(rpCell($tie['books']))->toBe($totals->net($account->id, ...$range)->format())
            ->and(rpCell($tie['difference']))->toBe('Nu. 0.00');
    }
    expect(rpCell(rpRow($rows, __('fees.reports.income.differences'))['difference']))->toBe('Nu. 0.00');
});

it('adds the accounts\' differences by size, so one cannot hide another', function (): void {
    rpSchool();
    // A manual journal moves Nu. 500 of tuition income to admission fees: +500 on one account and −500 on the other.
    Postings::post(Postings::request([
        Postings::line('4010', Side::Debit, 50_000),
        Postings::line('4020', Side::Credit, 50_000),
    ], '2026-11-14'));
    $rows = rpRows(FeeReports::INCOME, ['from' => '2026-11-01', 'to' => '2026-11-30']);

    expect(rpCell(rpRow($rows, '4010 '.LedgerChart::account('4010')->name)['difference']))->toBe('Nu. 500.00')
        ->and(rpCell(rpRow($rows, '4020 '.LedgerChart::account('4020')->name)['difference']))->toBe('-Nu. 500.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.income.differences'))['difference']))->toBe('Nu. 1,000.00');
});

it('the receipt register has no gaps', function (): void {
    ['voided' => $voided] = rpSchool();
    $rows = rpRows(FeeReports::RECEIPT_REGISTER, ['year' => '2026']);
    $receipts = array_values(array_filter($rows, fn (array $row): bool => isset($row['status'])));

    // Four receipts, numbered 1 to 4 in order, the voided one included and marked.
    expect(array_column($receipts, 'sequence'))->toBe([1, 2, 3, 4])
        ->and(array_column($receipts, 'name'))->toBe(['RCT-2026-000001', 'RCT-2026-000002', 'RCT-2026-000003', 'RCT-2026-000004'])
        ->and(rpRow($rows, $voided->receipt_no)['status'])->toBe(__('fees.reports.register.voided'))
        // The counter handed out four; four are in the register; none missing and none unread.
        ->and(rpRow($rows, __('fees.reports.register.issued'))['sequence'])->toBe(4)
        ->and(rpRow($rows, __('fees.reports.register.listed'))['sequence'])->toBe(4)
        ->and(rpRow($rows, __('fees.reports.register.missing'))['sequence'])->toBe(0)
        ->and(rpRow($rows, __('fees.reports.register.unread'))['sequence'])->toBe(0);
});

it('reads each receipt with every pattern the setting has held, so a pattern changed mid-year leaves no gap (C14 review I1)', function (): void {
    ['school' => $school, 'accountant' => $accountant] = rpSchool();
    // The principal (the money settings) changes the pattern after four receipts; the fifth is numbered in the new one.
    FeeConcessions::decideAs($school, FeeConcessions::userWith($school, Role::Principal), $accountant, fn () => app(SaveSetting::class)->handle('fees.receipt.format', 'R/{FY}/{0000}'));
    FeePayments::record([[FeeEnrolments::enrol(Section::query()->firstOrFail(), 'Sonam')->student_id, 1_000]], ref: 'MB-4004', on: '2026-11-13');
    $rows = rpRows(FeeReports::RECEIPT_REGISTER, ['year' => '2026']);
    $numbers = array_values(array_filter($rows, fn (array $row): bool => isset($row['status'])));

    // The first four in the pattern they were numbered in, the fifth in the new one: 1 to 5 in order, none missing.
    expect(array_column($numbers, 'sequence'))->toBe([1, 2, 3, 4, 5])
        ->and(array_column($numbers, 'name'))->toBe(['RCT-2026-000001', 'RCT-2026-000002', 'RCT-2026-000003', 'RCT-2026-000004', 'R/2026/0005'])
        ->and(rpRow($rows, __('fees.reports.register.issued'))['sequence'])->toBe(5)
        ->and(rpRow($rows, __('fees.reports.register.listed'))['sequence'])->toBe(5)
        ->and(rpRow($rows, __('fees.reports.register.missing'))['sequence'])->toBe(0)
        ->and(rpRow($rows, __('fees.reports.register.duplicated'))['sequence'])->toBe(0)
        ->and(rpRow($rows, __('fees.reports.register.unread'))['sequence'])->toBe(0);
});

it('reads receipts numbered in a pattern only the audited history still holds: default, then A, then B (C14 review N1)', function (): void {
    ['school' => $school, 'accountant' => $accountant] = rpSchool();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    // Four receipts in the default pattern; then A, with a fifth and a sixth under it; then B, with a seventh. A is
    // neither the setting's value now nor its default: only its audited change places the fifth and sixth.
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(SaveSetting::class)->handle('fees.receipt.format', 'A/{FY}/{0000}'));
    $section = Section::query()->firstOrFail();
    FeePayments::record([[FeeEnrolments::enrol($section, 'Sonam')->student_id, 1_000]], ref: 'MB-4004', on: '2026-11-13');
    FeePayments::record([[FeeEnrolments::enrol($section, 'Tshering')->student_id, 1_000]], ref: 'MB-4005', on: '2026-11-13');
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(SaveSetting::class)->handle('fees.receipt.format', 'B-{FY}-{00000}'));
    FeePayments::record([[FeeEnrolments::enrol($section, 'Yeshi')->student_id, 1_000]], ref: 'MB-4006', on: '2026-11-14');
    $rows = rpRows(FeeReports::RECEIPT_REGISTER, ['year' => '2026']);
    $numbers = array_values(array_filter($rows, fn (array $row): bool => isset($row['status'])));

    expect(array_column($numbers, 'sequence'))->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and(array_column($numbers, 'name'))->toBe(['RCT-2026-000001', 'RCT-2026-000002', 'RCT-2026-000003', 'RCT-2026-000004', 'A/2026/0005', 'A/2026/0006', 'B-2026-00007'])
        ->and(rpRow($rows, __('fees.reports.register.issued'))['sequence'])->toBe(7)
        ->and(rpRow($rows, __('fees.reports.register.missing'))['sequence'])->toBe(0)
        ->and(rpRow($rows, __('fees.reports.register.unread'))['sequence'])->toBe(0);
});

it('says a year is not provable, and calls no number missing, while a receipt is in no pattern it can read', function (): void {
    ['pema' => $pema] = rpSchool();
    // A receipt whose number no pattern the setting has held makes (written round the Action, as old data might be).
    rpStrayReceipt('OLD-17', $pema->student_id);
    $rows = rpRows(FeeReports::RECEIPT_REGISTER, ['year' => '2026']);

    expect(rpRow($rows, __('fees.reports.register.not_provable', ['count' => 1]))['sequence'])->toBe(1)
        ->and(array_column($rows, 'name'))->not->toContain(__('fees.reports.register.missing'))
        ->and(array_column($rows, 'status'))->not->toContain(__('fees.reports.register.missing_number'))
        ->and(rpRow($rows, 'OLD-17')['status'])->toBe(__('fees.reports.register.unread_number'))
        ->and(rpRow($rows, 'RCT-2026-000004')['sequence'])->toBe(4);
});

it('flags two receipts read as one number (C14 review M6)', function (): void {
    ['pema' => $pema] = rpSchool();
    rpStrayReceipt('RCT-2026-0002', $pema->student_id);
    $rows = rpRows(FeeReports::RECEIPT_REGISTER, ['year' => '2026']);

    expect(rpRow($rows, __('fees.reports.register.duplicated'))['sequence'])->toBe(1)
        ->and(rpRow($rows, 'RCT-2026-000002')['status'])->toBe(__('fees.reports.register.duplicate'))
        ->and(rpRow($rows, 'RCT-2026-0002')['status'])->toBe(__('fees.reports.register.duplicate'))
        ->and(rpRow($rows, 'RCT-2026-000003')['status'])->toBe(__('fees.reports.register.stands'));
});

it('lists the defaulters: overdue only, with the guardian\'s phone and the last reminder', function (): void {
    ['pema' => $pema, 'karma' => $karma, 'dawa' => $dawa] = rpSchool();
    $father = Guardian::factory()->create(['name' => 'Ugyen Dorji', 'phone' => '+97517000001']);
    GuardianStudent::factory()->create(['guardian_id' => $father->id, 'student_id' => $dawa->student_id, 'role' => GuardianRole::Father, 'is_primary' => true]);
    FeeReminder::factory()->create(['student_id' => $dawa->student_id, 'guardian_id' => null, 'reminder_date' => '2026-11-14', 'outcome' => ReminderOutcome::SkippedNoPhone, 'delivery_id' => null, 'step' => 1, 'overdue_amount' => Money::ngultrum(14_000), 'oldest_due_on' => '2026-11-11']);
    $rows = rpRows(FeeReports::DEFAULTERS);
    $names = array_column($rows, 'name');

    // Karma has paid all but nothing overdue; Pema and Dawa owe overdue charges.
    expect($names)->toContain('Pema Dorji', 'Dawa Dorji');
    expect($names)->not->toContain('Karma Dorji');
    $row = rpRow($rows, 'Dawa Dorji');
    expect($row['guardian'])->toBe('Ugyen Dorji')
        ->and($row['phone'])->toBe('+97517000001')
        ->and($row['last_reminder'])->toBe('14 Nov 2026')
        ->and($row['reminder_outcome'])->toBe(ReminderOutcome::SkippedNoPhone->label())
        ->and(rpCell($row['overdue']))->toBe('Nu. 121,000.00');
});

it('lists concessions, write-offs and refunds with their dates, and the advance as of the last day', function (): void {
    rpSchool();
    $rows = rpRows(FeeReports::ADJUSTMENTS, ['from' => '2026-11-01', 'to' => '2026-11-30']);
    $kinds = array_column($rows, 'kind');

    // The refund paid: asked, approved and paid on 15 November; the second asked for and waiting.
    expect($kinds)->toContain(__('fees.reports.adjustments.refund_requested'), __('fees.reports.adjustments.refund_approved'), __('fees.reports.adjustments.refund_paid'));
    // The books hold Karma's Nu. 3,000 (4,000 less the 1,000 paid); Nu. 2,000 is free to use (1,000 asked back).
    expect(rpCell(rpRow($rows, __('fees.reports.advance_books'))['amount']))->toBe('Nu. 3,000.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.advance_usable'))['amount']))->toBe('Nu. 2,000.00');
    // As of 14 November nothing was paid back yet: the books hold 4,000.
    $before = rpRows(FeeReports::ADJUSTMENTS, ['from' => '2026-11-01', 'to' => '2026-11-14']);
    expect(rpCell(rpRow($before, __('fees.reports.advance_books'))['amount']))->toBe('Nu. 4,000.00');
});

it('lists every kind of adjustment and refund with its day, and totals each kind (C14 review M4)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'dawa' => $dawa] = rpSchool();
    $sonam = FeeEnrolments::enrol(Section::query()->where('name', 'A')->sole(), 'Sonam');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    // Sonam: 25% off March to November (nine concessions on 1 November), then November cancelled: its concession reversed.
    FeeConcessions::approve($school, FeeConcessions::propose($sonam), $principal, $accountant);
    FeeDues::generate($sonam, '2026-11-01');
    foreach ([$sonam, $dawa] as $enrolment) {
        $cancelled = app(CancelCharge::class)->handle(FeeCancellations::chargeFor($enrolment, '2026-11-01'), null, null, 'Charged by mistake');
        if ($cancelled instanceof FeeAdjustmentRequest) {
            FeeCancellations::approve($school, $cancelled, $principal, $accountant);
        }
    }
    // Nu. 1,000 of Pema's May tuition written off, the principal approving.
    FeeCancellations::approve($school, app(RequestWriteOff::class)->handle(FeeCancellations::chargeFor($pema, '2026-05-01'), Money::ngultrum(1_000), 'Family hardship'), $principal, $accountant);
    // Karma's second refund rejected; the paid one voided.
    $waiting = FeeRefund::query()->where('status', RefundStatus::Submitted)->sole();
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(RejectRefund::class)->handle($waiting, 'Still owed'));
    app(VoidRefund::class)->handle(FeeRefund::query()->where('status', RefundStatus::Paid)->sole(), 'Paid back by mistake');

    $rows = rpRows(FeeReports::ADJUSTMENTS, ['from' => '2026-11-01', 'to' => '2026-11-30']);
    $events = array_values(array_filter($rows, fn (array $row): bool => isset($row['day'])));
    $kinds = array_count_values(array_map(rpCell(...), array_column($events, 'kind')));
    $label = fn (string $kind): string => __('fees.reports.adjustments.'.$kind);

    expect($kinds)->toEqual([
        $label('concession') => 9, $label('cancellation') => 2, $label('concession_reversed') => 1, $label('write_off') => 1,
        $label('refund_requested') => 2, $label('refund_approved') => 1, $label('refund_paid') => 1, $label('refund_rejected') => 1, $label('refund_voided') => 1,
    ])
        // In day order: the concessions on 1 November, everything else on 15 November.
        ->and(array_unique(array_map(rpCell(...), array_column($events, 'day'))))->toBe([0 => '1 Nov 2026', 9 => '15 Nov 2026']);
    $totals = [];
    foreach ($rows as $row) {
        if (! isset($row['day']) && isset($row['kind'])) {
            $totals[rpCell($row['kind'])] = rpCell($row['amount']);
        }
    }
    expect($totals[$label('concession')])->toBe('Nu. 31,500.00')
        ->and($totals[$label('concession_reversed')])->toBe('Nu. 3,500.00')
        ->and($totals[$label('cancellation')])->toBe('Nu. 28,000.00')
        ->and($totals[$label('write_off')])->toBe('Nu. 1,000.00')
        ->and($totals[$label('refund_voided')])->toBe('Nu. 1,000.00')
        // The rejected and the voided refund hold nothing: what the books hold (Karma's 4,000 again, with what the
        // cancellations freed) is all free to use.
        ->and(rpCell(rpRow($rows, __('fees.reports.advance_books'))['amount']))->toBe(Money::sum(app(PartyBalances::class)->balances('fees.advance', PartyKind::Student))->format())
        ->and(rpCell(rpRow($rows, __('fees.reports.advance_usable'))['amount']))->toBe(rpCell(rpRow($rows, __('fees.reports.advance_books'))['amount']));
});

it('ties each month of income on its own, a cancellation landing in the month after its charge (C14 review M5)', function (): void {
    ['school' => $school, 'accountant' => $accountant] = rpSchool();
    // Sonam's October tuition issued on 1 October, cancelled on 15 November.
    $sonam = FeeEnrolments::enrol(Section::query()->where('name', 'A')->sole(), 'Sonam', '2026-10-01');
    FeeCancellations::generateOn($sonam, '2026-10-01', '2026-10-01 10:00:00');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $cancelled = app(CancelCharge::class)->handle(FeeCancellations::chargeFor($sonam, '2026-10-01'), null, null, 'Charged by mistake');
    if ($cancelled instanceof FeeAdjustmentRequest) {
        FeeCancellations::approve($school, $cancelled, $principal, $accountant);
    }
    $tuition = LedgerChart::account('4010');

    foreach ([['2026-10-01', '2026-10-31', 'Nu. 14,000.00', 'Nu. 0.00'], ['2026-11-01', '2026-11-30', null, 'Nu. 14,000.00']] as [$from, $to, $charged, $cancelledFigure]) {
        $rows = rpRows(FeeReports::INCOME, ['from' => $from, 'to' => $to]);
        $tie = rpRow($rows, $tuition->code.' '.$tuition->name);
        expect(rpCell($tie['books']))->toBe(app(AccountTotals::class)->net($tuition->id, rpDay($from), rpDay($to))->format())
            ->and(rpCell($tie['difference']))->toBe('Nu. 0.00')
            ->and(rpCell(rpRow($rows, FeeDues::head('TUI')->name)['cancelled']))->toBe($cancelledFigure);
        if ($charged !== null) {
            expect(rpCell(rpRow($rows, FeeDues::head('TUI')->name)['charged']))->toBe($charged);
        }
    }
});

it('leaves an opening balance\'s charge out of income: it is no income of the year (C14 review M5)', function (): void {
    ['dawa' => $dawa] = rpSchool();
    $opening = FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->sole();
    // As C15's opening arrears will post: the charge, and P2 (receivable against opening equity, kind opening).
    $charge = FeeCharge::factory()->create(['student_id' => $dawa->student_id, 'enrolment_id' => $dawa->id, 'fee_head_id' => $opening->id, 'source' => ChargeSource::Opening,
        'amount' => Money::ngultrum(5_000), 'issued_on' => '2026-03-01', 'due_on' => '2026-03-01', 'description' => 'Owed before the switch-over']);
    Postings::post(new PostingRequest(CarbonImmutable::parse('2026-03-01'), 'Opening arrears', 'fees.charge', $charge->id, 'issued', [
        Postings::line('fees.receivable', Side::Debit, 500_000, $dawa->student_id),
        Postings::line('ledger.opening_equity', Side::Credit, 500_000),
    ], PostingKind::Opening));
    $rows = rpRows(FeeReports::INCOME, ['from' => '2026-01-01', 'to' => '2026-11-30']);

    expect(array_column($rows, 'name'))->not->toContain($opening->name)
        ->and(rpCell(rpRow($rows, FeeDues::head('TUI')->name)['charged']))->toBe('Nu. 308,000.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.income.differences'))['difference']))->toBe('Nu. 0.00')
        // It is owed, though: outstanding counts it, and still ties to receivable.
        ->and(rpCell(rpRow(rpRows(FeeReports::OUTSTANDING_BY_CLASS), __('fees.reports.difference'))['outstanding']))->toBe('Nu. 0.00')
        ->and(rpCell(rpRow(rpRows(FeeReports::OUTSTANDING_BY_CLASS), 'V')['over_90']))->toBe('Nu. 41,000.00');
});

it('gives each defaulter\'s oldest due day, days overdue and any request waiting, and a class of its own row (C14 review M5)', function (): void {
    ['school' => $school, 'dawa' => $dawa] = rpSchool();
    // Dawa: a write-off asked for on an overdue charge and not yet decided.
    app(RequestWriteOff::class)->handle(FeeCancellations::chargeFor($dawa, '2026-10-01'), Money::ngultrum(1_000), 'Family hardship');
    // Sonam, in class VI, owes March overdue too.
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    $sonam = FeeEnrolments::enrol(sectionIn(AcademicYear::query()->sole(), $six, 'A'), 'Sonam');
    FeeDues::generate($sonam, '2026-03-01');
    $rows = rpRows(FeeReports::DEFAULTERS);

    $dawaRow = rpRow($rows, 'Dawa Dorji');
    $pemaRow = rpRow($rows, 'Pema Dorji');
    // Dawa's November tuition was issued on time, due 10 November; the months before it, made late, are due on the 11th.
    expect([$dawaRow['since'], $dawaRow['days'], $dawaRow['request_waiting']])->toBe(['10 Nov 2026', 5, true])
        ->and([$pemaRow['since'], $pemaRow['days'], $pemaRow['request_waiting']])->toBe(['10 Jun 2026', 158, false])
        ->and(rpRow($rows, 'Sonam Dorji')['class'])->toBe('VI');
    $outstanding = rpRows(FeeReports::OUTSTANDING_BY_CLASS);
    expect(rpCell(rpRow($outstanding, 'VI')['outstanding']))->toBe('Nu. 14,000.00')
        ->and(array_slice(array_column($outstanding, 'name'), 0, 2))->toBe(['V', 'VI'])
        ->and(rpCell(rpRow($outstanding, __('fees.reports.difference'))['outstanding']))->toBe('Nu. 0.00');
});

it('lists voided receipts with the void\'s day in the books and who voided it', function (): void {
    ['voided' => $voided, 'accountant' => $accountant] = rpSchool();
    $rows = rpRows(FeeReports::VOIDED_RECEIPTS, ['from' => '2026-11-01', 'to' => '2026-11-30']);

    $row = rpRow($rows, $voided->receipt_no);
    expect($row['voided_on'])->toBe('12 Nov 2026')
        ->and($row['voided_by'])->toBe($accountant->display_name)
        ->and($row['reason'])->toBe('Entered against the wrong student')
        ->and(rpCell($row['amount']))->toBe('Nu. 2,000.00')
        ->and(rpRows(FeeReports::VOIDED_RECEIPTS, ['from' => '2026-10-01', 'to' => '2026-10-31']))->toBe([]);
});

it('every fee report exports to Excel and PDF, audited', function (): void {
    rpSchool();
    $before = AuditEvent::query()->where('action', ExportReport::AUDIT_ACTION)->count();
    $registry = app(ReportRegistry::class);

    foreach (FeeReports::KEYS as $key) {
        foreach (ReportFormat::cases() as $format) {
            $bytes = app(ExportReport::class)->now($registry->get($key), [], $format);
            expect(strlen($bytes))->toBeGreaterThan(100);
        }
        expect($registry->get($key)->permission())->toBe('fees.report.view');
    }

    expect(AuditEvent::query()->where('action', ExportReport::AUDIT_ACTION)->count() - $before)->toBe(count(FeeReports::KEYS) * 2);
});

it('shows the reports to whoever may see them, read only, and refuses a facilitator', function (): void {
    ['school' => $school] = rpSchool();
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::none();

    http()->actingAs($facilitator, 'web')->get("/s/{$school->slug}/fees/reports")->assertForbidden();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/reports")->assertOk()->assertSee(__('fees.reports.title'));
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/reports?report=fees.nothing")->assertNotFound();

    ActsInSchool::signedIn($school, $facilitator);
    Livewire::test(ReportsScreen::class)->assertForbidden();

    ActsInSchool::none();
    ActsInSchool::asSupport($school);
    Livewire::withQueryParams(['report' => FeeReports::OUTSTANDING_BY_CLASS])->test(ReportsScreen::class)->assertOk()
        ->assertSee('Nu. 157,000.00')->assertSee(__('ui.export.xlsx'))
        ->call('export', 'pdf')->assertOk();
});

it('queues a year\'s receipt register as a heavy export', function (): void {
    rpSchool();
    Queue::fake();

    Livewire::withQueryParams(['report' => FeeReports::RECEIPT_REGISTER, 'year' => '2026'])->test(ReportsScreen::class)->assertOk()
        ->assertSee('RCT-2026-000001')
        ->call('export', 'xlsx')->assertOk();

    expect(ReportRun::query()->where('report_key', FeeReports::RECEIPT_REGISTER)->sole()->params)->toBe(['year' => '2026']);
});

it('exports what the screen shows: every default resolved, so the audit names the period and a queued run its year', function (): void {
    rpSchool();
    Queue::fake();

    // Nothing chosen: today's day sheet, this month by day, today's financial year.
    Livewire::withQueryParams(['report' => FeeReports::DAILY_COLLECTION])->test(ReportsScreen::class)->assertSet('day', '2026-11-15')->call('export', 'xlsx')->assertOk();
    Livewire::withQueryParams(['report' => FeeReports::COLLECTIONS, 'from' => 'not-a-day'])->test(ReportsScreen::class)
        ->assertSet('from', '2026-11-01')->assertSet('to', '2026-11-15')->assertSet('by', 'day')->call('export', 'pdf')->assertOk();
    Livewire::withQueryParams(['report' => FeeReports::RECEIPT_REGISTER])->test(ReportsScreen::class)->assertSet('year', '2026')->call('export', 'xlsx')->assertOk();

    $audited = AuditEvent::query()->where('action', ExportReport::AUDIT_ACTION)->orderBy('id')->get()->map(fn (AuditEvent $event): mixed => ($event->after ?? [])['params'] ?? null)->all();
    // (jsonb keeps its own key order.)
    expect($audited)->toEqual([['day' => '2026-11-15'], ['by' => 'day', 'from' => '2026-11-01', 'to' => '2026-11-15'], ['year' => '2026']])
        ->and(ReportRun::query()->where('report_key', FeeReports::RECEIPT_REGISTER)->sole()->params)->toBe(['year' => '2026']);
});

it('pages a long report on screen, the next page after the first', function (): void {
    rpSchool();
    // 52 rows: the register's five counts and 47 numbers.
    foreach (range(1, 43) as $i) {
        FeePayments::record([[Enrolment::query()->orderBy('id')->firstOrFail()->student_id, 100]], ref: 'MB-P'.$i, on: '2026-11-13');
    }

    Livewire::withQueryParams(['report' => FeeReports::RECEIPT_REGISTER])->test(ReportsScreen::class)
        ->assertSee('RCT-2026-000045')->assertDontSee('RCT-2026-000046')->assertSee(__('ui.report.next'))
        ->call('nextPage')->assertSet('page', 2)->assertSee('RCT-2026-000047')->assertDontSee('RCT-2026-000045')->assertDontSee(__('ui.report.next'))
        ->call('previousPage')->assertSet('page', 1)
        // A new choice starts again at the first page.
        ->call('nextPage')->set('year', '2026')->assertSet('page', 1);
});

it('shows no range longer than a year on screen and exports it as a queued run (C14 review M0, M8)', function (): void {
    rpSchool();
    Queue::fake();

    Livewire::withQueryParams(['report' => FeeReports::COLLECTIONS, 'from' => '2025-11-15', 'to' => '2026-11-15'])->test(ReportsScreen::class)->assertOk()
        ->assertSee(__('fees.reports.too_long'))->assertDontSee(__('fees.reports.books_debits'))
        ->call('export', 'xlsx')->assertOk();
    expect(ReportRun::query()->where('report_key', FeeReports::COLLECTIONS)->sole()->params)->toEqual(['from' => '2025-11-15', 'to' => '2026-11-15', 'by' => 'day']);

    // A year less a day is drawn and exported at once.
    Livewire::withQueryParams(['report' => FeeReports::COLLECTIONS, 'from' => '2025-11-16', 'to' => '2026-11-15'])->test(ReportsScreen::class)
        ->assertDontSee(__('fees.reports.too_long'))->assertSee(__('fees.reports.books_debits'))
        ->call('export', 'xlsx')->assertOk();
    expect(ReportRun::query()->where('report_key', FeeReports::COLLECTIONS)->count())->toBe(1);
});

it('reads one page of a long report on screen', function (): void {
    rpSchool();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    Livewire::withQueryParams(['report' => FeeReports::RECEIPT_REGISTER, 'year' => '2026'])->test(ReportsScreen::class)->assertOk();
    $register = array_filter($queries, fn (string $sql): bool => str_contains($sql, 'generate_series'));

    // A page's rows, in a statement that says how many it reads.
    expect($register)->not->toBe([]);
    foreach ($register as $sql) {
        expect($sql)->toContain('limit');
    }
});

it('places a void where the books place it: a payment of a closed month is voided on today\'s date', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Principal));
    app(VoidPayment::class)->handle($payment, 'The cheque bounced');

    // March keeps the receipt it recorded; the void is November's, the day its reversal is dated.
    expect(rpRows(FeeReports::VOIDED_RECEIPTS, ['from' => '2026-03-01', 'to' => '2026-03-31']))->toBe([])
        ->and(rpRow(rpRows(FeeReports::VOIDED_RECEIPTS, ['from' => '2026-11-01', 'to' => '2026-11-30']), $payment->receipt_no)['voided_on'])->toBe('15 Nov 2026');
    $byMonth = rpRows(FeeReports::COLLECTIONS, ['from' => '2026-03-01', 'to' => '2026-11-30', 'by' => 'month']);
    expect(rpCell(rpRow($byMonth, 'March 2026')['recorded']))->toBe('Nu. 14,000.00')
        ->and(rpCell(rpRow($byMonth, 'March 2026')['voided']))->toBe('Nu. 0.00')
        ->and(rpCell(rpRow($byMonth, 'November 2026')['voided']))->toBe('Nu. 14,000.00')
        ->and(rpCell(rpRow($byMonth, 'November 2026')['net']))->toBe('-Nu. 14,000.00');
    // March alone, as the books saw it then: the receipt and no void.
    expect(rpCell(rpRow(rpRows(FeeReports::COLLECTIONS, ['from' => '2026-03-01', 'to' => '2026-03-31', 'by' => 'method']), __('fees.reports.total'))['net']))->toBe('Nu. 14,000.00');
});

it('never names a defaulter\'s class from a void enrolment (phase C review M5)', function (): void {
    ['pema' => $pema] = FeePayments::school();
    // Next year's enrolment in VI, made by mistake and voided: it counts for nothing (O12), so Pema is still in V.
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
    Enrolment::factory()->create(['student_id' => $pema->student_id, 'academic_year_id' => $next->id, 'class_id' => $six->id, 'joined_on' => '2027-03-01', 'status' => EnrolmentStatus::Void]);

    $row = Defaulters::on(CarbonImmutable::parse('2026-11-15'))->sole();

    expect([$row->student_id, $row->class])->toBe([$pema->student_id, 'V']);
});

it('lists every student\'s deposit in "Security deposits held", with the total tied to the books and a difference of nothing', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema, 'karma' => $karma, 'dawa' => $dawa] = rpSchool();
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $deposit = fn (string $studentId, int $amount, string $ref): FeeDeposit => app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $studentId, Money::ngultrum($amount), rpDay('2026-11-14'), PaymentMethod::BankTransfer, FeePayments::account(), $ref));
    $deposit($pema->student_id, 12_500, 'BT-8001');
    // Karma's is released in full: Nu. 10,000 back to the family and Nu. 2,500 kept for damages.
    $deposit($karma->student_id, 12_500, 'BT-8002');
    DepositReleaseFixtures::markPaid(DepositReleaseFixtures::approved($school, $karma->student_id, $principal, $accountant, 10_000, 2_500, 0));
    // Dawa's was entered in error and voided: no row.
    app(VoidDeposit::class)->handle($deposit($dawa->student_id, 5_000, 'BT-8003'), 'Entered against the wrong student');

    $rows = rpRows(FeeReports::DEPOSITS_HELD);
    // The students in admission order (the factory's numbers), then the total, the books and the difference.
    expect(array_slice(array_column($rows, 'name'), 0, 2))->toEqualCanonicalizing(['Pema Dorji', 'Karma Dorji'])
        ->and(array_slice(array_column($rows, 'name'), 2))->toBe([__('fees.reports.deposits_held.total'), __('fees.reports.deposits_held.books'), __('fees.reports.deposits_held.difference')])
        ->and(array_map(rpCell(...), rpRow($rows, 'Pema Dorji')))->toMatchArray(['class' => 'V', 'received' => 'Nu. 12,500.00', 'released' => 'Nu. 0.00', 'held' => 'Nu. 12,500.00'])
        ->and(array_map(rpCell(...), rpRow($rows, 'Karma Dorji')))->toMatchArray(['received' => 'Nu. 12,500.00', 'released' => 'Nu. 12,500.00', 'held' => 'Nu. 0.00'])
        ->and(rpCell(rpRow($rows, __('fees.reports.deposits_held.total'))['held']))->toBe('Nu. 12,500.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.deposits_held.books'))['held']))->toBe('Nu. 12,500.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.deposits_held.difference'))['held']))->toBe('Nu. 0.00');

    // On screen, for whoever sees the fee reports; no "show" choice while the school has no standard amount.
    ActsInSchool::signedIn($school, $principal);
    Livewire::withQueryParams(['report' => FeeReports::DEPOSITS_HELD])->test(ReportsScreen::class)->assertOk()
        ->assertSee(__('fees.reports.deposits_held.title'))->assertSee('Pema Dorji')->assertSee('Nu. 12,500.00')->assertSet('show', 'held')
        ->assertDontSeeHtml('wire:model.live="show"');
});

it('lists the students with no deposit yet while the school has a standard amount, and offers no such choice otherwise', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = rpSchool();
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $pema->student_id, Money::ngultrum(12_500), rpDay('2026-11-14'), PaymentMethod::BankTransfer, FeePayments::account(), 'BT-8001'));

    // No standard amount: "none" is not a choice, and asking for it gives the deposits held.
    expect(SecurityDepositsHeld::choices())->toBe([SecurityDepositsHeld::HELD])
        ->and(array_column(rpRows(FeeReports::DEPOSITS_HELD, ['show' => 'none']), 'name'))->toContain('Pema Dorji')
        ->and(FeeReports::resolve(FeeReports::DEPOSITS_HELD, ['show' => 'none']))->toBe(['show' => 'held']);

    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Principal));
    app(SaveSetting::class)->handle('fees.deposit.amount', 12_500_00);
    ActsInSchool::signedIn($school, $accountant);

    $rows = rpRows(FeeReports::DEPOSITS_HELD, ['show' => 'none']);
    expect(array_slice(array_column($rows, 'name'), 0, 2))->toEqualCanonicalizing(['Karma Dorji', 'Dawa Dorji'])
        // The Total row names its count of students (pilot browser test, Minor 16).
        ->and(array_column($rows, 'name')[2])->toBe(trans_choice('fees.reports.deposits_held.total_students', 2, ['count' => 2]))
        ->and(rpRow($rows, 'Dawa Dorji'))->not->toHaveKey('held')
        ->and(array_map(rpCell(...), rpRow($rows, 'Dawa Dorji')))->toMatchArray(['class' => 'V', 'expected' => 'Nu. 12,500.00'])
        ->and(array_map(rpCell(...), rpRow($rows, trans_choice('fees.reports.deposits_held.total_students', 2, ['count' => 2]))))->toMatchArray(['expected' => 'Nu. 25,000.00'])
        ->and(rpRow($rows, trans_choice('fees.reports.deposits_held.total_students', 2, ['count' => 2])))->not->toHaveKey('admission_no');

    Livewire::withQueryParams(['report' => FeeReports::DEPOSITS_HELD, 'show' => 'none'])->test(ReportsScreen::class)->assertOk()
        ->assertSeeHtml('wire:model.live="show"')->assertSee(__('fees.reports.deposits_held.show.none'))->assertSee('Karma Dorji')->assertDontSee('Pema Dorji')
        ->call('export', 'xlsx')->assertOk();
});

/**
 * FeeDues' school with the pilot's schedule (tuition Nu. 12,500 a month; annual the default plan, 5% within 30 days,
 * pilot plan F2.4), Pema and Karma in V from March, their year's charges made on 1 March (Nu. 1,50,000 each, Nu. 7,500
 * to earn by 31 March).
 *
 * @return array{school: School, accountant: User, pema: Enrolment, karma: Enrolment}
 */
function rpPlanSchool(): array
{
    $fixture = FeeDues::school(publish: false);
    $draft = FeeScheduleVersion::query()->where('academic_year_id', $fixture['year']->id)->with('terms')->sole();
    app(PublishSchedule::class)->handle($draft, rpDay('2026-03-01'), [['head_id' => FeeDues::head('TUI')->id, 'class_id' => null, 'amount' => Money::ngultrum(12_500)]],
        [...$draft->rates(), 'annual' => '0.05'], ['annual' => 30]);
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');
    $pema = FeeEnrolments::enrol($fixture['section']);
    $karma = FeeEnrolments::enrol($fixture['section'], 'Karma');
    FeeDues::generate($pema, '2026-03-01');
    FeeDues::generate($karma, '2026-03-01');

    return ['school' => $fixture['school'], 'accountant' => $fixture['accountant'], 'pema' => $pema, 'karma' => $karma];
}

/** $ngultrum for $enrolment's student received on $receivedOn, entered (recorded) at $enteredAt. */
function rpPayEntered(Enrolment $enrolment, int $ngultrum, string $receivedOn, string $enteredAt): FeePayment
{
    $now = Carbon::now();
    Carbon::setTestNow($enteredAt);
    try {
        return FeePayments::record([[$enrolment->student_id, $ngultrum]], on: $receivedOn, ref: 'MB-'.substr(str_replace('-', '', (string) Str::uuid7()), -8));
    } finally {
        Carbon::setTestNow($now);
    }
}

it('lists each plan discount given with the payment\'s received-on day, the day it was entered and who entered it', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = rpPlanSchool();
    $payment = rpPayEntered($pema, 142_500, '2026-03-20', '2026-03-20 10:00:00');
    $charge = FeeCharge::query()->where('enrolment_id', $pema->id)->sole();

    // By default this month (November): nothing given in it, so no rows and no bare totals: the screen's empty
    // message shows (pilot browser test, Minor 11).
    expect(rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, FeeReports::resolve(FeeReports::PLAN_DISCOUNTS_GIVEN, [])))->toBe([]);

    $rows = rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, ['from' => '2026-03-01', 'to' => '2026-04-30']);
    expect(array_map(rpCell(...), rpRow($rows, 'Pema Dorji')))->toBe([
        'name' => 'Pema Dorji', 'class' => 'V', 'charge' => $charge->description, 'amount' => 'Nu. 7,500.00', 'by' => '31 Mar 2026',
        'receipt' => $payment->receipt_no, 'received_on' => '20 Mar 2026', 'entered_on' => '20 Mar 2026', 'entered_by' => $accountant->display_name, 'flag' => '',
    ])
        ->and(rpCell(rpRow($rows, __('fees.reports.total'))['amount']))->toBe('Nu. 7,500.00');

    // On screen for whoever sees the fee reports, with the filter.
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Principal));
    Livewire::withQueryParams(['report' => FeeReports::PLAN_DISCOUNTS_GIVEN, 'from' => '2026-03-01', 'to' => '2026-04-30'])->test(ReportsScreen::class)->assertOk()
        ->assertSee(__('fees.reports.plan_discounts_given.title'))->assertSee('Pema Dorji')->assertSee($payment->receipt_no)
        ->assertSet('flagged', 'all')->assertSeeHtml('wire:model.live="flagged"');
});

it('flags a discount whose payment was entered on 5 April with a received-on date of 30 March, and not one entered on 30 March', function (): void {
    ['school' => $school, 'pema' => $pema, 'karma' => $karma] = rpPlanSchool();
    rpPayEntered($pema, 142_500, '2026-03-30', '2026-03-30 10:00:00');
    rpPayEntered($karma, 142_500, '2026-03-30', '2026-04-05 10:00:00');
    $late = __('fees.reports.plan_discounts_given.entered_late');

    $rows = rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, ['from' => '2026-03-01', 'to' => '2026-04-30']);
    expect(array_map(rpCell(...), array_intersect_key(rpRow($rows, 'Karma Dorji'), array_flip(['received_on', 'entered_on', 'flag']))))->toBe(['received_on' => '30 Mar 2026', 'entered_on' => '5 Apr 2026', 'flag' => $late])
        ->and(rpRow($rows, 'Pema Dorji')['flag'])->toBe('')
        ->and(rpCell(rpRow($rows, __('fees.reports.total'))['amount']))->toBe('Nu. 15,000.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.plan_discounts_given.late_total'))['amount']))->toBe('Nu. 7,500.00');

    // Only the flagged: Karma's, and the total of the rows shown (pilot browser test, Major 6).
    $flagged = rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, FeeReports::resolve(FeeReports::PLAN_DISCOUNTS_GIVEN, ['from' => '2026-03-01', 'to' => '2026-04-30', 'flagged' => 'late']));
    expect(array_column($flagged, 'name'))->toBe(['Karma Dorji', __('fees.reports.total')])
        ->and(rpCell(rpRow($flagged, __('fees.reports.total'))['amount']))->toBe('Nu. 7,500.00')
        ->and(FeeReports::resolve(FeeReports::PLAN_DISCOUNTS_GIVEN, ['flagged' => 'nonsense'])['flagged'])->toBe('all');

    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Principal));
    Livewire::withQueryParams(['report' => FeeReports::PLAN_DISCOUNTS_GIVEN, 'from' => '2026-03-01', 'to' => '2026-04-30', 'flagged' => 'late'])->test(ReportsScreen::class)->assertOk()
        ->assertSee('Karma Dorji')->assertDontSee('Pema Dorji')->assertSee($late)
        ->call('export', 'xlsx')->assertOk();
});

it('shows a discount in the month it was given and its take-back in the month it was taken back, each month agreeing with the ledger (final review B, M1)', function (): void {
    ['school' => $school, 'pema' => $pema, 'karma' => $karma] = rpPlanSchool();
    $cheque = rpPayEntered($pema, 142_500, '2026-03-20', '2026-03-20 10:00:00');
    rpPayEntered($karma, 142_500, '2026-03-30', '2026-03-30 10:00:00');
    // March closed; the cheque bounces on 15 April: the take-back lands on that day.
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    Carbon::setTestNow('2026-04-15 10:00:00');
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::Principal));
    app(VoidPayment::class)->handle($cheque, 'Bounced');
    $takenBack = __('fees.reports.plan_discounts_given.taken_back');

    $march = rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, ['from' => '2026-03-01', 'to' => '2026-03-31']);
    $april = rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, ['from' => '2026-04-01', 'to' => '2026-04-30']);
    expect(array_map(fn (array $row): array => [$row['name'], rpCell($row['amount']), $row['flag'] ?? null], $march))->toBe([
        ['Pema Dorji', 'Nu. 7,500.00', ''],
        ['Karma Dorji', 'Nu. 7,500.00', ''],
        [__('fees.reports.total'), 'Nu. 15,000.00', null],
        [__('fees.reports.plan_discounts_given.late_total'), 'Nu. 0.00', null],
    ])
        ->and(array_map(fn (array $row): array => [$row['name'], rpCell($row['amount']), $row['flag'] ?? null], $april))->toBe([
            ['Pema Dorji', '-Nu. 7,500.00', $takenBack],
            [__('fees.reports.total'), '-Nu. 7,500.00', null],
            [__('fees.reports.plan_discounts_given.late_total'), 'Nu. 0.00', null],
        ]);

    // The ledger's P23, net of its reversals, by the journals' own days: the same each month.
    $discounts = FeeChargeAdjustment::query()->where('kind', AdjustmentKind::PlanDiscount)->whereNull('reverses_adjustment_id')->get()->keyBy('id');
    $ledger = function (string $from, string $to) use ($discounts): string {
        $net = Money::zero();
        foreach (Journal::query()->where('source_type', AdjustmentJournal::SOURCE_TYPE)->whereIn('source_id', $discounts->keys())->whereBetween('entry_date', [$from, $to])->get() as $journal) {
            $amount = $discounts->get($journal->source_id)->amount ?? Money::zero();
            $net = $journal->source_event === AdjustmentJournal::EVENT ? $net->plus($amount) : $net->minusAllowingNegative($amount);
        }

        return $net->format();
    };
    expect($ledger('2026-03-01', '2026-03-31'))->toBe(rpCell(rpRow($march, __('fees.reports.total'))['amount']))
        ->and($ledger('2026-04-01', '2026-04-30'))->toBe(rpCell(rpRow($april, __('fees.reports.total'))['amount']))
        // Outside the range: nothing.
        ->and(rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, ['from' => '2026-05-01', 'to' => '2026-05-31']))->toBe([]);

    // The discount given in March keeps the payment that earned it, marked voided (pilot browser test, Major 5); the
    // late filter in March shows nothing, and no total.
    expect(array_map(rpCell(...), array_intersect_key(rpRow($march, 'Pema Dorji'), array_flip(['receipt', 'received_on', 'entered_on', 'entered_by', 'flag']))))->toBe([
        'receipt' => __('fees.reports.plan_discounts_given.receipt_voided', ['receipt' => $cheque->receipt_no]),
        'received_on' => '20 Mar 2026', 'entered_on' => '20 Mar 2026', 'entered_by' => $cheque->recordedBy->display_name, 'flag' => '',
    ])
        ->and(rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, FeeReports::resolve(FeeReports::PLAN_DISCOUNTS_GIVEN, ['from' => '2026-03-01', 'to' => '2026-03-31', 'flagged' => 'late'])))->toBe([]);
});

it('counts a late-entered discount taken back since as late no more, and names each giving\'s own payment when one charge is given and taken back twice (browser fix review m3, m4)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'karma' => $karma] = rpPlanSchool();
    $range = ['from' => '2026-03-01', 'to' => '2026-04-30'];
    $karmaRows = function (array $rows): array {
        $karma = [];
        foreach ($rows as $row) {
            if (is_array($row) && ($row['name'] ?? null) === 'Karma Dorji') {
                $karma[] = [rpCell($row['amount'] ?? null), $row['receipt'] ?? null, $row['flag'] ?? null];
            }
        }

        return $karma;
    };

    // Entered on 5 April with a received-on day of 30 March: given, flagged late.
    $first = rpPayEntered($karma, 142_500, '2026-03-30', '2026-04-05 10:00:00');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    expect(rpCell(rpRow(rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, $range), __('fees.reports.plan_discounts_given.late_total'))['amount']))->toBe('Nu. 7,500.00');

    // Voided on 20 April: taken back. The discount no longer stands, so it is not late, and the late total is nothing.
    Carbon::setTestNow('2026-04-20 10:00:00');
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(VoidPayment::class)->handle($first, 'Bounced'));
    $voided = fn (FeePayment $payment): string => (string) __('fees.reports.plan_discounts_given.receipt_voided', ['receipt' => $payment->receipt_no]);
    $rows = rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, $range);
    expect($karmaRows($rows))->toBe([['Nu. 7,500.00', $voided($first), ''], ['-Nu. 7,500.00', null, __('fees.reports.plan_discounts_given.taken_back')]])
        ->and(rpCell(rpRow($rows, __('fees.reports.plan_discounts_given.late_total'))['amount']))->toBe('Nu. 0.00')
        ->and(rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, FeeReports::resolve(FeeReports::PLAN_DISCOUNTS_GIVEN, [...$range, 'flagged' => 'late'])))->toBe([]);

    // Paid again on 22 April, received-on 31 March: given again; voided on 25 April: taken back again. Each given row
    // names its own payment.
    $second = rpPayEntered($karma, 142_500, '2026-03-31', '2026-04-22 10:00:00');
    Carbon::setTestNow('2026-04-25 10:00:00');
    FeeConcessions::decideAs($school, $principal, $accountant, fn () => app(VoidPayment::class)->handle($second, 'Bounced'));
    $given = array_values(array_filter($karmaRows(rpRows(FeeReports::PLAN_DISCOUNTS_GIVEN, $range)), fn (array $row): bool => $row[0] === 'Nu. 7,500.00'));
    expect(array_column($given, 1))->toBe([$voided($first), $voided($second)])
        ->and(array_column($given, 2))->toBe(['', '']);
});

it('lists the security deposits received on the day sheet in a block of their own, apart from the fee collections total (the accountant\'s answer 14)', function (): void {
    ['pema' => $pema, 'dawa' => $dawa] = rpSchool();
    $deposit = fn (string $studentId, PaymentMethod $method, string $account, ?string $ref): FeeDeposit => app(RecordDeposit::class)->handle(
        new RecordDepositInput((string) Str::uuid7(), $studentId, Money::ngultrum(12_500), rpDay('2026-11-12'), $method, FeePayments::account($account), $ref));
    $kept = $deposit($pema->student_id, PaymentMethod::BankTransfer, '1100', 'BT-9001');
    $voided = $deposit($dawa->student_id, PaymentMethod::Cash, '1010', null);
    app(VoidDeposit::class)->handle($voided, 'Entered against the wrong student');
    $bank = LedgerChart::account('1100');
    $cash = LedgerChart::account('1010');

    $rows = rpRows(FeeReports::DAILY_COLLECTION, ['day' => '2026-11-12']);
    $names = array_column($rows, 'name');
    $heading = array_search(__('fees.reports.daily_collection.deposits'), $names, true);
    $byMethod = fn (string $method): string => (string) __('fees.reports.daily_collection.deposits_by_method', ['method' => __('fees.payment.method.'.$method)]);

    // The fee collections are as they were: the deposits are in no method's figure and not in their total.
    expect(rpCell(rpRow($rows, __('fees.reports.total'))['amount']))->toBe('Nu. 137,000.00')
        ->and(rpCell(rpRow($rows, __('fees.payment.method.cash'))['amount']))->toBe('Nu. 5,000.00')
        // Then, last, their own block: the heading, each DEP receipt in the order recorded, and their total.
        // Cash and bank are not mixed (accountant round 2 review, M6): a line for each way of paying, then the total.
        ->and($heading)->toBe(count($rows) - 6)
        ->and(array_slice($names, (int) $heading + 1))->toBe([$kept->receipt_no, $voided->receipt_no, $byMethod('bank_transfer'), $byMethod('cash'), __('fees.reports.daily_collection.deposits_total')])
        ->and([rpCell(rpRow($rows, $byMethod('bank_transfer'))['amount']), rpCell(rpRow($rows, $byMethod('bank_transfer'))['voided'])])->toBe(['Nu. 12,500.00', 'Nu. 0.00'])
        ->and([rpCell(rpRow($rows, $byMethod('cash'))['amount']), rpCell(rpRow($rows, $byMethod('cash'))['voided'])])->toBe(['Nu. 12,500.00', 'Nu. 12,500.00'])
        ->and(array_map(rpCell(...), array_intersect_key(rpRow($rows, $kept->receipt_no), array_flip(['student', 'method', 'account', 'amount', 'voided']))))
        ->toBe(['student' => 'Pema Dorji', 'method' => __('fees.payment.method.bank_transfer'), 'account' => $bank->code.' '.$bank->name, 'amount' => 'Nu. 12,500.00', 'voided' => ''])
        ->and(array_map(rpCell(...), array_intersect_key(rpRow($rows, $voided->receipt_no), array_flip(['student', 'method', 'account', 'amount', 'voided']))))
        ->toBe(['student' => 'Dawa Dorji', 'method' => __('fees.payment.method.cash'), 'account' => $cash->code.' '.$cash->name, 'amount' => 'Nu. 12,500.00', 'voided' => 'Nu. 12,500.00'])
        ->and(rpCell(rpRow($rows, __('fees.reports.daily_collection.deposits_total'))['amount']))->toBe('Nu. 25,000.00')
        ->and(rpCell(rpRow($rows, __('fees.reports.daily_collection.deposits_total'))['voided']))->toBe('Nu. 12,500.00');

    // A day with no deposit has no such block; an opening deposit, brought from the old books, is no money received.
    expect(array_column(rpRows(FeeReports::DAILY_COLLECTION, ['day' => '2026-11-13']), 'name'))->not->toContain(__('fees.reports.daily_collection.deposits'));
});
