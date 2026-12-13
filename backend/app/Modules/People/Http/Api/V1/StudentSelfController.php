<?php

declare(strict_types=1);

namespace App\Modules\People\Http\Api\V1;

use App\Modules\People\Http\Api\V1\Resources\StudentSelfResource;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\AccessContext;
use App\Platform\Http\Problem;
use App\Platform\Http\ProblemCodes;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A student's own record, for the student app. */
#[Group('People')]
final class StudentSelfController
{
    /**
     * My own record.
     *
     * The signed-in student's name, admission number, and class and section this year (null when not enrolled or
     * not placed).
     *
     * @response array{id: string, first_name: string, last_name: string, admission_no: string, class: string|null, section: string|null}
     *
     * @throws Problem 404 resource.not_found
     */
    public function show(Request $request): JsonResponse
    {
        $access = AccessContext::require('app.student.self');

        $student = $access->studentId === null ? null : Student::query()
            ->with(['currentEnrolment.schoolClass', 'currentEnrolment.currentPlacement.section'])
            ->find($access->studentId);

        if ($student === null) {
            throw new Problem(404, ProblemCodes::RESOURCE_NOT_FOUND);
        }

        return (new StudentSelfResource($student))->response($request);
    }
}
