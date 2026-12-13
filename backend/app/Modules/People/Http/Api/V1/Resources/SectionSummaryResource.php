<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Api\V1\Resources;

use App\Modules\School\Models\Section;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of a facilitator's sections (MySectionsController loads its class and year and selects `student_count`).
 *
 * @property Section $resource
 */
final class SectionSummaryResource extends JsonResource
{
    /**
     * @return array{id: string, class: string, section: string, academic_year: string, student_count: int}
     */
    public function toArray(Request $request): array
    {
        $section = $this->resource;
        $count = $section->getAttribute('student_count');

        return [
            'id' => $section->id,
            'class' => $section->schoolClass->name ?? '',
            'section' => $section->name,
            'academic_year' => $section->academicYear->name ?? '',
            'student_count' => is_numeric($count) ? (int) $count : 0,
        ];
    }
}
