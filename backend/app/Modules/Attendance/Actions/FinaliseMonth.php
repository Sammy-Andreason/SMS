<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Actions;

use App\Modules\Attendance\AttendancePermission;
use App\Modules\Attendance\Models\MonthFinalisation;
use App\Modules\Attendance\Sync\ApplyMark;
use App\Platform\Audit\AuditWriter;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\FieldError;
use App\Platform\Sync\SyncCounter;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Finalises a month's attendance (attendance.month.finalise, the principal's): from then on a mark event for a day in
 * it is held for review (ARCH 6.2), and an accepted one may still change it (S56). $month names the month by any of
 * its days (S221). Only a month whose last day is before today, in the school's time zone, may be finalised
 * (month|attendance.finalise.not_over), and only once (month|attendance.finalise.already); undecided held events do
 * not stop it (S56). No reopening in part 1 (S30). It takes the attendance counter lock first, as a push does (S152),
 * so a push weighs each event either wholly before or wholly after the month is finalised, and two finalises of one
 * month queue rather than clash. Audited as attendance.month.finalised.
 */
final readonly class FinaliseMonth
{
    public const string AUDIT_ACTION = 'attendance.month.finalised';

    public function __construct(private SyncCounter $counter, private SchoolClock $clock, private AuditWriter $audit) {}

    /** @throws FieldError month: attendance.finalise.not_over, attendance.finalise.already */
    public function handle(CarbonImmutable $month): MonthFinalisation
    {
        $access = AccessContext::require(AttendancePermission::MONTH_FINALISE);
        $first = $month->startOfMonth();

        if ($first->endOfMonth()->toDateString() >= $this->clock->today()->toDateString()) {
            throw new FieldError('month', 'attendance.finalise.not_over');
        }

        return DB::transaction(function () use ($first, $access): MonthFinalisation {
            $this->counter->lock(ApplyMark::STREAM);
            if (MonthFinalisation::isFinalised($first)) {
                throw new FieldError('month', 'attendance.finalise.already');
            }

            $finalisation = MonthFinalisation::query()->create([
                'month' => $first->toDateString(),
                'finalised_by_user_id' => $access->userId,
                'finalised_at' => $this->clock->now(),
            ]);
            $this->audit->record(self::AUDIT_ACTION, $finalisation, after: ['month' => $first->toDateString()]);

            return $finalisation;
        });
    }
}
