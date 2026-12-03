<?php

declare(strict_types=1);

use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\Money\ChecksBooksAfterEach;

/*
 * What the database holds of payments for any writer (design 5.2), tried as sms_app, the app's own role: a recorded
 * payment changes only its void columns and its stored receipt, each once; its lines and allocations never change;
 * the lines add up to it; an allocation never takes a charge or a line beyond its amount.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('a recorded payment changes only its void columns and receipt file, once', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 20_000]]);
    $row = fn () => DB::table('fee_payments')->where('id', $payment->id);

    // Every other column is frozen: the amount, the dates, the number, the reference, the note, who recorded it.
    foreach (['amount' => 1, 'received_on' => '2026-03-11', 'entry_date' => '2026-03-13', 'receipt_no' => 'RCT-2026-999999', 'bank_ref' => 'MB-9', 'bank_ref_key' => 'MB9', 'note' => 'changed', 'method' => 'mpay', 'payload_hash' => 'x'] as $column => $value) {
        expectViolation(fn () => $row()->update([$column => $value]), 'fee_payments_freeze');
    }

    // The void columns are set together, once; then they never change.
    expectViolation(fn () => $row()->update(['voided_at' => now()]), 'fee_payments_void_complete');
    $row()->update(['voided_at' => now(), 'voided_by_user_id' => $accountant->id, 'void_reason' => 'Entered twice']);
    // Set by hand to test the trigger, with no journal reversed (VoidPayment does both): the books are left unchecked.
    ChecksBooksAfterEach::leaveUnchecked('the void columns set by hand, with no reversal, to test the freeze trigger');
    expectViolation(fn () => $row()->update(['void_reason' => 'Another reason']), 'fee_payments_freeze');

    // The stored receipt, once (C8 sets it after the commit).
    $file = StoredFile::factory()->create();
    $row()->update(['receipt_file_id' => $file->id]);
    expectViolation(fn () => $row()->update(['receipt_file_id' => StoredFile::factory()->create()->id]), 'fee_payments_freeze');

    // Never removed; and its lines and allocations never change or go.
    expect(fn () => DB::transaction(fn () => $row()->delete()))->toThrow(QueryException::class, 'permission denied');
    expect(fn () => DB::transaction(fn () => DB::table('fee_payment_lines')->update(['amount' => 1])))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => DB::table('fee_payment_lines')->delete()))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => DB::table('fee_allocations')->update(['amount' => 1])))->toThrow(QueryException::class, 'permission denied')
        ->and(fn () => DB::transaction(fn () => DB::table('fee_allocations')->delete()))->toThrow(QueryException::class, 'permission denied');
    asOwnerPastTriggers([], function () use ($payment): void {
        expectViolation(fn () => DB::table('fee_payment_lines')->where('fee_payment_id', $payment->id)->update(['amount' => 1]), 'fee_payment_lines_insert_only');
        expectViolation(fn () => DB::table('fee_allocations')->update(['amount' => 1]), 'fee_allocations_insert_only');
    });
});

it('refuses lines that do not add up to the payment', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $payment = fn (): FeePayment => FeePayment::factory()->create(['amount' => Money::ngultrum(14_000)]);

    // Short of it, over it, or no line at all: refused when the lines are checked (at commit, or when the Action asks).
    expectViolation(fn () => FeePaymentLine::factory()->create(['fee_payment_id' => $payment()->id, 'student_id' => $pema->student_id, 'amount' => Money::ngultrum(10_000)]), 'fee_payment_lines_sum', atCommit: true);
    expectViolation(function () use ($payment, $pema): void {
        $p = $payment();
        FeePaymentLine::factory()->create(['fee_payment_id' => $p->id, 'student_id' => $pema->student_id, 'amount' => Money::ngultrum(10_000)]);
        FeePaymentLine::factory()->create(['fee_payment_id' => $p->id, 'amount' => Money::ngultrum(5_000)]);
    }, 'fee_payment_lines_sum', atCommit: true);
    expectViolation(fn () => $payment(), 'fee_payment_lines_sum_count', atCommit: true);

    // A student once per payment, and two lines that add up to it are fine.
    expectViolation(function () use ($payment, $pema): void {
        $p = $payment();
        FeePaymentLine::factory()->create(['fee_payment_id' => $p->id, 'student_id' => $pema->student_id, 'amount' => Money::ngultrum(7_000)]);
        FeePaymentLine::factory()->create(['fee_payment_id' => $p->id, 'student_id' => $pema->student_id, 'amount' => Money::ngultrum(7_000)]);
    }, 'fee_payment_lines_school_id_fee_payment_id_student_id_unique');
    $p = $payment();
    FeePaymentLine::factory()->create(['fee_payment_id' => $p->id, 'student_id' => $pema->student_id, 'amount' => Money::ngultrum(9_000)]);
    FeePaymentLine::factory()->create(['fee_payment_id' => $p->id, 'amount' => Money::ngultrum(5_000)]);
    runDeferredChecks();
    expect($p->lines()->count())->toBe(2);

    // A factory payment has no journal: the books are not checked after this test.
    ChecksBooksAfterEach::leaveUnchecked('factory payments with no journal');
});

it('refuses a reference that does not fit the method, and a deposit account on an opening credit only', function (): void {
    FeePayments::school();

    expectViolation(fn () => FeePayment::factory()->create(['method' => PaymentMethod::Mbob]), 'fee_payments_reference_by_method');
    expectViolation(fn () => FeePayment::factory()->create(['method' => PaymentMethod::Cash, 'bank_ref' => 'X1', 'bank_ref_key' => 'X1']), 'fee_payments_reference_by_method');
    expectViolation(fn () => FeePayment::factory()->create(['method' => PaymentMethod::Mbob, 'bank_ref' => 'X1']), 'fee_payments_reference_key_with_reference');
    expectViolation(fn () => FeePayment::factory()->create(['method' => PaymentMethod::Opening]), 'fee_payments_deposit_account_unless_opening');
    expectViolation(fn () => FeePayment::factory()->create(['received_on' => '2026-03-02']), 'fee_payments_entry_not_before_received');
    expectViolation(fn () => FeePayment::factory()->create(['amount' => Money::zero()]), 'fee_payments_amount_sign');

    // The same journal number on one account while both stand; a voided one, or a cheque, does not count.
    $account = FeePayments::account();
    $first = FeePayment::factory()->create(['method' => PaymentMethod::Mbob, 'deposit_account_id' => $account, 'bank_ref' => 'MB-1', 'bank_ref_key' => 'MB1']);
    expectViolation(fn () => FeePayment::factory()->create(['method' => PaymentMethod::Mpay, 'deposit_account_id' => $account, 'bank_ref' => 'mb1', 'bank_ref_key' => 'MB1']), 'fee_payments_bank_ref_once');
    expectViolation(fn () => FeePayment::factory()->create(['receipt_no' => $first->receipt_no]), 'fee_payments_school_id_receipt_no_unique');
    FeePayment::factory()->create(['method' => PaymentMethod::Cheque, 'deposit_account_id' => $account, 'bank_ref' => 'MB1', 'bank_ref_key' => 'MB1']);
    DB::table('fee_payments')->where('id', $first->id)->update(['voided_at' => now(), 'voided_by_user_id' => $first->recorded_by_user_id, 'void_reason' => 'Bounced']);
    expect(FeePayment::factory()->create(['method' => PaymentMethod::Mbob, 'deposit_account_id' => $account, 'bank_ref' => 'MB1', 'bank_ref_key' => 'MB1'])->exists)->toBeTrue();

    // Factory payments have no lines or journal: the books are not checked after this test.
    ChecksBooksAfterEach::leaveUnchecked('factory payments with no lines or journal');
});

it('refuses an allocation beyond the charge or the line', function (): void {
    ['pema' => $pema, 'section' => $section, 'accountant' => $accountant] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 20_000]]);
    $line = FeePaymentLine::query()->sole();
    $march = FeeCharge::query()->sole();
    $allocate = fn (FeeCharge $charge, int $ngultrum, ?FeePaymentLine $from = null) => FeeAllocation::query()->create([
        'fee_payment_line_id' => ($from ?? $line)->id, 'fee_charge_id' => $charge->id, 'amount' => Money::ngultrum($ngultrum),
        'allocated_on' => '2026-04-05', 'at_receipt' => false, 'by_user_id' => $accountant->id,
    ]);

    // March is settled by the payment: not one chhetrum more, by an allocation or an adjustment.
    expectViolation(fn () => $allocate($march, 1), 'fee_allocations_not_over_settled');
    expectViolation(fn () => FeeChargeAdjustment::factory()->create(['fee_charge_id' => $march->id, 'amount' => Money::chhetrum(1), 'effective_on' => '2026-04-05']), 'fee_charge_adjustments_not_over_settled');

    // The line has Nu. 6,000 left: April may take that, not Nu. 6,001.
    FeeDues::generate($pema, '2026-04-01');
    $april = FeeCharge::query()->where('covers_from', '2026-04-01')->sole();
    expectViolation(fn () => FeeAllocation::query()->create([
        'fee_payment_line_id' => $line->id, 'fee_charge_id' => $april->id, 'amount' => Money::ngultrum(6_000)->plus(Money::chhetrum(1)),
        'allocated_on' => '2026-04-05', 'at_receipt' => false, 'by_user_id' => $accountant->id,
    ]), 'fee_allocations_within_line');

    // Another child's charge from Pema's line: refused (the line's student is the charge's).
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    expectViolation(fn () => $allocate(FeeCharge::query()->where('student_id', $karma->student_id)->sole(), 1), 'fee_allocations_student_matches');

    // A release must release another, and only once (C9 writes them).
    expectViolation(function () use ($line, $march, $accountant): void {
        $id = (string) Str::uuid7();
        (new FeeAllocation([
            'fee_payment_line_id' => $line->id, 'fee_charge_id' => $march->id, 'amount' => Money::chhetrum(1),
            'allocated_on' => '2026-04-05', 'at_receipt' => false, 'by_user_id' => $accountant->id, 'releases_allocation_id' => $id,
        ]))->forceFill(['id' => $id])->save();
    }, 'fee_allocations_releases_another');
    expect($payment->exists)->toBeTrue();
});

it('the database names the methods that carry a reference exactly as PaymentMethod does', function (): void {
    // The migration writes the method list as SQL; this ties it to the enum (simplify #6: 000016 already ran on dev).
    $check = implode(' ', dbStrings("select pg_get_constraintdef(oid) from pg_constraint where conname = 'fee_payments_reference_by_method'"));
    preg_match_all("/'([a-z_]+)'/", $check, $named);
    $needing = array_map(fn (PaymentMethod $m): string => $m->value, array_values(array_filter(PaymentMethod::cases(), fn (PaymentMethod $m): bool => $m->needsReference())));
    sort($needing);
    $listed = array_values(array_unique($named[1]));
    sort($listed);

    $index = implode(' ', dbStrings("select indexdef from pg_indexes where indexname = 'fee_payments_bank_ref_once'"));

    expect($listed)->toBe($needing)
        ->and($index)->toContain("'".PaymentMethod::Cheque->value."'");
});
