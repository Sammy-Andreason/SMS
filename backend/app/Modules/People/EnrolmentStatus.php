<?php

declare(strict_types=1);

namespace App\Modules\People;

/** A student's enrolment for one year: still in it, left during it, or finished it (promoted or graduated). */
enum EnrolmentStatus: string
{
    case Active = 'active';
    case Left = 'left';
    case Completed = 'completed';
}
