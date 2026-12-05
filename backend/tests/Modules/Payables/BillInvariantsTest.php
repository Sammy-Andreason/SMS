<?php

declare(strict_types=1);

use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Platform\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;

/*
 * What the database holds of a bill whatever writes it (plan M8, A4), as sms_app: an approved bill and its lines never
 * change but by the void E2b adds; a rejected one never changes at all; the lines add up to the total at commit; and
 * two approvals at once decide it once.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('an approved bill cannot be edited', function (): void {
    Bills::books();
    $bill = Bills::submitted(Bills::supplier(), 4_500);
    $line = $bill->lines()->sole();
    expect($bill->status)->toBe(BillStatus::Approved);

    // The row: what it says, what was decided, and back to a draft.
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['description' => 'Changed']), 'bills_freeze');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['total_amount' => 1]), 'bills_decided');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['bill_date' => '2026-11-09']), 'bills_freeze');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['status' => 'draft']), 'bills_status_as_decided');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['status' => 'rejected', 'decision' => 'rejected']), 'bills_decided');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['entry_date' => null]), 'bills_entry_when_approved');
    expect(fn () => DB::transaction(fn () => DB::table('bills')->where('id', $bill->id)->delete()))->toThrow(QueryException::class);

    // Its lines: changed, removed, or one added.
    expectViolation(fn () => DB::table('bill_lines')->where('id', $line->id)->update(['description' => 'Changed']), 'bill_lines_open_bill');
    expectViolation(fn () => DB::table('bill_lines')->where('id', $line->id)->delete(), 'bill_lines_open_bill');
    expectViolation(fn () => BillLine::factory()->create(['bill_id' => $bill->id, 'line_no' => 2]), 'bill_lines_open_bill');

    // A bill waiting for the principal keeps its lines too, and what it says (review m10).
    $waiting = Bills::submitted(Bills::supplier('Tashi Hardware'), 40_000);
    expectViolation(fn () => DB::table('bill_lines')->where('bill_id', $waiting->id)->update(['amount' => 1]), 'bill_lines_open_bill');
    foreach (['description' => 'Changed', 'bill_date' => '2026-11-09', 'due_on' => '2026-12-31', 'supplier_bill_no' => 'X-1', 'photo_file_id' => null] as $column => $value) {
        expectViolation(fn () => DB::table('bills')->where('id', $waiting->id)->update([$column => $value]), 'bills_submitted_held');
    }

    // The other checks: a due date before the bill, an entry date on a draft, a void half written.
    $draft = Bills::draft(Bills::supplier('Pelden Traders'));
    expectViolation(fn () => DB::table('bills')->where('id', $draft->id)->update(['due_on' => '2026-11-01']), 'bills_due_not_before_bill');
    expectViolation(fn () => DB::table('bills')->where('id', $draft->id)->update(['entry_date' => '2026-11-10']), 'bills_entry_when_approved');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['status' => 'void']), 'bills_void_complete');
});

it('lines must add up to the total', function (): void {
    Bills::books();
    $bill = Bills::draft(Bills::supplier(), [Bills::line('5120', 4_500), Bills::line('5230', 8_000)]);

    // A line more, a total changed with a line written, or a line taken away and another written: refused at commit.
    expectViolation(fn () => BillLine::factory()->create(['bill_id' => $bill->id, 'line_no' => 3, 'amount' => Money::ngultrum(1), 'expense_account_id' => LedgerChart::account('5120')->id]), 'bill_lines_sum', atCommit: true);
    expectViolation(function () use ($bill): void {
        DB::table('bills')->where('id', $bill->id)->update(['total_amount' => 1]);
        BillLine::factory()->create(['bill_id' => $bill->id, 'line_no' => 3, 'amount' => Money::ngultrum(1), 'expense_account_id' => LedgerChart::account('5120')->id]);
    }, 'bill_lines_sum', atCommit: true);

    // A bill with no line at all is refused too.
    expectViolation(fn () => Bill::factory()->create(), 'bill_lines_sum_count', atCommit: true);

    // Positive amounts only, on the lines and the bill.
    expectViolation(fn () => DB::table('bill_lines')->where('bill_id', $bill->id)->where('line_no', 1)->update(['amount' => 0]), 'bill_lines_amount_sign');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['total_amount' => 0]), 'bills_total_amount_sign');
});

it('a rejected bill cannot be voided or changed by the database', function (): void {
    [$school, $accountant] = Bills::books();
    $bill = Bills::submitted(Bills::supplier(), 40_000);
    $principal = Bills::principal($school);
    app(RejectBill::class)->handle($bill, 'Not ours');

    // Voided (with every void detail, as an approved one's void would be), its status alone, or anything else: refused.
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['status' => 'void', 'voided_at' => now(), 'voided_by_user_id' => $principal->id, 'void_reason' => 'Gone']), 'bills_rejected_final');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['description' => 'Changed']), 'bills_rejected_final');
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['photo_file_id' => null]), 'bills_rejected_final');
    expectViolation(fn () => DB::table('bill_lines')->where('bill_id', $bill->id)->update(['description' => 'Changed']), 'bill_lines_open_bill');

    // Taking the decision back (to resubmit it) is refused by the decision's own guard, which runs first.
    expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['decision' => null, 'decided_at' => null, 'decided_by_user_id' => null, 'status' => 'submitted']), 'bills_decided');

    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => app(SubmitBill::class)->handle($bill)))->toBe('form|payables.bill.not_a_draft')
        ->and($bill->fresh()?->status)->toBe(BillStatus::Rejected);
});
