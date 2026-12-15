<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffFactory;
use App\Modules\People\EmploymentType;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A staff member of one school. Saved by SaveStaff and archived (never deleted) by ArchiveStaff.
 *
 * The CID is never stored in clear (HasEncryptedCid, unique among the school's staff): only people.staff.private
 * holders see it in full or change it (T5).
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $email normalised: lowercase, trimmed
 * @property string|null $phone normalised: E.164
 * @property string|null $staff_no the school's own number, unique within the school
 * @property Carbon|null $joined_on
 * @property string|null $cid the CID, decrypted (virtual)
 * @property string|null $cid_encrypted
 * @property string|null $cid_hash
 * @property EmploymentType|null $employment_type
 * @property Carbon|null $contract_ends_on
 * @property Carbon|null $probation_ends_on
 * @property string|null $qualifications free text, at most 2,000 characters
 * @property Carbon|null $archived_at
 * @property-read Collection<int, StaffRole> $roles
 */
#[Fillable([
    'name', 'email', 'phone', 'staff_no', 'joined_on', 'archived_at',
    'cid', 'employment_type', 'contract_ends_on', 'probation_ends_on', 'qualifications',
])]
#[Hidden(['cid_encrypted', 'cid_hash'])]
#[Classified(DataClass::Master)]
#[UseFactory(StaffFactory::class)]
class Staff extends Model
{
    /** @use HasFactory<StaffFactory> */
    use Auditable, BelongsToSchool, HasEncryptedCid, HasFactory, ReconcilesLogins;

    protected $table = 'staff';

    public function loginSubjectKind(): SubjectKind
    {
        return SubjectKind::Staff;
    }

    /**
     * @return HasMany<StaffRole, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(StaffRole::class);
    }

    /**
     * The staff who may be chosen: not archived (the facilitator picker's and its check's rule).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('archived_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'joined_on' => 'date',
            'archived_at' => 'datetime',
            'cid_encrypted' => 'encrypted',
            'employment_type' => EmploymentType::class,
            'contract_ends_on' => 'date',
            'probation_ends_on' => 'date',
        ];
    }
}
