<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Api\V1\Resources;

use App\Modules\People\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in student's own record (StudentSelfController loads the current enrolment and its open placement).
 * Not wrapped in `data`.
 *
 * @property Student $resource
 */
final class StudentSelfResource extends JsonResource
{
    /** @var string|null */
    public static $wrap = null;

    /**
     * @return array{id: string, first_name: string, last_name: string, admission_no: string, class: string|null, section: string|null}
     */
    public function toArray(Request $request): array
    {
        $student = $this->resource;
        $enrolment = $student->currentEnrolment;

        return [
            'id' => $student->id,
            'first_name' => $student->first_name,
            'last_name' => $student->last_name,
            'admission_no' => $student->admission_no,
            'class' => $enrolment?->schoolClass?->name,
            'section' => $enrolment?->currentPlacement?->section->name,
        ];
    }
}
