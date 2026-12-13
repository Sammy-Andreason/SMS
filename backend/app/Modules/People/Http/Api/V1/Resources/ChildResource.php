<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Api\V1\Resources;

use App\Modules\People\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of a parent's children (ChildrenController loads the current enrolment, its class and its open placement).
 *
 * @property Student $resource
 */
final class ChildResource extends JsonResource
{
    /**
     * @return array{id: string, first_name: string, last_name: string, admission_no: string, class: string|null, section: string|null, section_id: string|null}
     */
    public function toArray(Request $request): array
    {
        $student = $this->resource;
        $enrolment = $student->currentEnrolment;
        $section = $enrolment?->currentPlacement?->section;

        return [
            'id' => $student->id,
            'first_name' => $student->first_name,
            'last_name' => $student->last_name,
            'admission_no' => $student->admission_no,
            'class' => $enrolment?->schoolClass?->name,
            'section' => $section?->name,
            'section_id' => $section?->id,
        ];
    }
}
