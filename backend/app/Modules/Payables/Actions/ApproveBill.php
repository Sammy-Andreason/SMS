<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\JournalRef;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Payables\Actions\Concerns\DecidesBills;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Posting\BillApproved;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Approves a bill waiting above the school's limit (design 6.3; D37, D40; plan E2a): by a holder of its tier's
 * permission (payables.bill.approve, or payables.bill.approve_high for a high bill: Bill::approvalRule(), pilot plan
 * B1.1; asked by the guard under the bill's lock) who is none of its makers (its author, an editor or its submitter), even one holding both
 * roles (ApprovalGuard, D34; the ruling on makers). Refused unless it still
 * waits (`decision|payables.bill.not_submitted`). Posts P11 on the bill date while its month is open, else on today
 * (ruling 5; DecidesBills::approve(), then post()); Auditable writes `payables.bill.approved`. Locks: the supplier FOR UPDATE, the
 * bill FOR UPDATE, each account FOR SHARE, the month, then the Poster's.
 */
final readonly class ApproveBill
{
    use DecidesBills;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard, private Poster $poster) {}

    public function handle(Bill $bill): Bill
    {
        $userId = AccessContext::requireUser()->userId;
        $this->current->require();

        return Transactions::run(function () use ($bill, $userId): Bill {
            $locked = self::lockDecidable($this->guard, $bill, $userId);
            self::post($this->poster, $locked, self::approve($locked, $userId));
            self::sync($bill, $locked);

            return $locked;
        });
    }

    /**
     * Posts P11 for $approved, a bill just approved, on $entryDate (step 8): each line's account debited, accounts
     * payable credited for the supplier; described by the supplier, its own number when it has one, and what it is
     * for. SubmitBill posts an automatic approval through here too, so the recipe is written once.
     */
    public static function post(Poster $poster, Bill $approved, CarbonImmutable $entryDate): JournalRef
    {
        if ($approved->status !== BillStatus::Approved) {
            throw new LogicException("Bill {$approved->id} is {$approved->status->value}: only an approved bill posts P11.");
        }
        $lines = array_values($approved->lines->map(fn (BillLine $line): array => ['account_id' => $line->expense_account_id, 'amount' => $line->amount])->all());
        $description = $approved->supplier_bill_no === null
            ? (string) __('payables.bill.journal', ['supplier' => $approved->supplier->name, 'description' => $approved->description])
            : (string) __('payables.bill.journal_numbered', ['supplier' => $approved->supplier->name, 'number' => $approved->supplier_bill_no, 'description' => $approved->description]);

        return $poster->post(BillApproved::request($approved->id, $approved->supplier_id, $lines, $entryDate, $description));
    }
}
