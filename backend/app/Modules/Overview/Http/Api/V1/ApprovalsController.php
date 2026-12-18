<?php

declare(strict_types=1);

namespace App\Modules\Overview\Http\Api\V1;

use App\Modules\Overview\Queries\ApprovalsWaiting;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

/**
 * What waits for the caller's decision, in the app (G1, G3): the staff leave requests, decided in the app
 * (LeaveRequestsController), and the approvals inbox's other queues, each decided on its web page (ApprovalsWaiting).
 */
#[Group('Principal')]
final class ApprovalsController
{
    /**
     * Approvals.
     *
     * How many staff leave requests wait for the caller's decision (decided in the app, never the caller's own), and
     * each other approvals queue the caller may decide, of a module that is on, with how many wait in it (never the
     * caller's own) and its web page. Leave requests are not among `queues`.
     *
     * @response array{leave_requests: array{waiting: int}, queues: list<array{key: string, label: string, count: int, web_url: string}>}
     */
    public function index(School $school, ApprovalsWaiting $waiting): JsonResponse
    {
        $access = AccessContext::require(PermissionRegistry::APPROVALS_VIEW);

        return new JsonResponse([
            'leave_requests' => ['waiting' => $waiting->leaveWaiting($access)],
            'queues' => $waiting->queues($access, $school),
        ]);
    }
}
