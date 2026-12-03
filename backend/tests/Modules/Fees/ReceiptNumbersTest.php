<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Platform\Settings\Models\SchoolSetting;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;

/*
 * Receipt numbers (D28; moved here from C8, plan N10): taken from the school's gapless counter in the payment's own
 * transaction, per financial year, in the receipt format; a refused payment takes none.
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('receipt numbers are gapless per financial year', function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    ['pema' => $pema] = FeePayments::school();
    // Into the new year: financial years run January to December (D28 numbers restart each one).
    Carbon::setTestNow('2027-01-10 10:00:00');
    $s = $pema->student_id;

    $numbers = [FeePayments::record([[$s, 14_000]], on: '2026-12-01', ref: 'MB-1')->receipt_no];
    // Refusals take no number: a duplicate journal number, a date in a closed month.
    expect(refusedWith(fn () => FeePayments::record([[$s, 1]], on: '2026-12-02', ref: 'MB-1')))->toBe('bank_ref|fees.payment.duplicate_reference');
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    expect(refusedWith(fn () => FeePayments::record([[$s, 1]], on: '2026-11-30', ref: 'MB-2')))->toBe('received_on|fees.payment.period_closed');
    $numbers[] = FeePayments::record([[$s, 1]], on: '2026-12-31', ref: 'MB-3')->receipt_no;
    // The new year starts again from one, by its own name; the old year carries on where it was.
    $numbers[] = FeePayments::record([[$s, 1]], on: '2027-01-02', ref: 'MB-4')->receipt_no;
    $numbers[] = FeePayments::record([[$s, 1]], on: '2026-12-15', ref: 'MB-5')->receipt_no;

    // The school's own format (fees.receipt.format), from the next number on.
    SchoolSetting::query()->create(['key' => RecordPayment::RECEIPT_FORMAT, 'value' => 'R/{FY}/{0000}']);
    $numbers[] = FeePayments::record([[$s, 1]], on: '2027-01-03', ref: 'MB-6')->receipt_no;

    expect($numbers)->toBe(['RCT-2026-000001', 'RCT-2026-000002', 'RCT-2027-000001', 'RCT-2026-000003', 'R/2027/0002']);
});
