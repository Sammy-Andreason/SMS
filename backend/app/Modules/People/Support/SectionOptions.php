<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * A year's sections a student can be placed in from the year-end screens (Enrol in a year, Re-admit): those that are
 * not void, of every class (or of $classId only), labelled "V · A", in the classes' order. Unlike
 * Section::placeableIn(), an archived class's sections are kept: what the Action takes is what is offered.
 */
final class SectionOptions
{
    /** @return array<string, string> section id => "V · A"; none when $yearId is not an id */
    public static function of(string $yearId, ?string $classId = null): array
    {
        if (! Str::isUuid($yearId)) {
            return [];
        }

        return Section::query()->where('academic_year_id', $yearId)->where('status', SectionStatus::Active)
            ->when($classId !== null, fn (Builder $query) => $query->where('class_id', $classId))
            ->with('schoolClass')->inClassOrder()->get()
            ->mapWithKeys(fn (Section $section): array => [$section->id => $section->label()])
            ->all();
    }
}
