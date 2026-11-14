<?php

declare(strict_types=1);

namespace App\Platform\Ui\Forms;

use App\Platform\Authorization\AccessContext;
use App\Platform\Tenancy\CurrentSchool;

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

    /** The signed-in user's own staff record in this school, if they have one (for "this is your own record"). */
    protected function ownStaffId(): ?string
    {
        return AccessContext::current()?->staffId;
    }

    /**
     * The URL of $route in the current school, or null when the user lacks $permission (an Add button's link).
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function addUrlFor(string $permission, string $route, array $parameters = []): ?string
    {
        return $this->may($permission) ? route($route, ['school' => app(CurrentSchool::class)->require(), ...$parameters]) : null;
    }
}
