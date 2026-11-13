<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\School\Contracts\SectionPlacements;
use Illuminate\Database\Eloquent\Builder;

/** People's answer to School's SectionPlacements: placements of enrolments that are not void count. */
final readonly class PlacementsInSections implements SectionPlacements
{
    public function inUse(string $sectionId): bool
    {
        return EnrolmentPlacement::query()
            ->where('section_id', $sectionId)
            ->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->where('status', '!=', EnrolmentStatus::Void))
            ->exists();
    }
}
