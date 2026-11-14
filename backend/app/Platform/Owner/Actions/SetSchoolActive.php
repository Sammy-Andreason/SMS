<?php

declare(strict_types=1);

namespace App\Platform\Owner\Actions;

use App\Platform\Audit\AuditWriter;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;

/**
 * The platform owner deactivates or reactivates a school. An inactive school opens to nobody (SchoolAccess), its
 * contacts are sent no login code, and its data stays as it is. Audited in platform_audit_events as
 * `owner.school.deactivated` or `owner.school.activated`; setting the flag it already has writes nothing.
 */
final readonly class SetSchoolActive
{
    public function __construct(private AuditWriter $audit) {}

    public function handle(School $school, bool $active): void
    {
        EnsurePlatformOwner::authorize();

        DB::transaction(function () use ($school, $active): void {
            $stored = School::query()->whereKey($school->id)->lockForUpdate()->firstOrFail();

            if ($stored->is_active !== $active) {
                $stored->is_active = $active;
                $stored->save();

                $this->audit->recordPlatform(
                    $active ? 'owner.school.activated' : 'owner.school.deactivated',
                    $stored->id,
                    before: ['is_active' => ! $active],
                    after: ['is_active' => $active],
                );
            }

            // The caller's copy as stored, without reading it again.
            $school->setRawAttributes($stored->getAttributes(), sync: true);
        });
    }
}
