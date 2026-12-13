<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Http\Api\V1\Resources;

use App\Modules\Attendance\Sync\PulledSection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A section of a sync pull with today's roster. `prefill` is the status the app fills in first for a student: `leave`
 * when an accepted child leave covers today, else null.
 *
 * @property PulledSection $resource
 */
final class RosterSection extends JsonResource
{
    /**
     * @return array{id: string, label: string, takes_roll_call: bool, roster: list<array{enrolment_id: string, student_id: string, name: string, roll_no: int|null, prefill: 'leave'|null}>}
     */
    public function toArray(Request $request): array
    {
        $pulled = $this->resource;

        $roster = [];
        foreach ($pulled->roster as $enrolment) {
            $roster[] = [
                'enrolment_id' => $enrolment->id,
                'student_id' => $enrolment->student_id,
                'name' => $enrolment->student->fullName(),
                'roll_no' => $enrolment->roll_no,
                'prefill' => $pulled->prefills[$enrolment->id] ?? null,
            ];
        }

        return [
            'id' => $pulled->section->id,
            'label' => $pulled->section->label(),
            /** @var bool Whether the caller takes this section's morning roll call today (else: its periods only). */
            'takes_roll_call' => $pulled->takesRollCall,
            /** @var list<array{enrolment_id: string, student_id: string, name: string, roll_no: int|null, prefill: 'leave'|null}> */
            'roster' => $roster,
        ];
    }
}
