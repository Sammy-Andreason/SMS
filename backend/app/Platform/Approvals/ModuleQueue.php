<?php

declare(strict_types=1);

namespace App\Platform\Approvals;

use App\Platform\Approvals\Contracts\ApprovalQueue;

/**
 * An approvals queue as a module declares one (manifest `approvals`): its key ("{module}.<name>"), the permission that
 * decides it and the route of its page, as constants; its label is `approvals.queue.<key>`. A queue writes only
 * count(), which asks the module's own definition of "waiting for me, never mine", and its `MODELS`.
 */
abstract class ModuleQueue implements ApprovalQueue
{
    /** "{module}.<name>". */
    protected const string KEY = '';

    /** The permission that decides what it counts. */
    protected const string PERMISSION = '';

    /** The name of the route of the module's own approvals page. */
    protected const string ROUTE = '';

    public function key(): string
    {
        return static::KEY;
    }

    public function label(): string
    {
        return (string) __('approvals.queue.'.static::KEY);
    }

    public function permission(): string
    {
        return static::PERMISSION;
    }

    public function url(): string
    {
        return static::ROUTE;
    }
}
