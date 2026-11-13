<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\StaffRoleFactory;
use App\Platform\Audit\Auditable;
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
 * One role a staff member holds in their school. Written by SaveStaff.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property Role $role a staff role (Role::isStaff)
 */
#[Fillable(['staff_id', 'role'])]
#[Classified(DataClass::Master)]
#[UseFactory(StaffRoleFactory::class)]
class StaffRole extends Model
{
    /** @use HasFactory<StaffRoleFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'staff_roles';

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
