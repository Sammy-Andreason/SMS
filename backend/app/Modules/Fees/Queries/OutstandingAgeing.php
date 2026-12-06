<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Support\AgeingBuckets;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What is owed now, by class, aged (design 8.1, C14): each charge's owed (Outstanding::owed(), the one statement of
 * it) in its enrolment's class, in one grouped statement. Not due: today is not past the due day plus the grace days
 * (Outstanding::overdue(), the one SQL of the overdue rule, `fees.grace_days`, D4; carry 4); else by how many days it
 * is past that day: 1–30, 31–60, 61–90 and over 90. The figures are today's, so the total is what the books hold on
 * Fees receivable now.
 */
final class OutstandingAgeing
{
    /** The upper bounds, in days past the due day plus grace, of the ageing columns before the last (shared with Payables). */
    public const array BOUNDS = AgeingBuckets::BOUNDS;

    /**
     * The ageing columns, in order: not due, then BOUNDS' buckets, then over the last: AgeingBuckets::keys() with "days_"
     * before each bound's (a column name may not start with a digit). Literal, since they name SQL columns; AgeingTest
     * holds that they are exactly the shared buckets, so they cannot drift from the bounds.
     */
    public const array COLUMNS = ['not_due', 'days_1_30', 'days_31_60', 'days_61_90', 'over_90'];

    /**
     * @return list<array{class_id: string, name: string, figures: array<string, Money>}> in the classes' order;
     *                                                                                    figures by COLUMNS and `outstanding`
     */
    public static function byClass(CarbonImmutable $today): array
    {
        $grace = app(Settings::class)->int('fees.grace_days');
        [$overdue, $bindings] = Outstanding::overdue('fee_charges', $grace, $today);
        // Each charge's days past its due day plus grace, once (simplify #9): nothing while not overdue (the shared
        // rule decides that), else at least 1.
        $charges = Outstanding::owed()->addSelect('fee_charges.enrolment_id')
            ->selectRaw("case when {$overdue} then ?::date - (fee_charges.due_on + ?::int) else 0 end as late", [...$bindings, $today->toDateString(), $grace]);

        $query = DB::query()->fromSub($charges, 'o')
            ->join('enrolments as e', 'e.id', '=', 'o.enrolment_id')->join('classes as k', 'k.id', '=', 'e.class_id')
            ->where('o.owed', '>', 0)
            ->groupBy('k.id', 'k.name', 'k.position')
            ->selectRaw('k.id::text as class_id, k.name, sum(o.owed)::bigint as outstanding, coalesce(sum(o.owed) filter (where o.late = 0), 0)::bigint as not_due');
        $lower = 1;
        foreach (self::BOUNDS as $i => $upper) {
            $query->selectRaw('coalesce(sum(o.owed) filter (where o.late between ? and ?), 0)::bigint as '.self::COLUMNS[$i + 1], [$lower, $upper]);
            $lower = $upper + 1;
        }
        $query->selectRaw('coalesce(sum(o.owed) filter (where o.late >= ?), 0)::bigint as over_90', [$lower]);

        $rows = [];
        foreach ($query->orderBy('k.position')->orderBy('k.name')->get() as $row) {
            $figures = [];
            foreach ([...self::COLUMNS, 'outstanding'] as $column) {
                $value = $row->{$column} ?? 0;
                $figures[$column] = Money::chhetrum(is_numeric($value) ? (int) $value : 0);
            }
            $rows[] = ['class_id' => is_string($row->class_id ?? null) ? $row->class_id : '', 'name' => is_string($row->name ?? null) ? $row->name : '', 'figures' => $figures];
        }

        return $rows;
    }
}
