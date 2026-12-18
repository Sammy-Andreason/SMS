<?php

declare(strict_types=1);

use App\Modules\People\PeopleServiceProvider;
use App\Modules\People\Support\PeoplePartyLabels;

$manage = [
    'people.staff.view', 'people.staff.manage', 'people.student.view', 'people.student.manage',
    'people.student.import', 'people.enrolment.promote',
];

return [
    'key' => 'people',
    'tier' => 'core',
    'dependsOn' => ['school'],
    'permissions' => [
        'people.staff.view' => 'permission.people.staff.view',
        'people.staff.manage' => 'permission.people.staff.manage',
        'people.student.view' => 'permission.people.student.view',
        'people.student.manage' => 'permission.people.student.manage',
        'people.student.import' => 'permission.people.student.import',
        'people.enrolment.promote' => 'permission.people.enrolment.promote',
        // Owner decision O14: re-admitting a student who left is the school admin's alone (not support's).
        'people.student.readmit' => 'permission.people.student.readmit',
        // Owner decision O21: health and support answers. A class facilitator sees them for the students of their
        // own sections only, a per-student check (Authorization\HealthAccess), not this grant.
        'people.student.health.view' => 'permission.people.student.health.view',
        // Owner decision O21: the questionnaire's partnership part (communication, expectations, feedback).
        'people.student.partnership.view' => 'permission.people.student.partnership.view',
        // Stage 2 part 2 (T36): a staff member's private details (CID, bank account, documents). The school admin's
        // by default; not support's (ruling T91).
        'people.staff.private' => 'permission.people.staff.private',
        // The parent and student apps: their own children, their own record.
        'app.children.view' => 'permission.app.children.view',
        'app.student.self' => 'permission.app.student.self',
    ],
    'roleGrants' => [
        'school_admin' => [...$manage, 'people.student.readmit', 'people.student.health.view', 'people.student.partnership.view', 'people.staff.private'],
        // Support acts for the school admin, except granting support access itself (a Platform permission), and
        // without staff private details (ruling T91: CIDs, bank accounts and CID copies stay the school's own, as O14
        // kept re-admission). Support's permissions come from here at each request, so no stored row changes.
        'support' => $manage,
        'principal' => ['people.staff.view', 'people.student.view', 'people.student.health.view', 'people.student.partnership.view'],
        'facilitator' => ['people.student.view'],
        // The accountant finds a student and their fees from the student page (ruling, fees C4 review); the
        // questionnaire's health and partnership parts stay behind their own permissions.
        'accountant' => ['people.student.view'],
        'parent' => ['app.children.view'],
        'student' => ['app.student.self'],
    ],
    'nav' => [
        ['group' => 'school', 'route' => 'people.students', 'labelKey' => 'people.nav.students', 'icon' => 'student', 'permission' => 'people.student.view'],
        ['group' => 'school', 'route' => 'people.staff', 'labelKey' => 'people.nav.staff', 'icon' => 'users', 'permission' => 'people.staff.view'],
        ['group' => 'school', 'route' => 'people.guardians.no_email', 'labelKey' => 'people.nav.guardians_no_email', 'icon' => 'users', 'permission' => 'people.student.manage'],
        ['group' => 'school', 'route' => 'people.promotion', 'labelKey' => 'people.nav.promotion', 'icon' => 'promotion', 'permission' => 'people.enrolment.promote'],
    ],
    // The ledger's names for the students its control accounts carry (Platform\Ui\PartyLabels).
    'partyLabels' => [PeoplePartyLabels::class],
    // The Roles screen (Authorization\RoleRules): the built-in school admin always keeps the staff list and the staff
    // form, so the school can never lock itself out of giving roles (plan P6).
    'roleRules' => [
        'adminKeeps' => ['people.staff.view', 'people.staff.manage'],
    ],
    'notifications' => [
        // To the principals, once per staff member, kind and end date, within 30 days of it (P5).
        'people.staff_contract_ending' => ['channels' => ['inbox', 'push']],
        'people.staff_probation_ending' => ['channels' => ['inbox', 'push']],
    ],
    'provider' => PeopleServiceProvider::class,
];
