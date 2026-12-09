<?php

declare(strict_types=1);

use App\Modules\School\SchoolServiceProvider;

$manage = ['school.year.manage', 'school.class.manage', 'school.subject.manage', 'school.structure.view'];

return [
    'key' => 'school',
    'tier' => 'core',
    'dependsOn' => [],
    'permissions' => [
        'school.year.manage' => 'permission.school.year.manage',
        'school.class.manage' => 'permission.school.class.manage',
        'school.subject.manage' => 'permission.school.subject.manage',
        'school.structure.view' => 'permission.school.structure.view',
        // Owner decision O11: reopening a closed year is the school admin's alone (not support's).
        'school.year.reopen' => 'permission.school.year.reopen',
        // Owner decision O18: changing or voiding a closed year's sections is the school admin's alone too.
        'school.section.edit_closed' => 'permission.school.section.edit_closed',
        // The facilitator app's own sections (Stage 1: the app reads, the school web manages).
        'app.sections.view' => 'permission.app.sections.view',
    ],
    'roleGrants' => [
        'school_admin' => [...$manage, 'school.year.reopen', 'school.section.edit_closed'],
        // Support acts for the school admin, except granting support access itself (a Platform permission).
        'support' => $manage,
        'principal' => ['school.structure.view'],
        'accountant' => ['school.structure.view'],
        'facilitator' => ['school.structure.view', 'app.sections.view'],
        'librarian' => ['school.structure.view'],
    ],
    'nav' => [
        ['group' => 'school', 'route' => 'school.setup.years', 'labelKey' => 'school.nav.setup', 'icon' => 'settings', 'permission' => 'school.structure.view', 'active' => 'school.setup.*'],
    ],
    'provider' => SchoolServiceProvider::class,
];
