<?php

declare(strict_types=1);

namespace App\Modules\Payables\Database\Factories;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A voucher of Nu. 850 of stationery from a new petty cash account, spent and entered on 14 November 2026, its number
 * made up, by a new user, with no receipt. RecordPettyCashVoucher is what records a real one, with its journal.
 *
 * @extends Factory<PettyCashVoucher>
 */
class PettyCashVoucherFactory extends Factory
{
    protected $model = PettyCashVoucher::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'petty_cash_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::PettyCash])->id,
            'voucher_no' => fn (): string => 'PC-TEST-'.Str::lower((string) Str::ulid()),
            'spent_on' => '2026-11-14',
            'entry_date' => '2026-11-14',
            'payee' => 'Norbu Traders',
            'description' => 'Printer paper',
            'expense_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Expense])->id,
            'amount' => Money::ngultrum(850),
            'recorded_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'recorded_at' => now(),
            'payload_hash' => fn (): string => hash('sha256', (string) Str::uuid7()),
        ];
    }
}
