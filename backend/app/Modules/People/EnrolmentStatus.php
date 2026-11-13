<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * A student's enrolment for one year: still in it, left during it, finished it (promoted or graduated), or made by
 * mistake (void, owner decision O12: the row stays, but counts for nothing: not the current enrolment, not one of
 * the year's, not promoted).
 */
enum EnrolmentStatus: string
{
    case Active = 'active';
    case Left = 'left';
    case Completed = 'completed';
    case Void = 'void';
}
