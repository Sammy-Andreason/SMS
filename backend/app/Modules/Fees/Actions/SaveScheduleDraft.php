<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions;

use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeSchedulePlanTerm;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Saves a draft schedule version's prices and plan discounts (design 3.3). $lines is the whole price list: a line
 * of the draft not in it is removed, one in it is added or has its amount changed. Each line is
 *  - head_id: a live head of the school that is generated (not ad hoc), or `lines.{i}` / `fees.schedule.head_invalid`;
 *  - class_id: null for every class, or a live class of the school (`lines.{i}` / `fees.schedule.class_invalid`);
 *  - amount: above zero (`lines.{i}` / `fees.schedule.amount_positive`): a head with no price is left out, not 0.
 * A head and class given twice is refused (`lines.{i}` / `fees.schedule.line_duplicate`). $planRates (FeePlan value
 * => rate) sets the plans given; a rate is a decimal from 0 up to (not including) 1, at most six places (`0.05` is
 * five percent), or `plan_rates.{plan}` / `fees.schedule.rate_invalid`; an unknown plan is `plan_rates` /
 * `fees.schedule.plan_invalid`.
 *
 * Needs fees.setup.manage. The draft is locked FOR UPDATE and must still be a draft (`form`,
 * `fees.schedule.not_draft`; the database refuses it anyway, ScheduleTriggers). Every change goes through the
 * models, so Auditable writes each line's and term's `.created`, `.updated` or `.deleted`.
 */
final readonly class SaveScheduleDraft
{
    public const string PERMISSION = 'fees.setup.manage';

    /** A rate as numeric(9,6) holds it, from 0 up to (not including) 1. */
    private const string RATE = '/^0(?:\.\d{1,6})?$/D';

    public function __construct(private CurrentSchool $current) {}

    /**
     * @param  list<array{head_id: string, class_id: string|null, amount: Money}>  $lines
     * @param  array<string, string>  $planRates
     */
    public function handle(FeeScheduleVersion $draft, array $lines, array $planRates): void
    {
        $this->current->require();
        AccessContext::require(self::PERMISSION);

        $rates = self::rates($planRates);

        Transactions::run(function () use ($draft, $lines, $rates): void {
            self::lockDraft($draft);
            $wanted = self::lines($lines);

            $existing = [];
            foreach (FeeScheduleLine::query()->where('fee_schedule_version_id', $draft->id)->orderBy('id')->get() as $line) {
                $existing[self::key($line->fee_head_id, $line->class_id)] = $line;
            }

            foreach ($existing as $key => $line) {
                if (! isset($wanted[$key])) {
                    $line->delete();
                }
            }

            foreach ($wanted as $key => $line) {
                $row = $existing[$key] ?? new FeeScheduleLine(['fee_schedule_version_id' => $draft->id, 'fee_head_id' => $line['head_id'], 'class_id' => $line['class_id']]);
                $row->amount = $line['amount'];
                $row->save();
            }

            foreach ($rates as $plan => $rate) {
                $term = FeeSchedulePlanTerm::query()->where('fee_schedule_version_id', $draft->id)->where('plan', $plan)->first()
                    ?? new FeeSchedulePlanTerm(['fee_schedule_version_id' => $draft->id, 'plan' => $plan]);
                if (! $term->exists || $term->discount_rate !== bcadd($rate, '0', 6)) {
                    $term->discount_rate = $rate;
                    $term->save();
                }
            }
        });
    }

    /** Locks $draft FOR UPDATE and refuses it unless it is still a draft. */
    public static function lockDraft(FeeScheduleVersion $draft): FeeScheduleVersion
    {
        $locked = FeeScheduleVersion::query()->whereKey($draft->id)->lockForUpdate()->firstOrFail();

        return $locked->isDraft() ? $locked : throw new FieldError('form', 'fees.schedule.not_draft');
    }

    /**
     * @param  array<string, string>  $planRates
     * @return array<string, numeric-string>
     */
    private static function rates(array $planRates): array
    {
        $rates = [];
        foreach ($planRates as $plan => $rate) {
            if (FeePlan::tryFrom($plan) === null) {
                throw new FieldError('plan_rates', 'fees.schedule.plan_invalid');
            }
            if (preg_match(self::RATE, $rate) !== 1 || ! is_numeric($rate)) {
                throw new FieldError("plan_rates.{$plan}", 'fees.schedule.rate_invalid');
            }
            $rates[$plan] = $rate;
        }

        return $rates;
    }

    /**
     * The lines checked, by head and class.
     *
     * @param  list<array{head_id: string, class_id: string|null, amount: Money}>  $lines
     * @return array<string, array{head_id: string, class_id: string|null, amount: Money}>
     */
    private static function lines(array $lines): array
    {
        $heads = FeeHead::query()->live()->where('basis', '<>', FeeBasis::AdHoc)->pluck('id')->all();
        $classes = SchoolClass::query()->active()->pluck('id')->all();

        $checked = [];
        foreach ($lines as $index => $line) {
            $field = "lines.{$index}";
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
