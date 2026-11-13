<?php

declare(strict_types=1);

namespace App\Modules\School\Models;

use App\Modules\School\Database\Factories\SubjectFactory;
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
 * A subject a school teaches; archived, never deleted. Saved by SaveSubject.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property string|null $code
 * @property Carbon|null $archived_at
 */
#[Fillable(['name', 'code', 'archived_at'])]
#[Classified(DataClass::Master)]
#[UseFactory(SubjectFactory::class)]
class Subject extends Model
{
    /** @use HasFactory<SubjectFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'subjects';

    /**
     * The subjects that may be chosen: not archived (the picker's and SyncClassSubjects' rule).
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
        return ['archived_at' => 'datetime'];
    }
}
