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
use App\Platform\Tenancy\SchoolClock;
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
 * @property bool $works_during_breaks whether their working days run through student breaks and between academic years
 *                                     (yes), or follow the school days (no), as it stands now. Not fillable: SaveStaff
 *                                     alone sets it, with a StaffBreakSwitch row saying from which day. Leave decides
 *                                     a day by that history, never by this column
 * @property Carbon|null $archived_at
 * @property-read Collection<int, StaffRole> $roles
 * @property-read Collection<int, StaffPosition> $positions
 * @property-read Collection<int, StaffBankAccount> $bankAccounts
 * @property-read Collection<int, StaffBreakSwitch> $breakSwitches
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

    /** Yes unless said (the column's default too): SaveStaff says no for a new holder of the facilitator role. */
    protected $attributes = ['works_during_breaks' => true];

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
     * Every dated position, the history (P3, T8).
     *
     * @return HasMany<StaffPosition, $this>
     */
    public function positions(): HasMany
    {
        return $this->hasMany(StaffPosition::class);
    }

    /**
     * Every dated bank account, the history (P3, T8). Its number is people.staff.private's alone to see (last four).
     *
     * @return HasMany<StaffBankAccount, $this>
     */
    public function bankAccounts(): HasMany
    {
        return $this->hasMany(StaffBankAccount::class);
    }

    /**
     * Every setting of "works during student breaks", the history (review I1): each in force from its day.
     *
     * @return HasMany<StaffBreakSwitch, $this>
     */
    public function breakSwitches(): HasMany
    {
        return $this->hasMany(StaffBreakSwitch::class);
    }

    /**
     * Every document, voided ones too (P4): the staff page lists those that stand, to people.staff.private holders.
     *
     * @return HasMany<StaffDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(StaffDocument::class);
    }

    /** The position in force on the school's today: the latest dated on or before it; null when none is yet. */
    public function currentPosition(): ?StaffPosition
    {
        return $this->positions()->where('effective_from', '<=', app(SchoolClock::class)->today()->toDateString())
            ->orderByDesc('effective_from')->first();
    }

    /** The bank account in force on the school's today: the latest dated on or before it; null when none is yet. */
    public function currentBankAccount(): ?StaffBankAccount
    {
        return $this->bankAccounts()->where('effective_from', '<=', app(SchoolClock::class)->today()->toDateString())
            ->orderByDesc('effective_from')->first();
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
            'works_during_breaks' => 'boolean',
        ];
    }
}
