<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use App\Platform\Authorization\AccessContext;
use App\Platform\Ui\Contracts\NavCondition;

/** When "Approvals (n)" shows in the nav (plan M5): while the signed-in user has a queue to decide (ApprovalQueues). */
final readonly class InboxShown implements NavCondition
{
    public function __construct(private ApprovalQueues $queues) {}

    public function shows(): bool
    {
        $access = AccessContext::current();

        // Counted first: a queue whose count failed is left out, so a user whose every queue failed sees no entry.
        return $access !== null && $this->queues->items($access) !== [];
    }
}
