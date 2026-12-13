<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Database\Factories\AbsenceAlertFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The family was told a student was absent at a day's roll call (table `attendance_absence_alerts`, S29). Fact: one
 * open (uncorrected) alert per student and day; corrected_at is set once, when they are told the student was present
 * after all, and a later absence that day opens a new alert (S188).
 *
 * @property string $id
 * @property string $school_id
 * @property string $enrolment_id
 * @property Carbon $attendance_date
 * @property Carbon $sent_at
 * @property Carbon|null $corrected_at
 */
#[Fillable(['enrolment_id', 'attendance_date', 'sent_at', 'corrected_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(AbsenceAlertFactory::class)]
class AbsenceAlert extends Model
{
    /** @use HasFactory<AbsenceAlertFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'attendance_absence_alerts';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['attendance_date' => 'date', 'sent_at' => 'datetime', 'corrected_at' => 'datetime'];
    }
}
