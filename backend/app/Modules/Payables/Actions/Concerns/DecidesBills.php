<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions\Concerns;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Models\Supplier;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;

/**
 * What the bill Actions share (design 3.9, 6.3; plan E2a, M8, M9): the supplier and the bill locked in the plan's
 * order, the caller's bill brought up to date, a decision, and the approval itself, the same whether the principal
 * decides it (ApproveBill) or a bill at or below the limit is approved when it is submitted (SubmitBill). The posting is
 * the Actions' own ($post), so each names the recipe it posts (the money harness reaches it through them).
 */
trait DecidesBills
{
    /**
     * The suppliers $supplierIds FOR UPDATE in id order (lock order step 2: all payables work for one supplier is
     * serialised), then $bill FOR UPDATE with its lines and supplier (step 4). Its supplier is among those locked, or
     * locked after when a draft was moved to another supplier meanwhile (a draft's work only).
     *
     * @param  list<string>  $supplierIds  others to lock with the bill's own (a draft moved to another supplier)
     */
    private static function lockBill(Bill $bill, array $supplierIds = []): Bill
    {
        $own = Bill::query()->whereKey($bill->id)->value('supplier_id');
        $locked = self::lockSuppliers([...$supplierIds, ...(is_string($own) ? [$own] : [])]);
        $row = Bill::query()->with(['lines', 'supplier'])->lockForUpdate()->findOrFail($bill->id);
        if (! in_array($row->supplier_id, $locked, true)) {
            self::lockSuppliers([$row->supplier_id]);
        }

        return $row;
    }

    /**
     * The suppliers $ids FOR UPDATE, in id order; the ids of those found.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function lockSuppliers(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return array_values(Supplier::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id'])->map(fn (Supplier $supplier): string => $supplier->id)->all());
    }

    /** The caller's $bill as the Action left its locked copy. */
    private static function sync(Bill $bill, Bill $locked): void
    {
        $bill->setRawAttributes($locked->getAttributes(), true);
        $bill->setRelation('lines', $locked->lines);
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
            if (! $chart->lockPurchaseAccount($line->expense_account_id)) {
                throw new FieldError('lines', 'payables.bill.account_not_postable');
            }
        }
    }

    /**
     * A submitted bill decided by the signed-in user (design 6.3): locked, refused unless it still waits
     * (`decision|payables.bill.not_submitted`: a second click, or another approver first), asked of the guard (the
     * permission, never its maker, D34), then approved (approve(), posting through $post) or rejected with the reason
     * on its row and its audit event.
     *
     * @param  (Closure(Bill, CarbonImmutable): mixed)|null  $post
     */
    private static function decide(ApprovalGuard $guard, Bill $bill, ApprovalDecision $decision, ?string $reason = null, ?Closure $post = null): Bill
    {
        $userId = AccessContext::requireUser()->userId;
        $locked = self::lockBill($bill);
        if ($locked->status !== BillStatus::Submitted) {
            throw new FieldError('decision', 'payables.bill.not_submitted');
        }
        $guard->assertMayDecide($locked);

        if ($decision === ApprovalDecision::Approved && $post !== null) {
            self::approve($locked, $userId, $post);
        } else {
            $locked->forceFill([
                'status' => BillStatus::Rejected,
                'decided_by_user_id' => $userId,
                'decided_at' => now(),
                'decision' => ApprovalDecision::Rejected,
                'decision_reason' => $reason,
            ])->withAuditReason($reason)->save();
        }
        self::sync($bill, $locked);

        return $locked;
    }

    /**
     * Approves $locked, a submitted bill, under $deciderId (ruling 5): posted on its bill date while that month is
     * open, else on the school's today, the bill date kept for ageing; its accounts held postable, then that month
     * held open (step 6), the bill approved (Auditable writes `payables.bill.approved`), then $post posts P11 on
     * the entry date (step 8). A month that is closed for today too is `entry_date|ledger.period_closed`.
     *
     * @param  Closure(Bill, CarbonImmutable): mixed  $post
     */
    private static function approve(Bill $locked, string $deciderId, Closure $post): void
    {
        self::assertAccountsPostable($locked);
        $periods = app(Periods::class);
        $entryDate = $periods->isOpen($locked->bill_date) ? $locked->bill_date : app(SchoolClock::class)->today();
        $periods->lockOpen($entryDate);

        $locked->forceFill([
            'status' => BillStatus::Approved,
            'decided_by_user_id' => $deciderId,
            'decided_at' => now(),
            'decision' => ApprovalDecision::Approved,
            'entry_date' => $entryDate->toDateString(),
        ])->save();
        $post($locked, $entryDate);
    }

    /**
     * $locked's lines as P11 takes them.
     *
     * @return list<array{account_id: string, amount: Money}>
     */
    private static function postingLines(Bill $locked): array
    {
        return array_values($locked->lines->map(fn (BillLine $line): array => ['account_id' => $line->expense_account_id, 'amount' => $line->amount])->all());
    }

    /** The journal's description: the supplier, its own bill number when it has one, and what the bill is for. */
    private static function journalText(Bill $locked): string
    {
        return $locked->supplier_bill_no === null
            ? (string) __('payables.bill.journal', ['supplier' => $locked->supplier->name, 'description' => $locked->description])
            : (string) __('payables.bill.journal_numbered', ['supplier' => $locked->supplier->name, 'number' => $locked->supplier_bill_no, 'description' => $locked->description]);
    }
}
