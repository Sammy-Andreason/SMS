<?php

declare(strict_types=1);

namespace App\Modules\Attendance;

/**
 * Why a pushed mark event was refused (ARCH 6.3): the answer carries the code and nothing is stored, so the phone may
 * send the event again once the reason is gone. Module-internal; the app reads the code from the sync answer.
 */
enum RejectionCode: string
{
    /** The event names a session neither in its batch nor stored here, or one its batch could not make. */
    case UnknownSession = 'unknown_session';

    /** Morning: the caller does not take this section's roll call that day and may not take any; period: the caller may not take period attendance. */
    case NotYourSection = 'not_your_section';

    /** A period while the school has period attendance switched off. */
    case PeriodAttendanceOff = 'period_attendance_off';

    /** The student is not placed in the session's section on its date. */
    case EnrolmentNotInSection = 'enrolment_not_in_section';

    /** The session's date is not a school day, or not one of its section's academic year (M7). */
    case NotASchoolDay = 'not_a_school_day';

    /** The session's date is after today. */
    case FutureDate = 'future_date';

    /** A status the session's kind does not take, or a left-early period that is not the session's (S44). */
    case StatusNotAllowed = 'status_not_allowed';

    /** A session the push would make in a month the school has finalised: none is made there (S260). */
    case MonthFinalised = 'month_finalised';
}
