<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StudentFactory;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Gender;
use App\Modules\People\StudentStatus;
use App\Modules\People\Support\CidHasher;
use App\Modules\School\AcademicYearStatus;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\ReconcilesLogins;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use SensitiveParameter;

/**
 * A student of one school. Saved by SaveStudent; enrolled by EnrolStudent; re-admitted by ReadmitStudent.
 *
 * The CID is never stored in clear: `cid` is a virtual attribute whose setter writes `cid_encrypted` (Laravel's
 * encryption) and `cid_hash` (CidHasher's blind index, for duplicates). Both columns are hidden from
 * serialisation and always redacted in the audit log.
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
 * @property bool $login_enabled the school lets this student sign in (PRD 6.2)
 * @property StudentStatus $status
 * @property-read Enrolment|null $currentEnrolment
 * @property-read Collection<int, Enrolment> $enrolments
 * @property-read Collection<int, Guardian> $guardians
 */
#[Fillable(['first_name', 'last_name', 'admission_no', 'date_of_birth', 'gender', 'cid', 'email', 'phone', 'login_enabled', 'status'])]
#[Hidden(['cid_encrypted', 'cid_hash'])]
#[Classified(DataClass::Master)]
#[UseFactory(StudentFactory::class)]
class Student extends Model
{
    /** @use HasFactory<StudentFactory> */
    use Auditable, BelongsToSchool, HasFactory, ReconcilesLogins;

    protected $table = 'students';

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
     * @return BelongsToMany<Guardian, $this>
     */
    public function guardians(): BelongsToMany
    {
        return $this->belongsToMany(Guardian::class, 'guardian_students')->withPivot('is_primary');
    }

    /**
     * @return Attribute<string|null, string|null>
     */
    protected function cid(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                $cid = $this->getAttribute('cid_encrypted');

                return is_string($cid) ? $cid : null;
            },
            set: function (#[SensitiveParameter] ?string $cid): array {
                $cid = $cid === null ? '' : CidHasher::normalize($cid);

                if ($cid === '') {
                    return ['cid_encrypted' => null, 'cid_hash' => null];
                }

                // Hash first: with no key it throws before anything is set.
                $hash = CidHasher::hash($cid);

                // An Attribute setter's array bypasses casts, so encrypt as the encrypted cast would.
                return ['cid_hash' => $hash, 'cid_encrypted' => $this->castAttributeAsEncryptedString('cid_encrypted', $cid)];
            },
        );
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
            'login_enabled' => 'boolean',
            'status' => StudentStatus::class,
        ];
    }
}
