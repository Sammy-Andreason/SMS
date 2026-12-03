<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\People\Database\Factories\StudentFactory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The whole of a new payment (FeePaymentFactory's Nu. 14,000) for a new student.
 *
 * @extends Factory<FeePaymentLine>
 */
class FeePaymentLineFactory extends Factory
{
    protected $model = FeePaymentLine::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_payment_id' => fn (): string => FeePaymentFactory::new()->createOne()->id,
            'student_id' => fn (): string => StudentFactory::new()->createOne()->id,
            'amount' => fn (array $attributes) => FeePayment::query()->whereKey($attributes['fee_payment_id'])->firstOrFail()->amount,
        ];
    }
}
