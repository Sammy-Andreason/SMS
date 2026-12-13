<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Modules\Attendance\Database\Factories\MonthFinalisationFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A month whose attendance the school has finalised (table `attendance_month_finalisations`, B7; insert-only, written by
 * FinaliseMonth). A mark event for a day in such a month is held for review (ARCH 6.2); an accepted one may still
 * change it (S56). Never reopened in part 1 (S30).
 *
 * @property string $id
 * @property string $school_id
 * @property Carbon $month the first day of the month
 * @property string $finalised_by_user_id
 * @property Carbon $finalised_at
 */
#[Fillable(['month', 'finalised_by_user_id', 'finalised_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(MonthFinalisationFactory::class)]
class MonthFinalisation extends Model
{
    /** @use HasFactory<MonthFinalisationFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'attendance_month_finalisations';

    /** Whether the current school has finalised $date's month. */
    public static function isFinalised(CarbonImmutable $date): bool
    {
        return self::query()->where('month', $date->startOfMonth()->toDateString())->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['month' => 'date', 'finalised_at' => 'datetime'];
    }
}
