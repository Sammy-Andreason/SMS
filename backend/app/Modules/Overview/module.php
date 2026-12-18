<?php

declare(strict_types=1);

use App\Modules\Overview\OverviewPermission as P;
use App\Modules\Overview\OverviewServiceProvider;

// Overview (Stage 2 part 3): the principal's app, today's roll calls and staff and what waits for a decision. A
// feature module with no switch, so always on and never on the school admin's module switch (P37). It reads School,
// People, Attendance and Leave only through their contracts and models (P38); Leave is an always-on feature module
// (Part 2 T48), so the dependency is unconditional (P42). Its permissions and notification type are registered up
// front (task F1).
return [
    'key' => 'overview',
    'tier' => 'feature',
    'dependsOn' => ['school', 'people', 'attendance', 'leave'],
    'permissions' => [
        P::TODAY_VIEW => 'permission.'.P::TODAY_VIEW,
        P::ROLL_CALL_REMIND => 'permission.'.P::ROLL_CALL_REMIND,
    ],
    'roleGrants' => [
        'principal' => [P::TODAY_VIEW, P::ROLL_CALL_REMIND],
    ],
    'nav' => [],
    'notifications' => [
        // To a section's roll-call taker, from the principal.
        'overview.roll_call_reminder' => ['channels' => ['inbox', 'push']],
    ],
    'provider' => OverviewServiceProvider::class,
];
