<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Ui\Contracts\HomeCard;

/**
 * The approvals inbox on the school's home (plan M5, M16; design 6.2): each queue the viewer may decide with how many
 * wait in it and a link to the module's own page, as /approvals lists them (ApprovalQueues), for the access it is given. The Platform's own card,
 * shown before the modules' (Ui\HomeCards); none while the viewer has no queue.
 */
final readonly class InboxHomeCard implements HomeCard
{
    public function __construct(private ApprovalQueues $queues) {}

    public function title(): string
    {
        return (string) __('approvals.home.title');
    }

    public function permission(): string
    {
        return PermissionRegistry::APPROVALS_VIEW;
    }

    public function items(AccessContext $access): array
    {
        return $this->queues->items($access);
    }
}
