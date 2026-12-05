<?php

declare(strict_types=1);

namespace App\Modules\Payables\Database\Factories;

use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\PayMethod;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A cash payment of Nu. 4,500 to a new supplier, paid and entered on 14 November 2026 from a new cash account, its
 * voucher number made up, by a new user. Its allocations (BillPaymentAllocationFactory) are the caller's: the database
 * checks at commit that it has some and that they add up to it (linesSumTo). PayBills is what records a real one, with
 * its journal.
 *
 * @extends Factory<BillPayment>
 */
class BillPaymentFactory extends Factory
{
    protected $model = BillPayment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'supplier_id' => SupplierFactory::new(),
            'voucher_no' => fn (): string => 'PV-TEST-'.Str::lower((string) Str::ulid()),
            'paid_on' => '2026-11-14',
            'entry_date' => '2026-11-14',
            'method' => PayMethod::Cash,
            'paid_from_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Cash])->id,
            'reference' => null,
            'reference_key' => null,
            'amount' => Money::ngultrum(4_500),
            'withheld_amount' => Money::zero(),
            'recorded_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'recorded_at' => now(),
            'payload_hash' => fn (): string => hash('sha256', (string) Str::uuid7()),
        ];
    }
}
