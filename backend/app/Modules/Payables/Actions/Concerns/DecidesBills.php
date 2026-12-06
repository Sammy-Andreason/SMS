<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions\Concerns;

use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\PostingRefused;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * What the bill approval Actions share (design 3.9, 6.3; plan E2a, M8, M9): a submitted bill locked for a decision,
 * its accounts checked, and the approval itself, the same whether the principal decides it (ApproveBill) or a bill at or
 * below the limit is approved when it is submitted (SubmitBill). The posting (P11) is ApproveBill::post(), which both
 * call after approve(), so an Action names the recipe it posts (the money harness reaches it through them).
 */
trait DecidesBills
{
    use LocksBills;

    /**
     * A submitted bill about to be decided by $userId (design 6.3): locked, refused unless it still waits
     * (`decision|payables.bill.not_submitted`: a second click, or another approver first), asked of the guard (the
     * permission, never its submitter, D34), and never by any other of its makers either (its author or any editor:
     * the ruling on makers).
     */
    private static function lockDecidable(ApprovalGuard $guard, Bill $bill, string $userId): Bill
    {
        $locked = self::lockBill($bill);
        if ($locked->status !== BillStatus::Submitted) {
            throw new FieldError('decision', 'payables.bill.not_submitted');
        }
        $guard->assertMayDecide($locked);
        if (in_array($userId, $locked->makers(), true)) {
            throw new ApprovalRefused(ApprovalRefused::MAKER);
        }

        return $locked;
    }

    /**
     * Refuses a line on an account a bill can no longer be charged to (archived, or made a group or money account since
     * it was saved), each held FOR SHARE until the bill is posted (`lines|payables.bill.account_not_postable`): the
     * Poster's lines trigger would otherwise answer with a raw error.
     */
    private static function assertAccountsPostable(Bill $locked): void
    {
        $chart = app(ChartAccounts::class);
        foreach ($locked->lines as $line) {
            if (! $chart->lockPostable($line->expense_account_id, AccountFilter::purchase())) {
                throw new FieldError('lines', 'payables.bill.account_not_postable');
            }
        }
    }

    /**
     * Approves $locked, a submitted bill, under $deciderId (ruling 5), and returns the day it is to post on: its
     * accounts held postable, then the month of its bill date held open (step 6) and that date; that month closed
     * (also when a close got to it first, the lock waiting for it: review m13), or in no month of the books, the
     * school's today's month held open instead and today, the bill date kept for ageing. Today's month closed too is
     * `entry_date|ledger.period_closed`. Auditable writes `payables.bill.approved`; the caller posts P11 next
     * (ApproveBill::post(), step 8).
     */
    private static function approve(Bill $locked, string $deciderId): CarbonImmutable
    {
        self::assertAccountsPostable($locked);
        $periods = app(Periods::class);
        $entryDate = $locked->bill_date;
        try {
            $periods->lockOpen($entryDate);
        } catch (PostingRefused) {
            $entryDate = app(SchoolClock::class)->today();
            $periods->lockOpen($entryDate);
        }

        self::markApproved($locked, $deciderId, $entryDate);

        return $entryDate;
    }

    /**
     * $bill approved under $deciderId, to post on $entryDate (its month held open by the caller): every bill's approval,
     * a decision on a submitted bill (approve()) or an opening bill just written (RecordOpeningBill, plan E2b, P12: nobody
     * decides it, so no maker rule is asked; the recorder stands as its decider, as the CHECK `decision_complete` needs
     * one). Auditable writes `payables.bill.approved`.
     */
    private static function markApproved(Bill $bill, string $deciderId, CarbonImmutable $entryDate): void
    {
        $bill->forceFill([
            'status' => BillStatus::Approved,
            'decided_by_user_id' => $deciderId,
            'decided_at' => now(),
            'decision' => ApprovalDecision::Approved,
            'entry_date' => $entryDate->toDateString(),
        ])->save();
    }
}
