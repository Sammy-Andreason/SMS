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
 * `plan_rates` / `fees.schedule.plan_invalid`. $planPayBy (FeePlan value => days or null; pilot plan F2.1) sets the days
 * within which a plan's discount must be paid to be earned, for the plans given (a plan left out keeps its days; null
 * is "taken when the charge is issued"): a whole number from 0 to 366 (`plan_pay_by.{plan}` /
 * `fees.schedule.pay_by_invalid`), only on a plan whose discount, as it will be saved, is above nothing
 * (`plan_pay_by.{plan}` / `fees.schedule.pay_by_needs_rate`; so a discount taken off while its days stand is refused
 * too); an unknown plan is `plan_pay_by` / `fees.schedule.plan_invalid`.
 *
 * Needs fees.setup.manage. The draft is locked FOR UPDATE and must still be a draft (`form`,
 * `fees.schedule.not_draft`; the database refuses it anyway, ScheduleTriggers). PublishSchedule applies the grid it
 * publishes through apply(), under the same lock and in its own transaction. Every change goes through the models,
 * so Auditable writes each line's and term's `.created`, `.updated` or `.deleted`.
 */
final readonly class SaveScheduleDraft
{
    /** The most days a discount may wait to be earned: a year (the CHECK `pay_by_days_range`). */
    public const int MAX_PAY_BY_DAYS = 366;

    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  array<array-key, array{head_id: string, class_id: string|null, amount: Money}>  $lines
     * @param  array<string, string>  $planRates
     * @param  array<string, int|string|null>  $planPayBy
     */
    public function handle(FeeScheduleVersion $draft, array $lines, array $planRates, array $planPayBy = []): void
    {
        $this->current->require();
        AccessContext::require(FeesPermission::SETUP);

        Transactions::run(fn () => $this->apply(self::lockDraft($draft), $lines, $planRates, $planPayBy));
    }

    /** Locks $draft FOR UPDATE and refuses it unless it is still a draft. */
    public static function lockDraft(FeeScheduleVersion $draft): FeeScheduleVersion
    {
        $locked = FeeScheduleVersion::query()->whereKey($draft->id)->with(['academicYear', 'lines', 'terms'])->lockForUpdate()->firstOrFail();

        return $locked->isDraft() ? $locked : throw new FieldError('form', 'fees.schedule.not_draft');
    }

    /**
     * Writes $lines, $planRates and $planPayBy into $locked, a draft this transaction holds (lockDraft); returns how
     * many lines it now has.
     *
     * @param  array<array-key, array{head_id: string, class_id: string|null, amount: Money}>  $lines
     * @param  array<string, string>  $planRates
     * @param  array<string, int|string|null>  $planPayBy
     */
    public function apply(FeeScheduleVersion $locked, array $lines, array $planRates, array $planPayBy = []): int
    {
        $rates = self::rates($planRates);
        $payBy = self::payBy($planPayBy);
        $terms = $locked->terms->keyBy(fn (FeeSchedulePlanTerm $term): string => $term->plan->value);
        self::payByHasRates($terms->all(), $rates, $payBy);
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

        foreach (array_unique([...array_keys($rates), ...array_keys($payBy)]) as $plan) {
            $term = $terms->get($plan) ?? new FeeSchedulePlanTerm(['fee_schedule_version_id' => $locked->id, 'plan' => $plan]);
            if (array_key_exists($plan, $rates) && $term->discount_rate !== DiscountRate::normalise($rates[$plan])) {
                $term->discount_rate = $rates[$plan];
            }
            if (array_key_exists($plan, $payBy)) {
                $term->pay_by_days = $payBy[$plan];
            }
            if (! $term->exists || $term->isDirty()) {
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
     * The pay-by days checked (pilot plan F2.1): each null, or a whole number from 0 to 366, given as a number or as
     * its digits.
     *
     * @param  array<string, int|string|null>  $planPayBy
     * @return array<string, int|null>
     */
    private static function payBy(array $planPayBy): array
    {
        $days = [];
        foreach ($planPayBy as $plan => $given) {
            if (FeePlan::tryFrom($plan) === null) {
                throw new FieldError('plan_pay_by', 'fees.schedule.plan_invalid');
            }
            $whole = is_string($given) && preg_match('/^\d{1,3}$/', $given) === 1 ? (int) $given : $given;
            if ($whole !== null && (! is_int($whole) || $whole < 0 || $whole > self::MAX_PAY_BY_DAYS)) {
                throw new FieldError("plan_pay_by.{$plan}", 'fees.schedule.pay_by_invalid');
            }
            $days[$plan] = $whole;
        }

        return $days;
    }

    /**
     * Refuses days on a plan whose discount, as this save leaves it (the rate given, else the term's, else none), is
     * nothing: there would be nothing to earn (the CHECK `pay_by_needs_rate` is the backstop).
     *
     * @param  array<string, FeeSchedulePlanTerm>  $terms  by plan
     * @param  array<string, string>  $rates
     * @param  array<string, int|null>  $payBy
     */
    private static function payByHasRates(array $terms, array $rates, array $payBy): void
    {
        foreach (FeePlan::cases() as $plan) {
            $term = $terms[$plan->value] ?? null;
            $days = array_key_exists($plan->value, $payBy) ? $payBy[$plan->value] : $term?->pay_by_days;
            $rate = DiscountRate::normalise($rates[$plan->value] ?? $term->discount_rate ?? '0');
            if ($days !== null && $rate === DiscountRate::normalise('0')) {
                throw new FieldError("plan_pay_by.{$plan->value}", 'fees.schedule.pay_by_needs_rate');
            }
        }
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
