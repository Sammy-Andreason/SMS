<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Sync;

use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\Section;
use Illuminate\Database\Eloquent\Collection;

/**
 * One section of a sync pull: whether the caller takes its morning roll call today, and today's roster.
 */
final readonly class PulledSection
{
    /**
     * @param  Collection<int, Enrolment>  $roster  today's, in roll-call order (Rosters::forSection)
     * @param  array<string, 'leave'>  $prefills  enrolment id => the status the app fills in first (B5: an accepted
     *                                            child leave covering today); none until then
     */
    public function __construct(
        public Section $section,
        public bool $takesRollCall,
        public Collection $roster,
        public array $prefills = [],
    ) {}
}
