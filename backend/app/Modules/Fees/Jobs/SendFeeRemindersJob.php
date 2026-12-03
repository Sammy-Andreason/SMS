<?php

declare(strict_types=1);

namespace App\Modules\Fees\Jobs;

use App\Modules\Fees\Actions\SendFeeReminders;
use App\Modules\Fees\ReminderOutcome;
use App\Modules\Fees\Support\ReminderSettings;
use App\Platform\Audit\AuditWriter;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\DailyRun;
use App\Platform\Tenancy\Jobs\Queues;
use App\Platform\Tenancy\Jobs\SchoolJob;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Illuminate\Queue\TimeoutExceededException;
use Throwable;

/**
 * The day's overdue SMS reminders (design 9.1, 9.2, D30), per school with fees on, on the `notifications` queue.
 * The hourly fan-out (routes/console.php) queues it only where it is due (isDue: reminders on, the school's hour
 * `fees.reminders.send_at` reached in its own time zone (a whole hour, review I1), and no run yet for its today), so
 * a school is reminded once a day, from its own hour, and a run an error or a timeout ended is run again the next
 * hour, where the day's rows already written are skipped (SendFeeReminders). One try, and a timeout below the queue's
 * retry_after (90 s), so a run is never handed to a second worker while the first runs; a timeout is audited
 * (`fees.reminder.failed`, with the counts so far) by failed(), as GenerateDuesJob does (review M12).
 */
final class SendFeeRemindersJob extends SchoolJob
{
    public const string SCHEDULE = 'fees:send-reminders';

    public const string FAILED = 'fees.reminder.failed';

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

    public function __construct()
    {
        parent::__construct();
        $this->onQueue(Queues::NOTIFICATIONS);
    }

    /** Whether the current school's run is due: reminders on, from its send hour, and not yet run for its today. */
    public static function isDue(): bool
    {
        $clock = app(SchoolClock::class);
        $settings = app(ReminderSettings::class);

        return $settings->enabled()
            && $clock->local($clock->now())->hour >= $settings->sendHour()
            && ! DailyRun::doneOn(ReminderOutcome::RUN_AUDIT, $clock->today());
    }

    public function handle(SendFeeReminders $reminders, SchoolClock $clock): void
    {
        if (! self::isDue()) {
            return;
        }

        self::$progress = [];
        $reminders->handle($clock->today(), function (array $counts): void {
            self::$progress = $counts;
        });
        self::$progress = null;
    }

    /**
     * Called by the worker outside the job's middleware (no school is current): a timeout is audited here, with the
     * counts the run had reached.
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
