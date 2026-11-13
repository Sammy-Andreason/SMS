<?php

declare(strict_types=1);

namespace App\Modules\People;

/**
 * What happens to a leaver's enrolment in a year that has not started yet (owner decision O13): it is closed as
 * left, or voided as if it had never been made. SaveStudent's `upcoming_enrolment` key.
 */
enum UpcomingEnrolmentChoice: string
{
    case Close = 'close';
    case Void = 'void';
}
