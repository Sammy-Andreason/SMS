<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Payables\Actions\Concerns\DecidesBills;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\SchoolClock;

/**
 * Submits a draft bill (design 3.9, 6.3; D40; plan E2a, M9). Refused unless it is still a draft
 * (`form|payables.bill.not_a_draft`); without its photo while the school asks for one
 * (`photo|payables.bill.photo_required`); for an archived supplier (`supplier_id|payables.bill.supplier_archived`); with
 * no line (`lines|payables.bill.no_lines`); dated after today (`bill_date|payables.bill.date_future`) or before the
 * switch-over (`bill_date|payables.bill.before_switch_over`: a bill owed then is an opening bill, E2b); or with a line
 * on an account no longer postable (`lines|payables.bill.account_not_postable`), so the principal never approves one
 * that cannot post.
 *
 * Its submitter is the signed-in user (Auditable writes `payables.bill.submitted`), and its tier is set in the same
 * save (pilot plan B1.1): high when the school's principal's limit is set and the bill is above it
 * (BillApprovalTier::for(), by amount only), else standard; a high bill waits for a holder of payables.bill.approve_high
 * whatever the approval limit holds (a seed or a direct write may have left the two limits out of order), and so does
 * any bill when one of its makers last changed the principal's limit (spec 3.2; who moved a limit changes whether it
 * waits, never which tier decides). Then ApprovalGuard::needsApproval()
 * with its makers: above the school's approval limit it waits for the principal; and, as M9's second guard, it waits
 * whatever its amount when any of its makers (its author, an editor or its submitter: review I1) is the user who last
 * changed the limit. Both read under the setting writes' lock, which forgets what was read before it. Otherwise it is approved at once under the
 * submitter's name, as ApproveBill approves (DecidesBills::approve(), `payables.bill.approved`, then ApproveBill::post(),
 * P11).
 * payables.bill.manage. Locks (plan lock order): the school's setting writes (the limit read under it), the supplier
 * FOR UPDATE, the bill FOR UPDATE, each account FOR SHARE; approving, the month and the Poster's.
 */
final readonly class SubmitBill
{
    use DecidesBills;

    public function __construct(
        private CurrentSchool $current,
        private Settings $settings,
        private ApprovalGuard $guard,
        private SchoolClock $clock,
        private BooksSetup $books,
        private Poster $poster,
    ) {}

    public function handle(Bill $bill): Bill
    {
        $userId = AccessContext::require(PayablesPermission::BILL_MANAGE)->userId;
        $this->current->require();

        return Transactions::run(function () use ($bill, $userId): Bill {
            $this->settings->lockWrites();
            $locked = self::lockBill($bill);
            if (! $locked->status->isEditable()) {
                throw new FieldError('form', 'payables.bill.not_a_draft');
            }
            $this->assertSubmittable($locked);

            $tier = BillApprovalTier::for($locked->total_amount, $this->settings->moneyOrNull(Bill::PRINCIPAL_LIMIT_SETTING));
            $locked->forceFill(['status' => BillStatus::Submitted, 'submitted_by_user_id' => $userId, 'submitted_at' => now(), 'approval_tier' => $tier])->save();

            if (! self::waits($this->guard, $this->settings, $locked)) {
                ApproveBill::post($this->poster, $locked, self::approve($locked, $userId));
            }
            self::sync($bill, $locked);

            return $locked;
        });
    }

    /**
     * Whether $bill, its tier set, waits for a decision (or, an opening bill, for a confirmation): a high bill always; any
     * bill above the approval limit, or one of whose makers last changed it (ApprovalGuard::needsApproval, M9); and any
     * bill one of whose makers last changed the principal's limit (spec 3.2). Read under Settings::lockWrites().
     */
    public static function waits(ApprovalGuard $guard, Settings $settings, Bill $bill): bool
    {
        $makers = $bill->makers();

        return $bill->approval_tier === BillApprovalTier::High
            || $guard->needsApproval($bill, $makers)
            || in_array($settings->lastChangedBy(Bill::PRINCIPAL_LIMIT_SETTING), $makers, true);
    }

    private function assertSubmittable(Bill $locked): void
    {
        if ($locked->photo_file_id === null && $this->settings->bool(Bill::PHOTO_REQUIRED_SETTING)) {
            throw new FieldError('photo', 'payables.bill.photo_required');
        }
        if ($locked->supplier->archived_at !== null) {
            throw new FieldError('supplier_id', 'payables.bill.supplier_archived');
        }
        if ($locked->lines->isEmpty()) {
            throw new FieldError('lines', 'payables.bill.no_lines');
        }
        if ($locked->bill_date->toDateString() > $this->clock->today()->toDateString()) {
            throw new FieldError('bill_date', 'payables.bill.date_future');
        }
        $switchOver = $this->books->switchOverDate() ?? throw new FieldError('form', 'payables.start.books_not_set_up');
        if ($locked->bill_date->toDateString() < $switchOver->toDateString()) {
            throw new FieldError('bill_date', 'payables.bill.before_switch_over');
        }
        self::assertAccountsPostable($locked);
    }
}
