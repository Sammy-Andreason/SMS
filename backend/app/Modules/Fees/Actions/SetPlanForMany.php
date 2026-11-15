<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\Actions\Concerns\ChangesFeeEnrolment;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The fee setup screen's "set plan for selected" (design 7.1): SetFeePlan for each of the fee enrolments, all of
 * them or none, in one transaction. Every row is locked FOR UPDATE first, in id order (design 5.5), so two batches
 * that share students never deadlock. A student whose billing starts after $fromMonth gets the plan from their first
 * billed month.
 *
 * Refused: no fee enrolment chosen (`form`, `fees.setup.none_selected`); an id that is not one of the school's fee
 * enrolments (`form`, `fees.setup.not_found`); a month that is not a first of month (`from_month`,
 * `fees.enrolment.not_first_of_month`) or comes after one student's billing period (`from_month`,
 * `fees.enrolment.month_after_period`), which changes no one. Needs fees.enrolment.manage.
 */
final readonly class SetPlanForMany
{
    use ChangesFeeEnrolment;

    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<string>  $feeEnrolmentIds
     */
    public function handle(array $feeEnrolmentIds, FeePlan $plan, CarbonImmutable $fromMonth): void
    {
        $this->current->require();
        $userId = AccessContext::require(FeesPermission::ENROLMENT)->userId;
        $ids = array_values(array_unique($feeEnrolmentIds));
        if ($ids === []) {
            throw new FieldError('form', 'fees.setup.none_selected');
        }
        if (array_filter($ids, fn (string $id): bool => ! Str::isUuid($id)) !== []) {
            throw new FieldError('form', 'fees.setup.not_found');
        }
        $fromMonth = self::firstOfMonth($fromMonth, 'from_month');

        Transactions::run(function () use ($ids, $plan, $fromMonth, $userId): void {
            $locked = FeeEnrolment::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            if ($locked->count() !== count($ids)) {
                throw new FieldError('form', 'fees.setup.not_found');
            }

            foreach ($locked as $feeEnrolment) {
                SetFeePlan::applyLocked($feeEnrolment, $plan, $fromMonth, $userId);
            }
        });
    }
}
