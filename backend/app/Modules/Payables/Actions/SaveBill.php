<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Payables\Actions\Concerns\LocksBills;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Saves a supplier's bill as a draft (design 3.9; plan E2a, M8): new ($bill null) or one still a draft
 * (`form|payables.bill.not_a_draft` otherwise), its lines rewritten whole and its total their sum. Refused: no line
 * (`lines|payables.bill.no_lines`); a line with no description (`lines|payables.bill.line_description_required`), an
 * amount of nothing (`lines|payables.bill.amount_positive`) or an account a bill may not be charged to (an expense, or
 * an asset that is neither money nor control: ChartAccounts::lockPostable with AccountFilter::purchase(), ruling 6;
 * `lines|payables.bill.account_invalid`); a supplier the school does not have (`supplier_id|payables.bill.supplier_invalid`),
 * or one archived for a new draft or a draft moved to them (`supplier_id|payables.bill.supplier_archived`, review m1);
 * no description (`description|payables.bill.description_required`); a due date before the bill date
 * (`due_on|payables.bill.due_before_bill`), which is the bill date and the supplier's payment terms when none is given;
 * and the supplier's bill number on another of that supplier's bills that stands (DuplicateBillNumber, with the first
 * bill). The photo, when one is given, is stored (FileStore, refused as `file|files.*`); none given keeps the one it has.
 * payables.bill.manage. Locks: the suppliers (the bill's and the one it moves to) FOR UPDATE, then the bill FOR UPDATE
 * (an edit), and each account FOR SHARE. The lines are checked against the total at once (`bill_lines_sum`). Every
 * save records the signed-in user as its last editor and among its editors (its makers: the ruling on makers); a new
 * bill's author is the signed-in user.
 */
final readonly class SaveBill
{
    use LocksBills;

    /** The longest supplier's bill number kept. */
    public const int NUMBER_MAX = 50;

    public function __construct(private CurrentSchool $current, private ChartAccounts $chart, private FileStore $files) {}

    /**
     * @param  list<array{expense_account_id: string, description: string, amount: Money}>  $lines
     */
    public function handle(?Bill $bill, string $supplierId, ?string $supplierBillNo, CarbonImmutable $billDate, ?CarbonImmutable $dueOn, string $description, array $lines, ?UploadedFile $photo): Bill
    {
        $userId = AccessContext::require(PayablesPermission::BILL_MANAGE)->userId;
        $this->current->require();

        $description = FieldInput::requiredText($description, new FieldError('description', 'payables.bill.description_required'));
        $number = FieldInput::text($supplierBillNo, new FieldError('supplier_bill_no', 'payables.bill.number_long'), self::NUMBER_MAX);
        $rows = self::rows($lines);

        return Transactions::run(function () use ($bill, $supplierId, $number, $billDate, $dueOn, $description, $rows, $photo, $userId): Bill {
            $wanted = Str::isUuid($supplierId) ? [$supplierId] : [];
            if ($bill === null) {
                self::lockSuppliers($wanted);
                $locked = new Bill(['status' => BillStatus::Draft]);
                $locked->forceFill(['created_by_user_id' => $userId]);
            } else {
                $locked = self::lockBill($bill, $wanted);
                if (! $locked->status->isEditable()) {
                    throw new FieldError('form', 'payables.bill.not_a_draft');
                }
            }
            $supplier = Supplier::query()->whereKey($wanted)->first() ?? throw new FieldError('supplier_id', 'payables.bill.supplier_invalid');
            // An archived supplier has no open bill (E2a): no new draft for one, and no draft moved to one (review m1).
            if ($supplier->archived_at !== null && ($bill === null || $locked->supplier_id !== $supplier->id)) {
                throw new FieldError('supplier_id', 'payables.bill.supplier_archived');
            }
            foreach ($rows as $row) {
                if (! $this->chart->lockPostable($row['expense_account_id'], AccountFilter::purchase())) {
                    throw new FieldError('lines', 'payables.bill.account_invalid');
                }
            }
            $dueOn ??= $billDate->addDays($supplier->payment_terms_days);
            if ($dueOn->toDateString() < $billDate->toDateString()) {
                throw new FieldError('due_on', 'payables.bill.due_before_bill');
            }
            self::assertNumberFree($supplier->id, $number, $locked->exists ? $locked->id : null);

            // Every editor counts as its maker for the approval, as its author does (the ruling on makers).
            $locked->forceFill([
                'updated_by_user_id' => $userId,
                'editor_user_ids' => array_values(array_unique([...$locked->makers(), $userId])),
            ])->fill([
                'supplier_id' => $supplier->id,
                'supplier_bill_no' => $number,
                'bill_date' => $billDate->toDateString(),
                'due_on' => $dueOn->toDateString(),
                'description' => $description,
                'total_amount' => Money::sum(array_column($rows, 'amount')),
                'photo_file_id' => $photo === null ? $locked->photo_file_id : $this->files->putUpload($photo, 'payables')->id,
            ])->save();

            $saved = self::writeLines($locked, $rows);
            if ($bill !== null) {
                self::sync($bill, $saved);
            }

            return $saved;
        });
    }

    /**
     * The lines as rows to write, checked.
     *
     * @param  list<array{expense_account_id: string, description: string, amount: Money}>  $lines
     * @return list<array{expense_account_id: string, description: string, amount: Money}>
     */
    private static function rows(array $lines): array
    {
        if ($lines === []) {
            throw new FieldError('lines', 'payables.bill.no_lines');
        }

        $rows = [];
        foreach ($lines as $line) {
            if (! $line['amount']->isPositive()) {
                throw new FieldError('lines', 'payables.bill.amount_positive');
            }
            $rows[] = [
                'expense_account_id' => $line['expense_account_id'],
                'description' => FieldInput::requiredText($line['description'], new FieldError('lines', 'payables.bill.line_description_required')),
                'amount' => $line['amount'],
            ];
        }

        return $rows;
    }
}
