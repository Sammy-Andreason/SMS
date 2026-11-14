<?php

declare(strict_types=1);

namespace App\Platform\Owner\Livewire;

use App\Platform\Owner\Http\EnsurePlatformOwner;

/**
 * For an owner screen: refuses (403) anyone but the signed-in platform owner on every request to the component, its
 * mount and each update alike (Livewire runs boot hooks on both), wherever it is used; and answers the kit's
 * permission check (WithDataTable's may()) for the owner's one ability. The route's `owner` middleware guards the
 * page over HTTP as well.
 */
trait RequiresPlatformOwner
{
    public function bootRequiresPlatformOwner(): void
    {
        abort_unless(EnsurePlatformOwner::isOwner(), 403);
    }

    protected function may(string $permission): bool
    {
        return $permission === EnsurePlatformOwner::ABILITY && EnsurePlatformOwner::isOwner();
    }
}
