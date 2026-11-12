<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Layer 1 of tenant isolation. Row-level security is layer 2; the literal
 * `school_id = ?` is kept so the planner sees a constant.
 *
 * @implements Scope<Model>
 */
final class SchoolScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $schoolId = app(CurrentSchool::class)->id();

        if ($schoolId === null) {
            // Fail closed: no school means no rows.
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('school_id'), $schoolId);
    }
}
