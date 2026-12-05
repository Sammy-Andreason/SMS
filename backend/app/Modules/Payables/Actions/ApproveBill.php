<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Payables\Actions\Concerns\DecidesBills;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Posting\BillApproved;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Approves a bill waiting above the school's limit (design 6.3; D37, D40; plan E2a): by a holder of
 * payables.bill.approve who did not submit it, even one holding both roles (ApprovalGuard, D34). Refused unless it still
 * waits (`decision|payables.bill.not_submitted`). Posts P11 on the bill date while its month is open, else on today
 * (ruling 5; DecidesBills::approve()); Auditable writes `payables.bill.approved`. Locks: the supplier FOR UPDATE, the
 * bill FOR UPDATE, each account FOR SHARE, the month, then the Poster's.
 */
final readonly class ApproveBill
{
    use DecidesBills;

    public function __construct(private CurrentSchool $current, private ApprovalGuard $guard, private Poster $poster) {}

    public function handle(Bill $bill): Bill
    {
        $this->current->require();

        return Transactions::run(fn (): Bill => self::decide($this->guard, $bill, ApprovalDecision::Approved, post: fn (Bill $approved, CarbonImmutable $entryDate) => $this->poster->post(
            BillApproved::request($approved->id, $approved->supplier_id, self::postingLines($approved), $entryDate, self::journalText($approved)),
        )));
    }
}
