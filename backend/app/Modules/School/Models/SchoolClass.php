<?php

declare(strict_types=1);

namespace App\Modules\School\Models;

use App\Modules\School\Database\Factories\SchoolClassFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A permanent class of a school (ELC, PP, I to XII); it is archived, never deleted. Saved by SaveClass.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property int $position display order
 * @property Carbon|null $archived_at
 */
#[Fillable(['name', 'position', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(SchoolClassFactory::class)]
class SchoolClass extends Model
{
    /** @use HasFactory<SchoolClassFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'classes';

    /**
     * The classes that may be chosen: not archived (the pickers' and SaveSection's rule).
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
        return ['position' => 'integer', 'archived_at' => 'datetime'];
    }
}
