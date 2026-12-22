<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\MarkRefundPaid;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Fees\Support\ReceiptNumbers;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\DepositReleases;
use Tests\Support\FeeConcessions;
use Tests\Support\FeePayments;

/*
 * Fees' four number formats never share a pattern (final review C, C2): a receipt, a payment from the security deposit
 * (a release's fees part, numbered from the deposit counter) and an opening credit are all numbered into
 * fee_payments.receipt_no, unique per school, so two formats alike would give two counters the same numbers and the
 * second save would fail; a refund's number is kept apart too, as the clerk reads it.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('would collide in fee_payments when the deposit format equals the receipt format (the case the guard exists for)', function (): void {
    ['school' => $school, 'student' => $student, 'principal' => $principal, 'accountant' => $accountant] = DepositReleases::school();
    // Stored before the guard, written to its row. The deposit took the deposit counter's first number (in its own
    // table); a second receipt takes RCT-2026-000002, and the payment from the deposit is numbered the same.
    SchoolSetting::query()->create(['key' => DepositNumbers::FORMAT, 'value' => 'RCT-{FY}-{000000}']);
    app(Settings::class)->forget();
    expect(FeePayments::record([[$student, 500]], on: '2026-11-15', ref: 'MB-NFG-1')->receipt_no)->toBe('RCT-2026-000002');

    expect(fn () => DepositReleases::approved($school, $student, $principal, $accountant))->toThrow(UniqueConstraintViolationException::class);
});

it('refuses saving any of the four formats equal to another, stored or saved with it, and takes distinct ones', function (string $key, string $other): void {
    ['school' => $school] = DepositReleases::school();
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::SchoolAdmin, Role::Accountant));
    $taken = app(Settings::class)->string($other);

    expect(refusedWith(fn () => app(SaveSetting::class)->handle($key, $taken)))->toBe("{$key}|fees.setup.number_format_taken")
        ->and(refusedWith(fn () => app(SaveSetting::class)->handle($key, 'NEW-{FY}-{0000}')))->toBeNull()
        ->and(app(Settings::class)->fresh($key)->string($key))->toBe('NEW-{FY}-{0000}');
})->with([
    'deposit as receipt' => [DepositNumbers::FORMAT, ReceiptNumbers::FORMAT],
    'receipt as deposit' => [ReceiptNumbers::FORMAT, DepositNumbers::FORMAT],
    'opening as receipt' => [RecordOpeningCredit::FORMAT, ReceiptNumbers::FORMAT],
    'deposit as opening' => [DepositNumbers::FORMAT, RecordOpeningCredit::FORMAT],
    'refund as receipt' => [MarkRefundPaid::FORMAT, ReceiptNumbers::FORMAT],
]);

it('refuses two formats saved alike in one save', function (): void {
    ['school' => $school] = DepositReleases::school();
    ActsInSchool::signedIn($school, FeeConcessions::userWith($school, Role::SchoolAdmin, Role::Accountant));

    expect(fn () => app(SaveSetting::class)->many([ReceiptNumbers::FORMAT => 'X-{FY}-{0000}', DepositNumbers::FORMAT => 'X-{FY}-{0000}']))
        ->toThrow(FieldError::class);
});
