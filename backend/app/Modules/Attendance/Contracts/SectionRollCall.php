<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Contracts;

use Carbon\CarbonImmutable;

/**
 * One section's morning roll call of a day (RollCallStatus::forDay): its taker that day (null when nobody can take
 * it), whether it was taken, when (the session's completed time, else its creation) and by whom.
 */
final readonly class SectionRollCall
{
    public function __construct(
        public string $sectionId,
        public ?string $takerStaffId,
        public bool $taken,
        public ?CarbonImmutable $takenAt,
        public ?string $takenByStaffId,
    ) {}
}
