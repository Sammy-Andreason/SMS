<?php

declare(strict_types=1);

use App\Modules\Discipline\DisciplinePermission as P;
use App\Modules\Discipline\DisciplineServiceProvider;

// Discipline (Stage 2 part 1): notes about a student recorded in the facilitator app, read by the family, which
// acknowledges them. A feature module with no switch, so always on and never on the school admin's module switch
// (S19, S46). Its permissions and notification types are registered up front (plan task A3).
return [
    'key' => 'discipline',
    'tier' => 'feature',
    'dependsOn' => ['school', 'people'],
    'permissions' => [
        P::NOTE_CREATE => 'permission.'.P::NOTE_CREATE,
        P::NOTE_VIEW_ALL => 'permission.'.P::NOTE_VIEW_ALL,
        P::NOTE_VIEW_CHILD => 'permission.'.P::NOTE_VIEW_CHILD,
        P::NOTE_VIEW_SELF => 'permission.'.P::NOTE_VIEW_SELF,
    ],
    'roleGrants' => [
        'facilitator' => [P::NOTE_CREATE],
        'principal' => [P::NOTE_CREATE, P::NOTE_VIEW_ALL],
        'parent' => [P::NOTE_VIEW_CHILD],
        'student' => [P::NOTE_VIEW_SELF],
    ],
    'nav' => [],
    'notifications' => [
        // To the guardians, the student with a login, and the class facilitator when not the author.
        'discipline.note_added' => ['channels' => ['inbox', 'push', 'email']],
        // To the principals, never the author.
        'discipline.serious_note' => ['channels' => ['inbox', 'push', 'email']],
        // To the author.
        'discipline.note_acknowledged' => ['channels' => ['inbox', 'push']],
        // To the guardians and the student with a login.
        'discipline.note_withdrawn' => ['channels' => ['inbox', 'push', 'email']],
    ],
    'provider' => DisciplineServiceProvider::class,
];
