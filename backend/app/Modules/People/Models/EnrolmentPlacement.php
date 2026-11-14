<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Modules\People\Database\Factories\EnrolmentPlacementFactory;
use App\Modules\School\Models\Section;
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
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A dated stay of an enrolment in one section ([starts_on, ends_on], ends_on null while open). The database keeps
 * one enrolment's placements apart, at most one open, and in a section of the enrolment's year and class.
 *
 * @property string $id
 * @property string $school_id
 * @property string $enrolment_id
 * @property string $section_id
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property-read Enrolment $enrolment
 * @property-read Section $section
 */
#[Fillable(['enrolment_id', 'section_id', 'starts_on', 'ends_on'])]
#[Classified(DataClass::Master)]
#[UseFactory(EnrolmentPlacementFactory::class)]
class EnrolmentPlacement extends Model
{
    /** @use HasFactory<EnrolmentPlacementFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'enrolment_placements';

    /**
     * @return BelongsTo<Enrolment, $this>
     */
    public function enrolment(): BelongsTo
    {
        return $this->belongsTo(Enrolment::class);
    }

    /**
     * @return BelongsTo<Section, $this>
     */
    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    /** Whether the placement covers $day (coveringDate()'s rule, for placements already loaded). */
    public function covers(string|CarbonInterface $day): bool
    {
        $day = $day instanceof CarbonInterface ? $day->toDateString() : $day;

        return $this->starts_on->toDateString() <= $day && ($this->ends_on === null || $this->ends_on->toDateString() >= $day);
    }

    /**
     * The placements covering $day: started on or before it, and not ended before it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function coveringDate(Builder $query, string|CarbonInterface $day): void
    {
        $day = $day instanceof CarbonInterface ? $day->toDateString() : $day;

        $query->where('starts_on', '<=', $day)
            ->where(fn (Builder $placement) => $placement->whereNull('ends_on')->orWhere('ends_on', '>=', $day));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }
}
