<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Identity\ReconcilesLogins;
use App\Platform\Identity\SubjectKind;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $email normalised: lowercase, trimmed
 * @property string|null $phone normalised: E.164
 * @property string|null $staff_no the school's own number, unique within the school
 * @property Carbon|null $joined_on
 * @property Carbon|null $archived_at
 * @property-read Collection<int, StaffRole> $roles
 */
#[Fillable(['name', 'email', 'phone', 'staff_no', 'joined_on', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(StaffFactory::class)]
class Staff extends Model
{
    /** @use HasFactory<StaffFactory> */
    use Auditable, BelongsToSchool, HasFactory, ReconcilesLogins;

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
        return ['joined_on' => 'date', 'archived_at' => 'datetime'];
    }
}
