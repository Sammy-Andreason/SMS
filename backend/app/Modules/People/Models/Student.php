<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StudentFactory;
use App\Modules\People\Dzongkhag;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Gender;
use App\Modules\People\StudentStatus;
use App\Modules\School\AcademicYearStatus;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Database\Like;
use App\Platform\Identity\ReconcilesLogins;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A student of one school. Saved by SaveStudent; enrolled by EnrolStudent; re-admitted by ReadmitStudent.
 *
 * The CID is never stored in clear (HasEncryptedCid). The passport number is encrypted too (no index), hidden from
 * serialisation and redacted in the audit log. The fields of the admission form follow ARCHITECTURE 3.15; the
 * questionnaire's answers are a StudentQuestionnaire, the health part read only through HealthAccess.
 * has_allergy_note is kept by SaveQuestionnaire: true while the health answers hold an allergy.
 *
 * @property string $id
 * @property string $school_id
 * @property string $first_name
 * @property string $last_name
 * @property string $admission_no unique within the school
 * @property Carbon|null $date_of_birth
 * @property Gender|null $gender
 * @property string|null $cid the CID, decrypted (virtual)
 * @property string|null $cid_encrypted
 * @property string|null $cid_hash
 * @property string|null $email normalised: lowercase, trimmed
 * @property string|null $phone normalised: E.164
 * @property string|null $nationality
 * @property string|null $passport_no decrypted
 * @property string|null $emis_code unique within the school
 * @property string|null $religion
 * @property string|null $home_language
 * @property string|null $previous_school
 * @property string|null $previous_grade
 * @property Carbon|null $application_date
 * @property string|null $application_no unique within the school
 * @property string|null $office_remarks
 * @property string|null $present_village
 * @property string|null $present_gewog
 * @property Dzongkhag|null $present_dzongkhag
 * @property string|null $permanent_village
 * @property string|null $permanent_gewog
 * @property Dzongkhag|null $permanent_dzongkhag
 * @property bool $has_allergy_note
 * @property bool $login_enabled the school lets this student sign in (PRD 6.2)
 * @property StudentStatus $status
 * @property-read Enrolment|null $currentEnrolment
 * @property-read Collection<int, Enrolment> $enrolments
 * @property-read Collection<int, Guardian> $guardians
 * @property-read Collection<int, StudentEmergencyContact> $emergencyContacts
 */
#[Fillable([
    'first_name', 'last_name', 'admission_no', 'date_of_birth', 'gender', 'cid', 'email', 'phone', 'login_enabled', 'status',
    'nationality', 'passport_no', 'emis_code', 'religion', 'home_language', 'previous_school', 'previous_grade',
    'application_date', 'application_no', 'office_remarks', 'present_village', 'present_gewog', 'present_dzongkhag',
    'permanent_village', 'permanent_gewog', 'permanent_dzongkhag',
])]
#[Hidden(['cid_encrypted', 'cid_hash', 'passport_no', 'has_allergy_note'])]
#[Classified(DataClass::Master)]
#[UseFactory(StudentFactory::class)]
class Student extends Model
{
    /** @use HasFactory<StudentFactory> */
    use Auditable, BelongsToSchool, HasEncryptedCid, HasFactory, ReconcilesLogins;

    protected $table = 'students';

    /** @var array<string, mixed> */
    protected $attributes = ['has_allergy_note' => false];

    public function loginSubjectKind(): SubjectKind
    {
        return SubjectKind::Student;
    }

    /**
     * @return HasMany<Enrolment, $this>
     */
    public function enrolments(): HasMany
    {
        return $this->hasMany(Enrolment::class);
    }

    /**
     * The enrolment in the school's current academic year that is not void (none between years, or if not
     * enrolled).
     *
     * @return HasOne<Enrolment, $this>
     */
    public function currentEnrolment(): HasOne
    {
        return $this->hasOne(Enrolment::class)
            ->where('status', '!=', EnrolmentStatus::Void)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current));
    }

    /**
     * Current guardians only: an ended link (UnlinkGuardian) is history, read through GuardianStudent::ended().
     *
     * @return BelongsToMany<Guardian, $this>
     */
    public function guardians(): BelongsToMany
    {
        return $this->belongsToMany(Guardian::class, 'guardian_students')->withPivot('is_primary', 'role', 'relationship')->wherePivotNull('ended_at');
    }

    /**
     * @return HasMany<StudentEmergencyContact, $this>
     */
    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(StudentEmergencyContact::class);
    }

    /**
     * The student's leaving day recorded in advance (SaveStudent), while it has not passed: they still attend until
     * then. Null when none is recorded. Read from the enrolments already loaded when they are.
     */
    public function leavingOn(): ?Carbon
    {
        $enrolments = $this->relationLoaded('enrolments') ? $this->enrolments : $this->enrolments()->leavingAhead()->get();

        return $enrolments->first(fn (Enrolment $enrolment): bool => $enrolment->status === EnrolmentStatus::Active && $enrolment->leaving_on !== null)?->leaving_on;
    }

    /** Whether the health answers hold an allergy (the badge every viewer of the student sees, O25). */
    public function hasAllergyNote(): bool
    {
        return $this->has_allergy_note;
    }

    /**
     * The students a search finds (the fees screens' student search and payments search): by admission number, from
     * its start, or by each word of it in the first or last name. Typed text is taken literally (Platform Like).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function matching(Builder $query, string $typed): void
    {
        $term = Like::term($typed);
        $query->where(function (Builder $either) use ($term, $typed): void {
            $either->where('students.admission_no', 'ilike', Like::literal($term).'%')
                ->orWhere(function (Builder $named) use ($typed): void {
                    foreach (Like::words($typed) as $word) {
                        $pattern = Like::containing($word);
                        $named->where(fn (Builder $name) => $name->where('students.first_name', 'ilike', $pattern)->orWhere('students.last_name', 'ilike', $pattern));
                    }
                });
        });
    }

    /** "First Last", as the screens name the student. */
    public function fullName(): string
    {
        return $this->first_name.' '.$this->last_name;
    }

    /**
     * Locks the student's row (FOR NO KEY UPDATE) before a write about the student, inside the caller's transaction.
     *
     * The lock order, for every Action that writes about a student: this row first, then the student's enrolments,
     * then their placements. EnrolStudent's share lock on the row waits for such a write (and then sees it); no key
     * update, so PromoteYear's foreign-key locks on the row, taken while it holds enrolment locks, do not wait for it.
     */
    public static function lockForRelatedWrite(string $id): void
    {
        self::query()->whereKey($id)->lock('for no key update')->first(['id']);
    }

    /**
     * @return list<string>
     */
    protected function auditRedact(): array
    {
        return ['passport_no'];
    }

    /**
     * @return list<string>
     */
    protected function auditArchivedStatuses(): array
    {
        return [StudentStatus::Left->value];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'gender' => Gender::class,
            'cid_encrypted' => 'encrypted',
            'passport_no' => 'encrypted',
            'application_date' => 'date',
            'present_dzongkhag' => Dzongkhag::class,
            'permanent_dzongkhag' => Dzongkhag::class,
            'has_allergy_note' => 'boolean',
            'login_enabled' => 'boolean',
            'status' => StudentStatus::class,
        ];
    }
}
