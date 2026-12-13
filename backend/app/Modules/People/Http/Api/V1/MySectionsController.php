<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Api\V1;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Http\Api\V1\Resources\SectionSummaryResource;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\CursorPage;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A facilitator's own sections, for the staff app. It says nothing about roll call: People is core and does not
 * read Attendance; the app learns which sections it takes roll call for from the sync pull (S48).
 */
#[Group('People')]
final class MySectionsController
{
    /**
     * My sections.
     *
     * The current year's sections, not void, whose class facilitator is the user, with the number of students
     * placed in each now. Ordered by id, paged as every list is.
     *
     * @response array{data: list<array{id: string, class: string, section: string, academic_year: string, student_count: int}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(Request $request): JsonResponse
    {
        $access = AccessContext::require('app.sections.view');

        // The students placed now: an open placement of an enrolment that has not ended.
        $placed = EnrolmentPlacement::query()
            ->selectRaw('count(*)')
            ->whereColumn('enrolment_placements.section_id', 'sections.id')
            ->whereNull('enrolment_placements.ends_on')
            ->whereHas('enrolment', fn (Builder $enrolment) => $enrolment->where('status', EnrolmentStatus::Active));

        $query = Section::query()
            ->select('sections.*')
            ->selectSub($placed, 'student_count')
            // A user with no staff record here has none (where(column, null) would match every unassigned section).
            ->whereIn('class_facilitator_staff_id', $access->staffId === null ? [] : [$access->staffId])
            ->where('status', SectionStatus::Active)
            ->whereHas('academicYear', fn (Builder $year) => $year->where('status', AcademicYearStatus::Current))
            ->with(['schoolClass', 'academicYear']);

        return CursorPage::respond($query, $request, SectionSummaryResource::class);
    }
}
