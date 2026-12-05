<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Payables\Actions\Concerns\DecidesBills;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Copies a rejected bill to a new draft (plan M8, ruling 8: a rejected bill is final; it is corrected by a copy, which
 * the principal then sees as a new request): its supplier, the supplier's number, its dates, description, photo (the
 * same stored file) and lines. Only a rejected bill is copied (`form|payables.bill.copy_rejected_only`), read again
 * under its supplier's lock; its number must still be free of the supplier's other bills that stand (DuplicateBillNumber:
 * a rejected bill frees it, so another may have taken it since). payables.bill.manage.
 */
final readonly class CopyBill
{
    use DecidesBills;

    public function __construct(private CurrentSchool $current) {}

    public function handle(Bill $rejected): Bill
    {
        AccessContext::require(PayablesPermission::BILL_MANAGE);
        $this->current->require();

        return Transactions::run(function () use ($rejected): Bill {
            $rejected = self::lockBill($rejected);
            if ($rejected->status !== BillStatus::Rejected) {
                throw new FieldError('form', 'payables.bill.copy_rejected_only');
            }
            SaveBill::assertNumberFree($rejected->supplier_id, $rejected->supplier_bill_no, null);

            $copy = new Bill([
                'supplier_id' => $rejected->supplier_id,
                'supplier_bill_no' => $rejected->supplier_bill_no,
                'bill_date' => $rejected->bill_date->toDateString(),
                'due_on' => $rejected->due_on->toDateString(),
                'description' => $rejected->description,
                'total_amount' => $rejected->total_amount,
                'photo_file_id' => $rejected->photo_file_id,
                'status' => BillStatus::Draft,
            ]);
            $copy->save();

            return SaveBill::writeLines($copy, array_values($rejected->lines->map(fn (BillLine $line): array => [
                'expense_account_id' => $line->expense_account_id,
                'description' => $line->description,
                'amount' => $line->amount,
            ])->all()));
        });
    }
}
