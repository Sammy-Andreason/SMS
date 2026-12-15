<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\Poster;
use App\Modules\Payables\Actions\Concerns\DecidesBills;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Posting\OpeningBill;
use App\Modules\Payables\Support\OpeningBillsLock;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A supplier's opening bill (design 3.16, 4.4 P12; D46; plan E2b): what the school owed them in the old books on the
 * switch-over date, as a bill marked `is_opening` with exactly one line, on Opening balance equity (the
 * `ledger.opening_equity` mapping; BillTriggers keeps that account to opening bills), so `bill_lines_sum` holds as for
 * any bill. No photo is needed and nobody approves it: it is approved at once under the recorder's name
 * (DecidesBills::markApproved), dated as the supplier's bill (before the switch-over) and posted P12 on the
 * switch-over date (an opening journal). It ages from its own due date and is paid as any bill (E3).
 *
 * Refused: no description (`description|payables.bill.description_required`), a number above 50 characters
 * (`supplier_bill_no|payables.bill.number_long`), nothing owed (`amount|payables.opening.amount_positive`), a supplier
 * the school does not have or has archived (`supplier_id|payables.bill.supplier_invalid`, `.supplier_archived`), before
 * Books setup (`form|ledger.books.not_set_up`), once the switch-over month is closed (`form|payables.opening.locked`), a
 * bill date on or after the switch-over date (`bill_date|payables.opening.date_not_before`), a due date before it
 * (`due_on|payables.bill.due_before_bill`), the supplier's number on another bill of theirs that stands
 * (DuplicateBillNumber), and no Opening balance equity mapped (`form|payables.opening.no_equity`). $id is the form's
 * own id: sent again with the same details it returns the bill recorded; with others, `form|payables.opening.id_taken`;
 * once that bill is void, `form|payables.opening.id_voided` (review m7: never "recorded" for a void bill).
 * payables.bill.manage. Auditable writes `payables.bill.created` and `payables.bill.approved`, by the recorder.
 *
 * Above the school's approval limit, or recorded by the user who last changed that limit (M9; ApprovalGuard::needsApproval
 * with its makers, as SubmitBill asks), it is marked `confirmation_required` (phase E review I1): it posts at once all the
 * same, and PayBills refuses it until a holder of payables.bill.approve who is none of its makers has confirmed it
 * (ConfirmOpeningBill). Its tier is set before it is written, as SubmitBill sets a bill's (pilot plan B1.1): high above
 * the principal's limit, so only a holder of payables.bill.approve_high confirms it; and a high one, or one recorded by
 * whoever last changed the principal's limit, is marked `confirmation_required` too (SubmitBill::waits()).
 *
 * Locks (plan lock order): the settings (step 1, Settings::lockWrites), the supplier FOR UPDATE, the switch-over month (OpeningBillsLock::lockOpen, taken before
 * the other checks so a close that gets there first is `form|payables.opening.locked`, review m8), then the Poster's.
 */
final readonly class RecordOpeningBill
{
    use DecidesBills;

    public function __construct(
        private CurrentSchool $current,
        private OpeningBillsLock $lock,
        private ChartAccounts $chart,
        private Poster $poster,
        private Settings $settings,
        private ApprovalGuard $guard,
    ) {}

    public function handle(string $supplierId, ?string $supplierBillNo, CarbonImmutable $billDate, CarbonImmutable $dueOn, Money $amount, string $description, ?string $id = null): Bill
    {
        $userId = AccessContext::require(PayablesPermission::BILL_MANAGE)->userId;
        $this->current->require();
        if ($id !== null && ! Str::isUuid($id)) {
            throw new InvalidArgumentException('An opening bill\'s id is a uuid.');
        }

        $description = FieldInput::requiredText($description, new FieldError('description', 'payables.bill.description_required'));
        $number = FieldInput::text($supplierBillNo, new FieldError('supplier_bill_no', 'payables.bill.number_long'), SaveBill::NUMBER_MAX);
        if (! $amount->isPositive()) {
            throw new FieldError('amount', 'payables.opening.amount_positive');
        }
        $billDate = CarbonImmutable::parse($billDate->toDateString());
        $dueOn = CarbonImmutable::parse($dueOn->toDateString());

        return Transactions::run(function () use ($supplierId, $number, $billDate, $dueOn, $amount, $description, $id, $userId): Bill {
            // Step 1: the approval limit (and who last changed it) cannot move while it is asked below.
            $this->settings->lockWrites();
            $known = Str::isUuid($supplierId);
            self::lockSuppliers($known ? [$supplierId] : []);
            $supplier = ($known ? Supplier::query()->find($supplierId) : null) ?? throw new FieldError('supplier_id', 'payables.bill.supplier_invalid');
            $fields = [
                'supplier_id' => $supplier->id,
                'supplier_bill_no' => $number,
                'bill_date' => $billDate->toDateString(),
                'due_on' => $dueOn->toDateString(),
                'description' => $description,
                'total_amount' => $amount,
            ];

            $sent = $id === null ? null : Bill::query()->find($id);
            if ($sent !== null) {
                if ($sent->status === BillStatus::Void) {
                    throw new FieldError('form', 'payables.opening.id_voided');
                }

                return $sent->is_opening && self::shown($sent, $fields) === self::shown(new Bill($fields), $fields) ? $sent : throw new FieldError('form', 'payables.opening.id_taken');
            }

            $switchOver = $this->lock->lockOpen();
            if ($billDate->toDateString() >= $switchOver->toDateString()) {
                throw new FieldError('bill_date', 'payables.opening.date_not_before');
            }
            if ($dueOn->toDateString() < $billDate->toDateString()) {
                throw new FieldError('due_on', 'payables.bill.due_before_bill');
            }
            if ($supplier->archived_at !== null) {
                throw new FieldError('supplier_id', 'payables.bill.supplier_archived');
            }
            self::assertNumberFree($supplier->id, $number, null);
            $equity = $this->chart->idForMapping(ChartAccounts::OPENING_EQUITY) ?? throw new FieldError('form', 'payables.opening.no_equity');

            $bill = new Bill([...$fields, 'status' => BillStatus::Draft]);
            $bill->forceFill([
                ...($id === null ? [] : ['id' => $id]),
                'is_opening' => true,
                'created_by_user_id' => $userId,
                'updated_by_user_id' => $userId,
                'editor_user_ids' => [$userId],
                'approval_tier' => BillApprovalTier::for($amount, $this->settings->moneyOrNull(Bill::PRINCIPAL_LIMIT_SETTING)),
            ]);
            // Above the approval limit, or recorded by whoever last changed it (M9), high, or recorded by whoever last
            // changed the principal's limit, it is paid only once confirmed by someone else (phase E review I1;
            // ConfirmOpeningBill): the one rule of SubmitBill, asked the same way.
            $bill->confirmation_required = SubmitBill::waits($this->guard, $this->settings, $bill);
            $bill->save();
            self::writeLines($bill, [['expense_account_id' => $equity, 'description' => $description, 'amount' => $amount]]);
            self::markApproved($bill, $userId, $switchOver);

            $text = $number === null
                ? (string) __('payables.opening.journal', ['supplier' => $supplier->name, 'description' => $description])
                : (string) __('payables.opening.journal_numbered', ['supplier' => $supplier->name, 'number' => $number, 'description' => $description]);
            $this->poster->post(OpeningBill::request($bill->id, $supplier->id, $amount, $switchOver, $text));

            return $bill->setRelation('supplier', $supplier);
        });
    }

    /**
     * $bill's values of $fields as they read once cast (a date as its day, money as Money::format() shows it), so a bill sent before
     * and one these details would make compare as equals.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function shown(Bill $bill, array $fields): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            $value instanceof CarbonImmutable => $value->toDateString(),
            $value instanceof Money => $value->format(),
            default => $value,
        }, $bill->only(array_keys($fields)));
    }
}
