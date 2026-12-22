<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A release of Nu. 1,000 back to the family, of a new student's deposit (FeeDepositFactory's Nu. 12,500, so the
 * trigger `fee_deposits_held` lets it through), asked on 1 March 2026 by a new user and not yet decided. It posts nothing.
 *
 * @extends Factory<FeeDepositRelease>
 */
class FeeDepositReleaseFactory extends Factory
{
    protected $model = FeeDepositRelease::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'student_id' => fn (): string => FeeDepositFactory::new()->createOne()->student_id,
            'refund_amount' => Money::ngultrum(1_000),
            'damages_amount' => Money::zero(),
            'fees_amount' => Money::zero(),
            'reason' => 'The student has left',
            'status' => DepositReleaseStatus::Requested,
            'requested_on' => '2026-03-01',
            'submitted_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'submitted_at' => now(),
        ];
    }
}
