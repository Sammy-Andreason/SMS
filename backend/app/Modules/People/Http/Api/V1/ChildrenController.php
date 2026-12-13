<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Api\V1;

use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Http\Api\V1\Resources\ChildResource;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\CursorPage;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A parent's children in the school, for the parent app. */
#[Group('People')]
final class ChildrenController
{
    /**
     * My children here.
     *
     * The students of this school the user is a guardian of by a current link, still at the school (status active),
     * who are enrolled in the current year and have not left it. `class` and `section` are null while the student is not placed. Ordered by id; a page
     * of `limit` (default 50, at most 100) with `meta.next_cursor` for the next.
     *
     * @response array{data: list<array{id: string, first_name: string, last_name: string, admission_no: string, class: string|null, section: string|null, section_id: string|null}>, meta: array{next_cursor: string|null}}
     */
    #[QueryParameter('limit', 'How many to return: 50 unless given, at most 100.', type: 'int')]
    #[QueryParameter('cursor', 'The `meta.next_cursor` of the page before; none for the first page.', type: 'string')]
    public function index(Request $request): JsonResponse
    {
        $access = AccessContext::require('app.children.view');

        $query = Student::query()
            ->whereIn('students.id', GuardianStudent::query()->current()->whereIn('guardian_id', $access->guardianIds)->select('student_id'))
            ->where('students.status', StudentStatus::Active)
            ->whereHas('currentEnrolment', fn (Builder $enrolment) => $enrolment->where('status', EnrolmentStatus::Active))
            ->with(['currentEnrolment.schoolClass', 'currentEnrolment.currentPlacement.section']);

        return CursorPage::respond($query, $request, ChildResource::class);
    }
}
