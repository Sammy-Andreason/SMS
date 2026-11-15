<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Support\DiscountRate;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Saves a draft schedule version's prices and plan discounts (design 3.3). $lines is the whole price list, each
 * keyed by the caller's field for it (a refusal of the line names that key): a line of the draft not in it is
 * removed, one in it is added or has its amount changed. Each line is
 *  - head_id: a live head of the school that is generated (not ad hoc), or `fees.schedule.head_invalid`;
 *  - class_id: null for every class, or a live class of the school (`fees.schedule.class_invalid`);
 *  - amount: above zero (`fees.schedule.amount_positive`): a head with no price is left out, not 0.
 * A head and class given twice is refused (`fees.schedule.line_duplicate`). $planRates (FeePlan value => rate) sets
 * the plans given; a rate is a DiscountRate (`plan_rates.{plan}` / `fees.schedule.rate_invalid`); an unknown plan is
 * `plan_rates` / `fees.schedule.plan_invalid`.
 *
 * Needs fees.setup.manage. The draft is locked FOR UPDATE and must still be a draft (`form`,
 * `fees.schedule.not_draft`; the database refuses it anyway, ScheduleTriggers). PublishSchedule applies the grid it
 * publishes through apply(), under the same lock and in its own transaction. Every change goes through the models,
 * so Auditable writes each line's and term's `.created`, `.updated` or `.deleted`.
 */
final readonly class SaveScheduleDraft
{
    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<array-key, array{head_id: string, class_id: string|null, amount: Money}>  $lines
     * @param  array<string, string>  $planRates
     */
    public function handle(FeeScheduleVersion $draft, array $lines, array $planRates): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        Transactions::run(fn () => $this->apply(self::lockDraft($draft), $lines, $planRates));
    }

    /** Locks $draft FOR UPDATE and refuses it unless it is still a draft. */
    public static function lockDraft(FeeScheduleVersion $draft): FeeScheduleVersion
    {
        $locked = FeeScheduleVersion::query()->whereKey($draft->id)->with(['academicYear', 'lines', 'terms'])->lockForUpdate()->firstOrFail();

        return $locked->isDraft() ? $locked : throw new FieldError('form', 'fees.schedule.not_draft');
    }

    /**
     * Writes $lines and $planRates into $locked, a draft this transaction holds (lockDraft); returns how many lines
     * it now has.
     *
     * @param  array<array-key, array{head_id: string, class_id: string|null, amount: Money}>  $lines
     * @param  array<string, string>  $planRates
     */
    public function apply(FeeScheduleVersion $locked, array $lines, array $planRates): int
    {
        $rates = self::rates($planRates);
        $wanted = self::lines($lines);

        $existing = [];
        foreach ($locked->lines as $line) {
            $existing[self::key($line->fee_head_id, $line->class_id)] = $line;
        }

        foreach ($existing as $key => $line) {
            if (! isset($wanted[$key])) {
                $line->delete();
            }
        }

        foreach ($wanted as $key => $line) {
            $row = $existing[$key] ?? new FeeScheduleLine(['fee_schedule_version_id' => $locked->id, 'fee_head_id' => $line['head_id'], 'class_id' => $line['class_id']]);
            $row->amount = $line['amount'];
            $row->save();
        }

        $terms = $locked->terms->keyBy(fn (FeeSchedulePlanTerm $term): string => $term->plan->value);
        foreach ($rates as $plan => $rate) {
            $term = $terms->get($plan) ?? new FeeSchedulePlanTerm(['fee_schedule_version_id' => $locked->id, 'plan' => $plan]);
            if (! $term->exists || $term->discount_rate !== DiscountRate::normalise($rate)) {
                $term->discount_rate = $rate;
                $term->save();
            }
        }

        return count($wanted);
    }

    /**
     * @param  array<string, string>  $planRates
     * @return array<string, string>
     */
    private static function rates(array $planRates): array
    {
        foreach ($planRates as $plan => $rate) {
            if (FeePlan::tryFrom($plan) === null) {
                throw new FieldError('plan_rates', 'fees.schedule.plan_invalid');
            }
            if (! DiscountRate::isValid($rate)) {
                throw new FieldError("plan_rates.{$plan}", 'fees.schedule.rate_invalid');
            }
        }

        return $planRates;
    }

    /**
     * The lines checked, by head and class.
     *
     * @param  array<array-key, array{head_id: string, class_id: string|null, amount: Money}>  $lines
     * @return array<string, array{head_id: string, class_id: string|null, amount: Money}>
     */
    private static function lines(array $lines): array
    {
        $heads = FeeHead::query()->live()->where('basis', '<>', FeeBasis::AdHoc)->pluck('id')->all();
        $classes = SchoolClass::query()->active()->pluck('id')->all();

        $checked = [];
        foreach ($lines as $field => $line) {
            $field = (string) $field;
            if (! in_array($line['head_id'], $heads, true)) {
                throw new FieldError($field, 'fees.schedule.head_invalid');
            }
            if ($line['class_id'] !== null && ! in_array($line['class_id'], $classes, true)) {
                throw new FieldError($field, 'fees.schedule.class_invalid');
            }
            if (! $line['amount']->isPositive()) {
                throw new FieldError($field, 'fees.schedule.amount_positive');
            }
            $key = self::key($line['head_id'], $line['class_id']);
            if (isset($checked[$key])) {
                throw new FieldError($field, 'fees.schedule.line_duplicate');
            }
            $checked[$key] = $line;
        }

        return $checked;
    }

    private static function key(string $headId, ?string $classId): string
    {
        return $headId.'|'.($classId ?? '');
    }
}
