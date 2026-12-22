<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\DepositKind;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Modules\People\Models\Student;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A security deposit of Nu. 12,500 received in cash and entered on 1 March 2026 into a new cash account, for a new
 * student, its number made up, by a new user. It posts nothing: RecordDeposit is what records a real one, with its
 * journal (P24).
 *
 * @extends Factory<FeeDeposit>
 */
class FeeDepositFactory extends Factory
{
    protected $model = FeeDeposit::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => fn (): string => Student::factory()->createOne()->id,
            'kind' => DepositKind::Received,
            'amount' => Money::ngultrum(12_500),
            'received_on' => '2026-03-01',
            'entry_date' => '2026-03-01',
            'method' => PaymentMethod::Cash,
            'deposit_account_id' => fn (): string => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Cash])->id,
            'bank_ref' => null,
            'bank_ref_key' => null,
            'same_transfer' => false,
            'receipt_no' => fn (): string => 'DEP-TEST-'.Str::lower((string) Str::ulid()),
            'payer_name' => null,
            'note' => null,
            'recorded_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'recorded_at' => now(),
            'payload_hash' => fn (): string => hash('sha256', (string) Str::uuid7()),
        ];
    }
}
