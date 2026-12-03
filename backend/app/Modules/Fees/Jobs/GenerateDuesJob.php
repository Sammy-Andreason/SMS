<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\DuesScope;
use App\Modules\Fees\Support\GenerateResult;
use App\Modules\Fees\Support\GenerateTally;
use App\Platform\Audit\AuditWriter;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\DailyRun;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * Daily dues generation (design 3.7, 9.1), per school with fees on. The hourly fan-out (routes/console.php) queues
 * it only where it is due (isDue: 02:00 or later in the school's time zone, and no successful run yet for the
 * school's today), so a run an error ended, or a night the clock skipped 02:00, is run again the next hour. Then, as
 * of the school's today, for every enrolment not void whose billing period ended no more than sixty days ago (one
 * with no fee enrolment yet: while its year's calendar runs that late and the year has a published schedule, ruling
 * R-b), a chunk at a time: a plain read finds the enrolments with a charge to make (GenerateDues::pendingAmong), and
 * each of those is run in its own transaction (GenerateDues). A refusal (no open month, the books, a year with no
 * fee calendar yet) is counted; an enrolment an unexpected error stops is reported and counted (`failed`), and the
 * run goes on.
 *
 * On success one `fees.dues.generated` audit event with the counts, which is also the day's "done" mark. An
 * unexpected error is audited (`fees.dues.failed`, with the counts so far) and thrown again; what was committed
 * stays, and the next run adds the rest. One try, and a timeout below the queue's retry_after (90 s), so a long night
 * is never handed to a second worker while the first runs: a run that times out is audited by failed() and picked
 * up the next hour where it stopped.
 */
final class GenerateDuesJob extends SchoolJob
{
    public const string SCHEDULE = 'fees:generate-dues';

    public const string AUDIT = 'fees.dues.generated';

    public const string FAILED = 'fees.dues.failed';

    /** The school's hour the run is due from. */
    public const int HOUR = 2;

    /** How long after its billing period ends an enrolment is still generated (late changes, a leaver's last months). */
    public const int DAYS_AFTER = 60;

    private const int CHUNK = 100;

    /** The refusal counted for an enrolment whose year has a published schedule but no fee calendar yet. */
    public const string NO_CALENDAR = 'fees.calendar.missing';

    /**
     * The counts of the run in progress in this worker process, for failed() after a timeout; null between runs.
     *
     * @var array<string, mixed>|null
     */
    public static ?array $progress = null;

    public int $tries = 1;

    /** Below the default connection's retry_after (90 s). */
    public int $timeout = 80;

    /** A timeout fails the job, so failed() audits it. */
    public bool $failOnTimeout = true;

    /** Whether the current school's run is due: from 02:00 its time, and not yet done for its today. */
    public static function isDue(): bool
    {
        $clock = app(SchoolClock::class);

        return $clock->local($clock->now())->hour >= self::HOUR
            && ! DailyRun::doneOn(self::AUDIT, $clock->today());
    }

    public function handle(GenerateDues $generate, SchoolClock $clock, AuditWriter $audit): void
    {
        if (! self::isDue()) {
            return;
        }

        $today = CarbonImmutable::parse($clock->today()->toDateString());
        $context = new DuesContext;
        $tally = new GenerateTally;
        $considered = 0;

        $counts = function () use ($tally, &$considered, $today): array {
            return [...$tally->toAudit(), 'enrolments' => $considered, 'as_of' => $today->toDateString()];
        };
        self::$progress = $counts();

        try {
            DuesScope::enrolments($today->subDays(self::DAYS_AFTER)->toDateString())->with('academicYear')
                ->chunkById(self::CHUNK, function (Collection $enrolments) use ($generate, $today, $context, $tally, $counts, &$considered): void {
                    $considered += $enrolments->count();
                    $found = GenerateDues::pendingAmong($enrolments, $today, $context);
                    foreach ($found['noCalendar'] as $ignored) {
                        $tally->add(GenerateResult::refused(self::NO_CALENDAR));
                    }
                    foreach ($found['pending'] as $enrolmentId) {
                        // One enrolment an unexpected error stops (bad data, a backstop) is reported and counted, and
                        // the run goes on: a school's billing never hangs on one row (re-review N1).
                        try {
                            $tally->add($generate->attempt($enrolmentId, $today, $context, pending: true));
                        } catch (Throwable $e) {
                            report(ScrubbedFailure::of("Dues for enrolment [{$enrolmentId}]", $e));
                            $tally->failed();
                        }
                        self::$progress = $counts();
                    }
                });
        } catch (Throwable $e) {
            $audit->record(self::FAILED, after: [...$counts(), 'error' => $e::class]);
            self::$progress = null;

            throw $e;
        }

        $audit->record(self::AUDIT, after: $counts());
        self::$progress = null;
    }

    /**
     * Called by the worker outside the job's middleware (no school is current): a timeout is audited here, with the
     * counts the run had reached (re-review N5; the worker calls this in the process that ran the job).
     */
    public function failed(?Throwable $e): void
    {
        $school = School::query()->find($this->schoolId);
        if ($school === null || ! $e instanceof TimeoutExceededException) {
            return;
        }

        app(CurrentSchool::class)->run($school, fn () => app(AuditWriter::class)->record(self::FAILED, after: [...self::$progress ?? [], 'error' => $e::class]));
        self::$progress = null;
    }
}
