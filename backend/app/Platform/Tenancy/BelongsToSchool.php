<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @phpstan-require-extends Model
 */
trait BelongsToSchool
{
    use HasUuids;

    public static function bootBelongsToSchool(): void
    {
        static::addGlobalScope(new SchoolScope);

        static::creating(function (Model $model): void {
            $current = $model->getAttribute('school_id');

            if (is_string($current) && $current !== '') {
                return;
            }

            $schoolId = app(CurrentSchool::class)->id()
                ?? throw MissingSchoolContext::make('creating '.$model::class);

            $model->setAttribute('school_id', $schoolId);
        });
    }

    /**
     * @return BelongsTo<School, $this>
     */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
