<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Models;

use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\SchoolRolePermissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The school's decision for one role and one permission: granted true holds it, false records that the school took
 * it away (the sync never gives it back). No row means never decided. Audited.
 *
 * @property string $id
 * @property string $school_id
 * @property string $role_id
 * @property string $permission
 * @property bool $granted
 */
#[Fillable(['role_id', 'permission', 'granted'])]
#[Classified(DataClass::Config)]
#[UseFactory(SchoolRolePermissionFactory::class)]
class SchoolRolePermission extends Model
{
    /** @use HasFactory<SchoolRolePermissionFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'school_role_permissions';

    /**
     * @return BelongsTo<SchoolRole, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(SchoolRole::class, 'role_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['granted' => 'boolean'];
    }
}
