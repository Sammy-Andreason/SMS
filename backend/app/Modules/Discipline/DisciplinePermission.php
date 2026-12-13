<?php

declare(strict_types=1);

namespace App\Modules\Discipline;

/** The Discipline permissions (module.php registers them and their default grants, plan S43). */
final class DisciplinePermission
{
    /** Recording a discipline note about a student. */
    public const string NOTE_CREATE = 'discipline.note.create';

    /** Every student's discipline notes. */
    public const string NOTE_VIEW_ALL = 'discipline.note.view_all';

    /** A parent's view of their own children's notes (never offered on a staff role). */
    public const string NOTE_VIEW_CHILD = 'discipline.note.view_child';

    /** A student's view of their own notes (never offered on a staff role). */
    public const string NOTE_VIEW_SELF = 'discipline.note.view_self';
}
