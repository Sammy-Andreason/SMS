<?php

declare(strict_types=1);

namespace App\Platform\Owner\Actions;

use App\Platform\Audit\AuditWriter;
use App\Platform\Http\FieldError;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;

/**
 * The platform owner sets a school's monthly SMS cap (fees design A8, D31), or clears it with null, which returns the
 * school to the default rate per active student (ruling R3). Audited in platform_audit_events as
 * `owner.school.sms_cap_set`; setting the cap it already has writes nothing.
 */
final readonly class SetSmsCap
{
    /** The largest cap the owner may set: well past any school's need, and inside an int column. */
    public const int MAX = 10_000_000;

    public function __construct(private AuditWriter $audit) {}

    public function handle(School $school, ?int $cap): void
    {
        EnsurePlatformOwner::authorize();

        if ($cap !== null && ($cap < 0 || $cap > self::MAX)) {
            throw new FieldError('cap', 'owner.sms_cap.invalid');
        }

        DB::transaction(function () use ($school, $cap): void {
            $stored = School::query()->whereKey($school->id)->lockForUpdate()->firstOrFail();
            $before = $stored->sms_monthly_cap;

            if ($before !== $cap) {
                $stored->sms_monthly_cap = $cap;
                $stored->save();

                $this->audit->recordPlatform(
                    'owner.school.sms_cap_set',
                    $stored->id,
                    before: ['sms_monthly_cap' => $before],
                    after: ['sms_monthly_cap' => $cap],
                );
            }

            $school->setRawAttributes($stored->getAttributes(), sync: true);
        });
    }
}
