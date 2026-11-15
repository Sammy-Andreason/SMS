<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Platform\Audit\AuditWriter;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Daily dues generation (design 3.7, 9.1), per school with fees on: queued every hour (routes/console.php), it runs
 * only when it is 02:00 in the school's time zone and returns at once otherwise. Then GenerateDues as of the
 * school's today for every enrolment not void whose billing period ended no more than sixty days ago (one with no
 * fee enrolment yet: while its year's calendar runs that late), whatever its year's status, a chunk of enrolments
 * at a time and one transaction per enrolment. An enrolment refused (no calendar, no open month) is counted, never
 * the end of the run. Writes one `fees.dues.generated` audit event with the counts.
 */
final class GenerateDuesJob extends SchoolJob
{
    public const string SCHEDULE = 'fees:generate-dues';

    public const string AUDIT = 'fees.dues.generated';

    /** The school's hour the run happens in. */
    public const int HOUR = 2;

    /** How long after its billing period ends an enrolment is still generated (late changes, a leaver's last months). */
    public const int DAYS_AFTER = 60;

    private const int CHUNK = 100;

    public function handle(GenerateDues $generate, SchoolClock $clock, AuditWriter $audit): void
    {
        if ($clock->local($clock->now())->hour !== self::HOUR) {
            return;
        }

        $today = $clock->today();
        $counts = ['enrolments' => 0, 'charges' => 0, 'total' => Money::zero(), 'no_open_month' => 0, 'refused' => []];

        self::due($today->subDays(self::DAYS_AFTER)->toDateString())->chunkById(self::CHUNK, function (Collection $enrolments) use ($generate, $today, &$counts): void {
            foreach ($enrolments as $enrolment) {
                $counts['enrolments']++;
                try {
                    $result = $generate->handle($enrolment, $today);
                } catch (FieldError $refused) {
                    $counts['refused'][$refused->messageKey] = ($counts['refused'][$refused->messageKey] ?? 0) + 1;

                    continue;
                }
                $counts['charges'] += $result->charges;
                $counts['total'] = $counts['total']->plus($result->total);
                $counts['no_open_month'] += $result->noOpenMonth ? 1 : 0;
            }
        });

        $audit->record(self::AUDIT, after: [...$counts, 'as_of' => $today->toDateString(), 'total' => $counts['total']->chhetrum]);
    }

    /**
     * The enrolments to generate: not void, and billed to $cutoff or later (with no fee enrolment yet, of a year
     * whose calendar covers $cutoff or later).
     *
     * @return Builder<Enrolment>
     */
    private static function due(string $cutoff): Builder
    {
        return Enrolment::query()
            ->where('status', '!=', EnrolmentStatus::Void)
            ->where(fn (Builder $query) => $query
                ->whereIn('id', FeeEnrolment::query()->where('billing_to', '>=', $cutoff)->select('enrolment_id'))
                ->orWhere(fn (Builder $query) => $query
                    ->whereNotIn('id', FeeEnrolment::query()->select('enrolment_id'))
                    ->whereIn('academic_year_id', FeePlanInstalment::query()->where('covers_to', '>=', $cutoff)->select('academic_year_id'))));
    }
}
