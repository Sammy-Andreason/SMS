<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffRoleFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Role;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One role a staff member holds in their school: one of the school's roles (role_id). Written by SaveStaff.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property string $role_id the school role held (school_roles)
 * @property Role|null $role legacy: the held role's built-in key, null for a custom role; set on every save from role_id
 */
#[Fillable(['staff_id', 'role_id', 'role'])]
#[Classified(DataClass::Master)]
#[UseFactory(StaffRoleFactory::class)]
class StaffRole extends Model
{
    /** @use HasFactory<StaffRoleFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'staff_roles';

    protected static function booted(): void
    {
        // The legacy role column never disagrees with role_id, whatever a caller wrote into it.
        static::saving(function (StaffRole $row): void {
            $row->role = SchoolRole::query()->find($row->role_id)?->built_in;
        });
    }

    /**
     * @return BelongsTo<SchoolRole, $this>
     */
    public function schoolRole(): BelongsTo
    {
        return $this->belongsTo(SchoolRole::class, 'role_id');
    }

    /**
     * @return BelongsTo<Staff, $this>
     */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['role' => Role::class];
    }
}
