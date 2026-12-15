<?php

declare(strict_types=1);

namespace App\Modules\Payables\Database\Factories;

use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use LogicException;

/**
 * A draft bill of Nu. 4,500 from a new supplier, dated 10 November 2026 and due the same day, with no photo. Its lines
 * (BillLineFactory) are the caller's: the database checks at commit that it has some and that they add up to it
 * (linesSumTo). SaveBill is what writes a real one.
 *
 * @extends Factory<Bill>
 */
class BillFactory extends Factory
{
    protected $model = Bill::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'supplier_id' => SupplierFactory::new(),
            'supplier_bill_no' => null,
            'bill_date' => '2026-11-10',
            'due_on' => '2026-11-10',
            'description' => 'Stationery for the office',
            'total_amount' => Money::ngultrum(4_500),
            'photo_file_id' => null,
            'status' => BillStatus::Draft,
        ];
    }

    /**
     * The bills the approval guard rail runs (ApprovalsTest): a bill's rule is its tier's (pilot plan B1.1), so one of
     * each, the plain one standard.
     *
     * @return list<static>
     */
    public function approvalVariants(): array
    {
        return [$this, $this->state(['approval_tier' => BillApprovalTier::High])];
    }

    /**
     * Submitted by a new user and approved at once under their name, as SubmitBill approves a bill at or below the
     * school's approval limit (ApprovalGuard::needsApproval() decides, D40); without its journal (P11 is the Actions').
     * Written as a draft first: a bill is never decided in the row that creates it (`bills_decided`).
     */
    public function approved(): static
    {
        return $this->afterCreating(function (Bill $bill): void {
            $submitter = User::factory()->createOne();
            if (app(ApprovalGuard::class)->needsApproval($bill, [$submitter->id])) {
                throw new LogicException('A bill above the approval limit is not approved at once.');
            }
            $bill->forceFill([
                'status' => BillStatus::Approved,
                'submitted_by_user_id' => $submitter->id,
                'submitted_at' => now(),
                'decision' => ApprovalDecision::Approved,
                'decided_by_user_id' => $submitter->id,
                'decided_at' => now(),
                'entry_date' => $bill->bill_date,
            ])->save();
        });
    }
}
