<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Database\Factories\MonthlySummaryFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One enrolment's morning marks of one month, counted (table `attendance_monthly_summaries`; Draft, S200): the days
 * marked present (left early among them), absent and on leave, in any section, on any day. A projection of the marks
 * alone, written only by Queries\MonthlySummaries (from Sync\ApplyMark and Actions\RebuildMonthlySummaries); reports
 * apply the calendar and the placements when they read it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $enrolment_id
 * @property Carbon $month the month's first day
 * @property int $days_present
 * @property int $days_absent
 * @property int $days_leave
 * @property int $days_left_early
 */
#[Fillable(['enrolment_id', 'month', 'days_present', 'days_absent', 'days_leave', 'days_left_early'])]
#[Classified(DataClass::Draft)]
#[UseFactory(MonthlySummaryFactory::class)]
class MonthlySummary extends Model
{
    /** @use HasFactory<MonthlySummaryFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'attendance_monthly_summaries';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'month' => 'date',
            'days_present' => 'integer',
            'days_absent' => 'integer',
            'days_leave' => 'integer',
            'days_left_early' => 'integer',
        ];
    }
}
