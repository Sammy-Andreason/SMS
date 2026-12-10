<?php

declare(strict_types=1);

namespace App\Platform\Authorization\Models;

use App\Platform\Audit\Auditable;
use App\Platform\Authorization\Role;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Database\Factories\SchoolRoleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A staff role of one school: one of the five built-in roles (built_in set, never changed) or one the school made
 * (built_in null). What it may do is its school_role_permissions rows. Audited.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $description
 * @property Role|null $built_in set only by BuiltInRoles; never fillable
 */
#[Fillable(['name', 'description'])]
#[Classified(DataClass::Config)]
#[UseFactory(SchoolRoleFactory::class)]
class SchoolRole extends Model
{
    /** @use HasFactory<SchoolRoleFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'school_roles';

    /**
     * @return HasMany<SchoolRolePermission, $this>
     */
    public function permissions(): HasMany
    {
        return $this->hasMany(SchoolRolePermission::class, 'role_id');
    }

    public function isBuiltIn(): bool
    {
        return $this->built_in !== null;
    }

    /**
     * The permissions this role holds (granted rows only), sorted.
     *
     * @return list<string>
     */
    public function grantedKeys(): array
    {
        /** @var list<string> $keys */
        $keys = $this->permissions()->where('granted', true)->orderBy('permission')->pluck('permission')->all();

        return $keys;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['built_in' => Role::class];
    }
}
