<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Platform\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A 25% concession of a new type on a new plan head of a new fee enrolment, from its first billed month, open,
 * submitted by a new user and not yet decided.
 *
 * @extends Factory<FeeConcession>
 */
class FeeConcessionFactory extends Factory
{
    protected $model = FeeConcession::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_enrolment_id' => fn (): string => FeeEnrolmentFactory::new()->createOne()->id,
            'fee_concession_type_id' => fn (): string => FeeConcessionTypeFactory::new()->createOne()->id,
            'fee_head_id' => fn (): string => FeeHeadFactory::new()->createOne(['basis' => FeeBasis::Plan])->id,
            'method' => ConcessionMethod::Percent,
            'rate' => '0.250000',
            'amount' => null,
            'from_month' => fn (array $attributes): string => FeeEnrolment::query()->whereKey($attributes['fee_enrolment_id'])->firstOrFail()->billing_from->toDateString(),
            'to_month' => null,
            'reason' => 'Merit scholarship',
            'status' => ConcessionStatus::Submitted,
            'submitted_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'submitted_at' => now(),
        ];
    }
}
