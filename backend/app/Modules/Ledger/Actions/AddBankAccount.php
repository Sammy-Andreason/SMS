<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;

/**
 * Adds a bank account to the current school's chart (D44): a postable asset with money kind bank, under the
 * template's Cash and bank group (code 1000), with the next free code. The template's bank is 1100; the next free
 * code is the lowest unused of 1100, 1110, ... 1190, and then of 1101 ... 1199 (refused with
 * `ledger.account.no_free_code` when all are used). Adds are serialised on the group's row, so two at once never
 * pick the same code. Refused before the template is applied (`chart`, `ledger.chart.not_applied`).
 */
final readonly class AddBankAccount
{
    public const string GROUP_CODE = '1000';

    public function handle(string $name): LedgerAccount
    {
        $name = self::name($name);

        return Transactions::run(function () use ($name): LedgerAccount {
            $group = LedgerAccount::query()->where('code', self::GROUP_CODE)->lockForUpdate()->first()
                ?? throw new FieldError('chart', 'ledger.chart.not_applied');

            $account = new LedgerAccount([
                'code' => self::nextFreeCode(),
                'name' => $name,
                'type' => AccountType::Asset,
                'parent_id' => $group->id,
                'is_postable' => true,
                'is_control' => false,
                'money_kind' => MoneyKind::Bank,
            ]);
            $account->save();

            return $account;
        });
    }

    /** An account's name as typed, trimmed; blank or too long is refused. */
    public static function name(string $name): string
    {
        $required = new FieldError('name', 'ledger.account.name_required');

        return FieldInput::text($name, $required) ?? throw $required;
    }

    private static function nextFreeCode(): string
    {
        $taken = LedgerAccount::query()->where('code', 'like', '11__')->get()->map(fn (LedgerAccount $account): string => $account->code)->all();

        foreach ([...range(1100, 1190, 10), ...range(1101, 1199)] as $code) {
            if (! in_array((string) $code, $taken, true)) {
                return (string) $code;
            }
        }

        throw new FieldError('chart', 'ledger.account.no_free_code');
    }
}
