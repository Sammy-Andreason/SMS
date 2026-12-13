<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Support;

use App\Modules\Attendance\Contracts\RollCallTakers;
use App\Modules\Attendance\Queries\RollCallTaker;
use App\Modules\School\Models\Section;
use Carbon\CarbonImmutable;

/** RollCallTakers answered by RollCallTaker, so part 2's isAway() edit reaches other modules with no other change. */
final readonly class RollCallTakersFromQuery implements RollCallTakers
{
    public function __construct(private RollCallTaker $taker) {}

    public function takerOf(string $sectionId, CarbonImmutable $date): ?string
    {
        $section = Section::query()->find($sectionId);

        return $section === null ? null : $this->taker->forSection($section, $date);
    }

    public function sectionIdsOf(string $staffId, CarbonImmutable $date): array
    {
        return array_values($this->taker->sectionsFor($staffId, $date)->map(fn (Section $section): string => $section->id)->all());
    }
}
