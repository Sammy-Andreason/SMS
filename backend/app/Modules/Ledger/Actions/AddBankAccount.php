<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Http\FieldInput;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Adds a bank account to the current school's chart (D44): a postable asset with money kind bank, under the
 * template's Cash and bank group (system key `ledger.bank_group`, code 1000 in the template), with the next free code. The template's bank is 1100; the next free
 * code is the lowest unused of 1100, 1110, ... 1190, and then of 1101 ... 1199 (refused with
 * `ledger.account.no_free_code` when all are used). Adds are serialised on the group's row, so two at once never
 * pick the same code. Refused before the template is applied (`chart`, `ledger.chart.not_applied`), and while the
 * bank group is archived (`chart`, `ledger.account.bank_group_archived`).
 */
final readonly class AddBankAccount
{
    public const string GROUP_KEY = 'ledger.bank_group';

    public function __construct(private CurrentSchool $current) {}

    public function handle(string $name): LedgerAccount
    {
        $this->current->require();
        $name = self::name($name);

        return Transactions::run(function () use ($name): LedgerAccount {
            $group = LedgerAccount::query()->where('system_key', self::GROUP_KEY)->lockForUpdate()->first()
                ?? throw new FieldError('chart', 'ledger.chart.not_applied');

            if ($group->archived_at !== null) {
                throw new FieldError('chart', 'ledger.account.bank_group_archived');
            }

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
