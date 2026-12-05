<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Payables\Actions\Concerns\DecidesBills;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\DuplicateBillNumber;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillLine;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\ConstraintMode;
use App\Platform\Database\Transactions;
use App\Platform\Files\FileStore;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Saves a supplier's bill as a draft (design 3.9; plan E2a, M8): new ($bill null) or one still a draft
 * (`form|payables.bill.not_a_draft` otherwise), its lines rewritten whole and its total their sum. Refused: no line
 * (`lines|payables.bill.no_lines`); a line with no description (`lines|payables.bill.line_description_required`), an
 * amount of nothing (`lines|payables.bill.amount_positive`) or an account a bill may not be charged to (an expense, or
 * an asset that is neither money nor control: ChartAccounts::lockPurchaseAccount, ruling 6;
 * `lines|payables.bill.account_invalid`); a supplier the school does not have (`supplier_id|payables.bill.supplier_invalid`);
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
    use DecidesBills;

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
            foreach ($rows as $row) {
                if (! $this->chart->lockPurchaseAccount($row['expense_account_id'])) {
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
     * $bill's lines replaced by $rows (plan M8: the lines are its work in progress; the bill itself is never deleted),
     * set as its loaded lines, and checked against its total at once (`bill_lines_sum`, design 3.9).
     *
     * @param  list<array{expense_account_id: string, description: string, amount: Money}>  $rows
     */
    public static function writeLines(Bill $bill, array $rows): Bill
    {
        foreach ($bill->lines()->get() as $old) {
            $old->delete();
        }
        $written = [];
        foreach ($rows as $index => $row) {
            $written[] = BillLine::query()->create([...$row, 'bill_id' => $bill->id, 'line_no' => $index + 1]);
        }
        ConstraintMode::check('bill_lines_sum');

        return $bill->setRelation('lines', new Collection($written));
    }

    /**
     * Refuses $number on another bill of $supplierId that stands (not rejected or void; DuplicateBillNumber, with the
     * first of them), read under the supplier's lock, which every bill of theirs is written under.
     */
    public static function assertNumberFree(string $supplierId, ?string $number, ?string $exceptId): void
    {
        if ($number === null) {
            return;
        }
        $first = Bill::query()->where('supplier_id', $supplierId)->where('supplier_bill_no', $number)
            ->whereNotIn('status', [BillStatus::Rejected, BillStatus::Void])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->orderBy('bill_date')->orderBy('id')->first();
        if ($first !== null) {
            throw new DuplicateBillNumber($first->id, $first->bill_date->format('j M Y'), $first->description);
        }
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
