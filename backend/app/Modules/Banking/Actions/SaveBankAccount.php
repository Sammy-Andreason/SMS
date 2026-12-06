<?php

declare(strict_types=1);

namespace App\Modules\Banking\Actions;

use App\Modules\Banking\BankingPermission;
use App\Modules\Banking\Models\BankAccount;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Support\LastDigits;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Changes a bank account's details (design 3.10; plan F1), as Payables' SaveSupplier keeps a supplier's bank details.
 * Keys of $input, each optional (a key left out is left as it is):
 *  - `bank_name`: required, trimmed, at most 100 characters (`bank_name`, `banking.account.bank_name_required` /
 *    `banking.account.too_long`);
 *  - `branch`: free text, trimmed, blank for none (`branch`, `banking.account.too_long`);
 *  - `account_no`: free text, trimmed (`account_no`, `banking.account.too_long`), stored encrypted with its ending
 *    beside it in clear (`account_no_last4`: Platform\Support\LastDigits). Blank or left out keeps the number held: the
 *    form never shows it, so an empty field means "unchanged";
 *  - `account_no_clear`: true removes the number and its ending (`account_no_clear`, `banking.account.clear_invalid`
 *    when not a yes or no); with a new number in the same save it is refused (`account_no`,
 *    `banking.account.clear_with_number`).
 * Needs banking.account.manage. The row is locked FOR UPDATE first. Audited by Auditable; the number is redacted there.
 */
final readonly class SaveBankAccount
{
    /** The free text fields, each with its longest length. */
    private const array TEXT = ['branch' => 100];

    private const int NAME_MAX = 100;

    private const int ACCOUNT_NO_MAX = 50;

    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(BankAccount $account, array $input): BankAccount
    {
        $this->current->require();
        AccessContext::require(BankingPermission::ACCOUNT);

        $attributes = [];
        if (array_key_exists('bank_name', $input)) {
            $attributes['bank_name'] = FieldInput::text($input['bank_name'], new FieldError('bank_name', 'banking.account.too_long', ['max' => (string) self::NAME_MAX]), self::NAME_MAX)
                ?? throw new FieldError('bank_name', 'banking.account.bank_name_required');
        }
        foreach (self::TEXT as $key => $max) {
            if (array_key_exists($key, $input)) {
                $attributes[$key] = FieldInput::text($input[$key], new FieldError($key, 'banking.account.too_long', ['max' => (string) $max]), $max);
            }
        }
        $clear = array_key_exists('account_no_clear', $input)
            && FieldInput::bool($input['account_no_clear'], new FieldError('account_no_clear', 'banking.account.clear_invalid'));
        $number = FieldInput::text($input['account_no'] ?? null, new FieldError('account_no', 'banking.account.too_long', ['max' => (string) self::ACCOUNT_NO_MAX]), self::ACCOUNT_NO_MAX);
        // Remove and a new number in one save is two answers to one question: refused, nothing dropped silently.
        if ($clear && $number !== null) {
            throw new FieldError('account_no', 'banking.account.clear_with_number');
        }
        if ($clear) {
            $attributes['account_no'] = null;
            $attributes['account_no_last4'] = null;
        } elseif ($number !== null) {
            $attributes['account_no'] = $number;
            $attributes['account_no_last4'] = LastDigits::of($number);
        }

        return Transactions::run(function () use ($account, $attributes): BankAccount {
            $locked = BankAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $locked->fill($attributes)->save();
            $account->setRawAttributes($locked->getAttributes(), true);

            return $locked;
        });
    }
}
