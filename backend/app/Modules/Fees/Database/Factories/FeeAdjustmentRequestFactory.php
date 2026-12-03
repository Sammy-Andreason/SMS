<?php

declare(strict_types=1);

namespace App\Modules\Fees\Database\Factories;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A request to cancel Nu. 1,000 of a new charge (FeeChargeFactory's Nu. 14,000) of a new fee enrolment's enrolment,
 * submitted by a new user and not yet decided; writeOff() the same request for a write-off.
 *
 * @extends Factory<FeeAdjustmentRequest>
 */
class FeeAdjustmentRequestFactory extends Factory
{
    protected $model = FeeAdjustmentRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'fee_charge_id' => fn (): string => FeeChargeFactory::new()->createOne(['enrolment_id' => FeeEnrolmentFactory::new()->createOne()->enrolment_id])->id,
            'kind' => AdjustmentKind::Cancellation,
            'amount' => Money::ngultrum(1_000),
            'months_from' => null,
            'reason' => 'Charged in error',
            'status' => AdjustmentRequestStatus::Submitted,
            'submitted_by_user_id' => fn (): string => User::factory()->createOne()->id,
            'submitted_at' => now(),
        ];
    }

    public function writeOff(): self
    {
        return $this->state(['kind' => AdjustmentKind::WriteOff, 'reason' => 'The family cannot pay']);
    }

    /**
     * The documents the approvals guard rail runs through its rule, one of each kind (its rule depends on the kind).
     *
     * @return list<self>
     */
    public function approvalVariants(): array
    {
        return [$this, $this->writeOff()];
    }
}
