<?php

declare(strict_types=1);

namespace App\Platform\Ui;

use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;

/**
 * The menu's "Approvals (n)" (plan M5): the Shell words it on a page load, and a kit table sends it again once a row
 * action went through (browser re-check, minor 2), so a decision lowers the count with no reload. The menu entry
 * listens for EVENT on the window.
 */
final readonly class ApprovalsCount
{
    public const string EVENT = 'ui-approvals-count';

    public function __construct(private ApprovalQueues $queues) {}

    public function label(AccessContext $access): string
    {
        return (string) __('ui.nav.approvals', ['count' => $this->queues->total($access)]);
    }

    /** The label counted afresh, or null for one who holds no approvals.view (no such entry in their menu). */
    public function afresh(?AccessContext $access): ?string
    {
        if (! $access instanceof AccessContext || ! $access->can(PermissionRegistry::APPROVALS_VIEW)) {
            return null;
        }
        $this->queues->forget();

        return $this->label($access);
    }
}
