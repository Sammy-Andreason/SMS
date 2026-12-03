<?php

declare(strict_types=1);

namespace App\Modules\School\Models;

use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Database\Factories\AcademicYearFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One academic year of a school. Saved by SaveAcademicYear; MakeYearCurrent is the only way its status moves.
 *
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property AcademicYearStatus $status
 */
#[Fillable(['name', 'starts_on', 'ends_on', 'status'])]
#[Classified(DataClass::Master)]
#[UseFactory(AcademicYearFactory::class)]
class AcademicYear extends Model
{
    /** @use HasFactory<AcademicYearFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'academic_years';

    /**
     * The years that take new sections: every year but a closed one (the pickers' and SaveSection's rule).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('status', '<>', AcademicYearStatus::Closed);
    }

    /** The school's current year, if it has one (at most one: a partial unique index). */
    public static function current(): ?self
    {
        return self::query()->where('status', AcademicYearStatus::Current)->first();
    }

    /**
     * The year a screen shows for $id: that year if it is one of the school's (scoped query; anything not a uuid is
     * ignored), else the current year, else the latest.
     */
    public static function resolve(?string $id): ?self
    {
        return ($id !== null && Str::isUuid($id) ? self::query()->whereKey($id)->first() : null)
            ?? self::current()
            ?? self::query()->orderByDesc('starts_on')->first();
    }

    /** @return array<string, string> year id => "2026 · Current", latest first, for a screen's year picker */
    public static function pickerOptions(): array
    {
        $options = [];
        foreach (self::query()->orderByDesc('starts_on')->get() as $year) {
            $options[$year->id] = $year->optionLabel();
        }

        return $options;
    }

    /** "2026 · Current": the year as a picker shows it. */
    public function optionLabel(): string
    {
        return $this->name.' · '.__('school.setup.years.status.'.$this->status->value);
    }

    /** Whether $day (a date, or `Y-m-d`) falls within the year, its first and last day included. */
    public function contains(CarbonInterface|string $day): bool
    {
        $day = $day instanceof CarbonInterface ? $day->toDateString() : $day;

        return $day >= $this->starts_on->toDateString() && $day <= $this->ends_on->toDateString();
    }

    /** $day (`Y-m-d`) kept within the year: its first day when earlier, its last when later. */
    public function clamp(string $day): string
    {
        return min(max($day, $this->starts_on->toDateString()), $this->ends_on->toDateString());
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'status' => AcademicYearStatus::class,
        ];
    }
}
