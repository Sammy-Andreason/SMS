<?php

declare(strict_types=1);

namespace App\Modules\Overview\Http\Api\V1;

use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Tenancy\Models\School;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

/**
 * What waits for the caller's decision, in the app (G1): the approvals inbox's queues, each decided on its web page.
 * Leave requests, decided in the app, join in G3.
 */
#[Group('Principal')]
final class ApprovalsController
{
    /**
     * Approvals.
     *
     * Each approvals queue the caller may decide, of a module that is on, with how many wait in it (never the caller's
     * own) and its web page. `leave_requests` is null for now.
     *
     * @response array{leave_requests: null, queues: list<array{key: string, label: string, count: int, web_url: string}>}
     */
    public function index(School $school, ApprovalQueues $queues): JsonResponse
    {
        $access = AccessContext::require(PermissionRegistry::APPROVALS_VIEW);
        $out = [];

        foreach ($queues->for($access) as $queue) {
            // A queue whose count failed this request is left out (ApprovalQueues reports it).
            $count = $queues->count($access, $queue);
            if ($count !== null) {
                $out[] = ['key' => $queue->key(), 'label' => $queue->label(), 'count' => $count, 'web_url' => route($queue->url(), ['school' => $school])];
            }
        }

        return new JsonResponse(['leave_requests' => null, 'queues' => $out]);
    }
}
