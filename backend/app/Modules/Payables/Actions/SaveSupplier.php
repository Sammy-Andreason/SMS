<?php

declare(strict_types=1);

namespace App\Modules\Payables\Actions;

use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Support\LastDigits;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Creates ($supplier null) or changes a supplier of the current school (design 3.9). Keys of $input, each optional on
 * a change (a key left out is left as it is):
 *  - `name`, required, trimmed, unique in the school (`name`, `payables.supplier.name_required` / `name_taken`);
 *  - `tax_no`, `bank_name`: free text, trimmed, blank for none (`<key>`, `payables.supplier.too_long`);
 *  - `bank_account_no`: free text, trimmed (`bank_account_no`, `payables.supplier.too_long`), stored encrypted with its
 *    ending beside it in clear (`account_no_last4`, for display: Platform\Support\LastDigits, at most four characters
 *    and never more than half the number, review m3). Blank or left out keeps the number already held: the form never
 *    shows it, so an empty field means "unchanged";
 *  - `bank_account_no_clear`: true removes the number and its ending (`bank_account_no_clear`,
 *    `payables.supplier.clear_invalid` when not a yes or no); with a new number in the same save it is refused
 *    (`bank_account_no`, `payables.supplier.clear_with_number`);
 *  - `phone`: a Bhutan mobile or landline number, stored +975 and its digits (`phone`,
 *    `payables.supplier.phone_invalid`; E1 review M3: a supplier is never sent an SMS);
 *  - `email`: stored lowercase (`email`, `payables.supplier.email_invalid`);
 *  - `default_expense_account_id`: null for none, or a live postable expense account of the school's chart
 *    (`default_expense_account_id`, `payables.supplier.account_invalid`), re-checked with ChartAccounts::lockPostable
 *    inside the transaction, so the row is held FOR SHARE until the supplier commits and ArchiveAccount (which locks
 *    it FOR UPDATE, then asks PayablesAccountUsage) cannot archive it in between;
 *  - `payment_terms_days`: a whole number of days, 0 to 365 (`payment_terms_days`, `payables.supplier.terms_invalid`);
 *  - `archived` (ArchiveSupplier, RestoreSupplier): true archives (keeping the first date; refused as
 *    `archived|payables.supplier.has_open_bills` while a bill of theirs is a draft, waits or is owed: ruling m2),
 *    false restores.
 *
 * Needs payables.supplier.manage. An existing supplier is locked FOR UPDATE first (the plan's lock order: the supplier
 * row before anything else of its). Audited by Auditable, with $reason; the bank account number is redacted there.
 */
final readonly class SaveSupplier
{
    /** The free text fields, each with its longest length. */
    private const array TEXT = ['tax_no' => 50, 'bank_name' => 100];

    /** The longest bank account number, and how many of its last characters are kept in clear. */
    private const int ACCOUNT_NO_MAX = 50;

    public function __construct(private CurrentSchool $current, private ChartAccounts $accounts) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(?Supplier $supplier, array $input, ?string $reason = null): Supplier
    {
        $this->current->require();
        AccessContext::require(PayablesPermission::SUPPLIER);

        $new = $supplier === null;
        $has = fn (string $key): bool => $new || array_key_exists($key, $input);
        $attributes = [];

        if ($has('name')) {
            $attributes['name'] = FieldInput::requiredText($input['name'] ?? null, new FieldError('name', 'payables.supplier.name_required'));
        }
        foreach (self::TEXT as $key => $max) {
            if ($has($key)) {
                $attributes[$key] = FieldInput::text($input[$key] ?? null, new FieldError($key, 'payables.supplier.too_long', ['max' => (string) $max]), $max);
            }
        }
        $clear = array_key_exists('bank_account_no_clear', $input)
            && FieldInput::bool($input['bank_account_no_clear'], new FieldError('bank_account_no_clear', 'payables.supplier.clear_invalid'));
        $number = FieldInput::text($input['bank_account_no'] ?? null, new FieldError('bank_account_no', 'payables.supplier.too_long', ['max' => (string) self::ACCOUNT_NO_MAX]), self::ACCOUNT_NO_MAX);
        // Remove and a new number in one save is two answers to one question: refused, nothing dropped silently.
        if ($clear && $number !== null) {
            throw new FieldError('bank_account_no', 'payables.supplier.clear_with_number');
        }
        if ($clear) {
            $attributes['bank_account_no'] = null;
            $attributes['account_no_last4'] = null;
        } elseif ($number !== null) {
            $attributes['bank_account_no'] = $number;
            $attributes['account_no_last4'] = LastDigits::of($number);
        }
        if ($has('phone')) {
            $attributes['phone'] = FieldInput::phoneWithLandline($input['phone'] ?? null, new FieldError('phone', 'payables.supplier.phone_invalid'));
        }
        if ($has('email')) {
            $attributes['email'] = FieldInput::email($input['email'] ?? null, new FieldError('email', 'payables.supplier.email_invalid'));
        }
        if ($has('payment_terms_days')) {
            $terms = $input['payment_terms_days'] ?? 0;
            if (! is_int($terms) || $terms < 0 || $terms > 365) {
                throw new FieldError('payment_terms_days', 'payables.supplier.terms_invalid');
            }
            $attributes['payment_terms_days'] = $terms;
        }
        $account = null;
        if ($has('default_expense_account_id')) {
            $account = $input['default_expense_account_id'] ?? null;
            if ($account === '') {
                $account = null;
            }
            if ($account !== null && (! is_string($account) || ! $this->accounts->isPostable($account, AccountFilter::type(AccountType::Expense)))) {
                throw self::accountInvalid();
            }
            $attributes['default_expense_account_id'] = $account;
        }
        $archived = array_key_exists('archived', $input)
            ? FieldInput::bool($input['archived'], new FieldError('archived', 'payables.supplier.archived_invalid'))
            : null;

        try {
            return Transactions::run(function () use ($supplier, $attributes, $account, $archived, $reason): Supplier {
                $supplier = $supplier === null ? new Supplier : Supplier::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
                // The first archive date, read from the locked row: a copy the caller read earlier may not have it.
                // A supplier with a bill open or owed stays (ruling m2): their bill's approval never meets an archived one.
                if ($archived === true && $supplier->exists && $supplier->archived_at === null && BillReads::holdsSupplier($supplier->id)) {
                    throw new FieldError('archived', 'payables.supplier.has_open_bills');
                }
                if ($archived !== null) {
                    $attributes['archived_at'] = $archived ? ($supplier->archived_at ?? now()) : null;
                }
                if (is_string($account) && $account !== $supplier->default_expense_account_id && ! $this->accounts->lockPostable($account, AccountFilter::type(AccountType::Expense))) {
                    throw self::accountInvalid();
                }

                $supplier->fill($attributes)->withAuditReason($reason)->save();

                return $supplier;
            });
        } catch (UniqueConstraintViolationException) {
            throw new FieldError('name', 'payables.supplier.name_taken');
        }
    }

    private static function accountInvalid(): FieldError
    {
        return new FieldError('default_expense_account_id', 'payables.supplier.account_invalid');
    }
}
