<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\RefundStatus;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A refund of Nu. 1,000 of a new payment line (FeePaymentLineFactory's Nu. 14,000, all of it unallocated), to the
 * line's student, submitted by a new user and not yet decided.
 *
 * @extends Factory<FeeRefund>
 */
class FeeRefundFactory extends Factory
{
    protected $model = FeeRefund::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_payment_line_id' => fn (): string => FeePaymentLineFactory::new()->createOne()->id,
            'student_id' => fn (array $attributes): string => FeePaymentLine::query()->whereKey($attributes['fee_payment_line_id'])->firstOrFail()->student_id,
            'amount' => Money::ngultrum(1_000),
            'reason' => 'Paid twice by mistake',
            'status' => RefundStatus::Submitted,
            'submitted_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'submitted_at' => now(),
        ];
    }
}
