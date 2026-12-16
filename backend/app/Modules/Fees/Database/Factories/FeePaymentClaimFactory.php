<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * A waiting claim of Nu. 14,000 by mBoB, paid on 14 November 2026, for a new student by a new guardian, with a new
 * stored file as its screenshot and a journal number of its own. confirmed() and rejected() are checked by a new user.
 *
 * @extends Factory<FeePaymentClaim>
 */
class FeePaymentClaimFactory extends Factory
{
    protected $model = FeePaymentClaim::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $journal = (string) fake()->unique()->numberBetween(10_000_000, 99_999_999);

        return [
            'id' => (string) Str::uuid7(),
            'student_id' => Student::factory(),
            'sent_by_guardian_id' => Guardian::factory(),
            'amount' => Money::ngultrum(14_000),
            'method' => PaymentMethod::Mbob,
            'journal_number' => $journal,
            'journal_key' => $journal,
            'paid_on' => '2026-11-14',
            'screenshot_file_id' => StoredFile::factory(),
            'note' => null,
            'status' => ClaimStatus::Waiting,
            'sent_at' => now(),
        ];
    }

    /** Confirmed as $payment. */
    public function confirmed(FeePayment $payment): self
    {
        return $this->checked(['status' => ClaimStatus::Confirmed, 'fee_payment_id' => $payment->id]);
    }

    public function rejected(string $reason = 'The journal number is not on the bank statement.'): self
    {
        return $this->checked(['status' => ClaimStatus::Rejected, 'reject_reason' => $reason]);
    }

    /** Rejected because its number already stands on $payment, a payment with a line for the claim's child (P123). */
    public function alreadyRecorded(FeePayment $payment, string $reason = 'Already recorded'): self
    {
        return $this->checked(['status' => ClaimStatus::Rejected, 'reject_reason' => $reason, 'recorded_payment_id' => $payment->id]);
    }

    /** @param  array<string, mixed>  $outcome */
    private function checked(array $outcome): self
    {
        // Not fillable: a check is the accountant's (F5), set here as its Action will.
        return $this->afterMaking(function (FeePaymentClaim $claim) use ($outcome): void {
            $claim->forceFill($outcome + ['checked_by_user_id' => User::factory()->createOne()->id, 'checked_at' => now()]);
        });
    }
}
