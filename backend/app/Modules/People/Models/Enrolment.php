<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\EnrolmentFactory;
use App\Modules\People\EnrolmentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A student's one enrolment in one academic year, in one class (ARCHITECTURE 3.6). Its sections over the year
 * are dated placements. Written by EnrolStudent, ChangeSection (placements only), ChangeClass (a correction of
 * the class), SaveStudent (closing it when the student leaves), ReadmitStudent (reopening it when they return),
 * VoidEnrolment (a mistake: status void, the row kept) and PromoteYear. The database keeps student_id and
 * academic_year_id as they were created, one enrolment per student and year among those that are not void, and
 * status active exactly while left_on is null (a void one may have a leaving date or none).
 *
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $academic_year_id
 * @property string $class_id
 * @property int|null $roll_no
 * @property EnrolmentStatus $status
 * @property Carbon $joined_on
 * @property Carbon|null $left_on
 * @property Carbon|null $leaving_on a leaving day recorded in advance: set only while the enrolment is active and the
 *                                   day has not passed (SaveStudent sets it, CancelLeavingDay clears it, SettleLeavingDays
 *                                   turns it into left_on once it has passed)
 * @property-read Student $student
 * @property-read AcademicYear $academicYear
 * @property-read EnrolmentPlacement|null $currentPlacement
 * @property-read Collection<int, EnrolmentPlacement> $placements
 */
#[Fillable(['student_id', 'academic_year_id', 'class_id', 'roll_no', 'status', 'joined_on', 'left_on', 'leaving_on'])]
#[Classified(DataClass::Master)]
#[UseFactory(EnrolmentFactory::class)]
class Enrolment extends Model
{
    /** @use HasFactory<EnrolmentFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'enrolments';

    /**
     * @return BelongsTo<Student, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * @return BelongsTo<AcademicYear, $this>
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * @return HasMany<EnrolmentPlacement, $this>
     */
    public function placements(): HasMany
    {
        return $this->hasMany(EnrolmentPlacement::class);
    }

    /**
     * The open placement (ends_on null); the database allows at most one.
     *
     * @return HasOne<EnrolmentPlacement, $this>
     */
    public function currentPlacement(): HasOne
    {
        return $this->hasOne(EnrolmentPlacement::class)->whereNull('ends_on');
    }

    /**
     * The active enrolments in a year that has not started (status upcoming): those a leaving closes or voids as the
     * leaver chooses (SaveStudent, owner decision O13), and so those the leave screen asks about.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function activeInUpcomingYear(Builder $query): void
    {
        $query->where('enrolments.status', EnrolmentStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Upcoming));
    }

    /**
     * The active enrolments with a leaving day recorded in advance (`leaving_on`): the student still attends, and
     * leaves on that day.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function leavingAhead(Builder $query): void
    {
        $query->where('enrolments.status', EnrolmentStatus::Active)->whereNotNull('enrolments.leaving_on');
    }

    /**
     * The left enrolments closed on or before their year's first day: a coming-year enrolment a leaving closed before
     * it started (O13's close). ReadmitStudent voids such a one on a return; the student page does not take its day
     * as the day the student left.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function closedAhead(Builder $query): void
    {
        $query->where('enrolments.status', EnrolmentStatus::Left)
            ->whereHas('academicYear', fn (Builder $year) => $year->whereColumn('enrolments.left_on', '<=', 'academic_years.starts_on'));
    }

    /**
     * The student's enrolment in the year that is not void (one at most).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ofStudentInYear(Builder $query, string $studentId, string $yearId): void
    {
        $query->where('enrolments.student_id', $studentId)->where('enrolments.academic_year_id', $yearId)->where('enrolments.status', '!=', EnrolmentStatus::Void);
    }

    /**
     * @return list<string>
     */
    protected function auditArchivedStatuses(): array
    {
        return [EnrolmentStatus::Left->value];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'roll_no' => 'integer',
            'status' => EnrolmentStatus::class,
            'joined_on' => 'date',
            'left_on' => 'date',
            'leaving_on' => 'date',
        ];
    }
}
