<?php

declare(strict_types=1);

namespace App\Platform\Support\Actions;

use App\Platform\Support\Models\SupportGrant;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;

/**
 * A school admin ends a support grant now. The owner's next request in the school, a Livewire update included, is
 * refused (SchoolAccess reads the grant on every request). A grant that has already ended is left as it is. Needs
 * platform.support.manage, as GrantSupport does.
 */
final readonly class RevokeSupport
{
    public function __construct(private CurrentSchool $current) {}

    public function handle(SupportGrant $grant): void
    {
        $this->current->require();
        GrantSupport::authorize();

        DB::transaction(function () use ($grant): void {
            $stored = SupportGrant::query()->whereKey($grant->id)->lockForUpdate()->firstOrFail();

            if ($stored->isActive()) {
                $stored->revoked_at = now();
                $stored->save();
            }
        });

        $grant->refresh();
    }
}
