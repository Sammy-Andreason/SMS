<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Authorization\AccessContext;

/**
 * For a Livewire screen: refuses (403) unless the request's access in this school grants a permission. The route's
 * `can:` already guards every page load and update over HTTP; this guards the component itself (mount and each
 * write), so it holds wherever the component is used.
 */
trait RequiresPermission
{
    protected function requirePermission(string $permission): void
    {
        abort_unless($this->may($permission), 403);
    }

    protected function may(string $permission): bool
    {
        return AccessContext::current()?->can($permission) === true;
    }
}
