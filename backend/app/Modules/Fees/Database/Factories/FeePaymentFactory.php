<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A cash payment of Nu. 14,000 received and entered on 1 March 2026 into a new cash account, its receipt number made
 * up, by a new user. Its lines (FeePaymentLineFactory) are the caller's: the database checks they add up to it at
 * commit (linesSumTo). RecordPayment is what records a real one, with its journal.
 *
 * @extends Factory<FeePayment>
 */
class FeePaymentFactory extends Factory
{
    protected $model = FeePayment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'receipt_no' => fn (): string => 'RCT-TEST-'.Str::lower((string) Str::ulid()),
            'received_on' => '2026-03-01',
            'entry_date' => '2026-03-01',
            'method' => PaymentMethod::Cash,
            'deposit_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Cash])->id,
            'bank_ref' => null,
            'bank_ref_key' => null,
            'amount' => Money::ngultrum(14_000),
            'payer_name' => null,
            'note' => null,
            'recorded_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'recorded_at' => now(),
            'payload_hash' => fn (): string => hash('sha256', (string) Str::uuid7()),
        ];
    }

    /**
     * A payment from the security deposit (pilot plan B2.4a): method `deposit`, into no money account, with no
     * reference. The release's approval writes the real one, with its journal (B2.4b).
     */
    public function fromDeposit(): static
    {
        return $this->state(['method' => PaymentMethod::Deposit, 'deposit_account_id' => null, 'bank_ref' => null, 'bank_ref_key' => null]);
    }
}
