<?php

declare(strict_types=1);

namespace App\Platform\Http;

/**
 * Every machine-readable `code` an API problem may carry. The app branches on these, never on text, so a
 * code never changes meaning once shipped. Each code is also the translation key of its `detail`.
 */
final class ProblemCodes
{
    public const string AUTH_INVALID_CODE = 'auth.invalid_code';

    public const string AUTH_TOO_MANY_REQUESTS = 'auth.too_many_requests';

    public const string AUTH_UNAUTHENTICATED = 'auth.unauthenticated';

    public const string APP_UPGRADE_REQUIRED = 'app.upgrade_required';

    public const string SCHOOL_FORBIDDEN = 'school.forbidden';

    public const string RESOURCE_NOT_FOUND = 'resource.not_found';

    public const string RESOURCE_ID_CONFLICT = 'resource.id_conflict';

    public const string VALIDATION_FAILED = 'validation.failed';

    public const string REQUEST_METHOD_NOT_ALLOWED = 'request.method_not_allowed';

    /** A state-changing POST without a usable Idempotency-Key header (1 to 100 visible ASCII characters). */
    public const string REQUEST_IDEMPOTENCY_KEY_MISSING = 'request.idempotency_key_missing';

    /** The Idempotency-Key was already used by this user in this school for a different request. */
    public const string REQUEST_IDEMPOTENCY_KEY_REUSED = 'request.idempotency_key_reused';

    /** A period attendance sent while the school has period attendance switched off. */
    public const string ATTENDANCE_PERIOD_ATTENDANCE_OFF = 'attendance.period_attendance_off';

    /** A held attendance event that was already accepted or rejected. */
    public const string ATTENDANCE_HELD_EVENT_DECIDED = 'attendance.held_event_decided';

    /** A child's leave asked from a day already gone. */
    public const string CHILD_LEAVE_START_IN_PAST = 'child_leave.start_in_past';

    /** A child's leave asked too far ahead. */
    public const string CHILD_LEAVE_TOO_FAR_AHEAD = 'child_leave.too_far_ahead';

    /** A child's leave whose dates hold no school day. */
    public const string CHILD_LEAVE_NO_SCHOOL_DAY = 'child_leave.no_school_day';

    /** A child's leave overlapping one already asked and not declined. */
    public const string CHILD_LEAVE_OVERLAPS = 'child_leave.overlaps';

    /** A child's leave for a reason that needs a note, sent without one. */
    public const string CHILD_LEAVE_NOTE_REQUIRED = 'child_leave.note_required';

    /** An answer to a child's leave that was already answered or taken back. */
    public const string CHILD_LEAVE_NOT_WAITING = 'child_leave.not_waiting';

    /** An answer to a child's leave from someone who is not its roll-call taker. */
    public const string CHILD_LEAVE_NOT_YOURS_TO_ANSWER = 'child_leave.not_yours_to_answer';

    /** A discipline note dated on a day it may not carry. */
    public const string DISCIPLINE_DAY_NOT_ALLOWED = 'discipline.day_not_allowed';

    /** A discipline note the family has already acknowledged. */
    public const string DISCIPLINE_ALREADY_ACKNOWLEDGED = 'discipline.already_acknowledged';

    /** A discipline note that was withdrawn. */
    public const string DISCIPLINE_WITHDRAWN = 'discipline.withdrawn';

    /** A discipline note the caller did not write. */
    public const string DISCIPLINE_NOT_YOURS = 'discipline.not_yours';

    /** A staff action (check-in, leave) by a caller with no staff record in this school. */
    public const string LEAVE_NOT_STAFF = 'leave.not_staff';

    /** A leave type that is unknown or archived. */
    public const string LEAVE_TYPE_UNAVAILABLE = 'leave.type_unavailable';

    /** Leave whose last day is before its first. */
    public const string LEAVE_REQUEST_DATES_REVERSED = 'leave.request.dates_reversed';

    /** Leave whose dates hold no school day. */
    public const string LEAVE_REQUEST_NO_SCHOOL_DAY = 'leave.request.no_school_day';

    /** Leave starting in a leave year already gone, or more than one leave year ahead. */
    public const string LEAVE_REQUEST_OUTSIDE_LEAVE_YEAR = 'leave.request.outside_leave_year';

    /**
     * Leave in a leave year not yet opened for the staff member and the type. Its text is `:detail` alone (ruling
     * T139): thrown only through AskLeave::yearNotOpen, which always fills it.
     */
    public const string LEAVE_REQUEST_YEAR_NOT_OPEN = 'leave.request.year_not_open';

    /** Leave spanning more than 366 days. */
    public const string LEAVE_REQUEST_TOO_LONG = 'leave.request.too_long';

    /** A half day over more than one day, or on a day that is not a school day. */
    public const string LEAVE_REQUEST_HALF_DAY_SINGLE_DAY = 'leave.request.half_day_single_day';

    /** Leave overlapping one of the staff member's waiting or approved requests. */
    public const string LEAVE_REQUEST_OVERLAPS = 'leave.request.overlaps';

    /** Leave of more days than the staff member has left of that type. */
    public const string LEAVE_REQUEST_OVER_BALANCE = 'leave.request.over_balance';

    /** Leave that nobody but the staff member asking could approve (owner decision D29). */
    public const string LEAVE_REQUEST_NO_APPROVER = 'leave.request.no_approver';

    /** A cancel or decision on leave that is no longer waiting. */
    public const string LEAVE_REQUEST_NOT_WAITING = 'leave.request.not_waiting';

    /** A decision on leave by someone who may not decide it (their own, or without the permission). */
    public const string LEAVE_REQUEST_NOT_YOURS_TO_DECIDE = 'leave.request.not_yours_to_decide';

    /** A check-in or office mark on a day that is not a school day. */
    public const string STAFF_ATTENDANCE_NOT_A_SCHOOL_DAY = 'staff_attendance.not_a_school_day';

    /** A check-in on a day the office has already marked. */
    public const string STAFF_ATTENDANCE_ALREADY_MARKED = 'staff_attendance.already_marked';

    /** A journal number already on a payment or on another family's waiting claim (409; extra first_used_on only). */
    public const string FEES_DUPLICATE_JOURNAL_NUMBER = 'fees.duplicate_journal_number';

    /** A receipt that also covers a child the caller is not linked to (409). */
    public const string FEES_RECEIPT_SHARED = 'fees.receipt_shared';

    /** A receipt whose payment was voided (409). */
    public const string FEES_RECEIPT_VOIDED = 'fees.receipt_voided';

    /** A receipt whose PDF is not made yet (503). */
    public const string FEES_RECEIPT_NOT_READY = 'fees.receipt_not_ready';

    /** The principal's today asked for a day that is not a school day (409). */
    public const string OVERVIEW_NOT_A_SCHOOL_DAY = 'overview.not_a_school_day';

    /** A roll-call reminder when every section's roll call is taken, or none has a taker to remind (409). */
    public const string OVERVIEW_NOTHING_TO_REMIND = 'overview.nothing_to_remind';

    /** Any other 4xx the platform does not name more precisely. */
    public const string REQUEST_REJECTED = 'request.rejected';

    /** Any 5xx; the detail is generic and never carries the exception. */
    public const string SERVER_ERROR = 'server.error';

    public const array ALL = [
        self::AUTH_INVALID_CODE,
        self::AUTH_TOO_MANY_REQUESTS,
        self::AUTH_UNAUTHENTICATED,
        self::APP_UPGRADE_REQUIRED,
        self::SCHOOL_FORBIDDEN,
        self::RESOURCE_NOT_FOUND,
        self::RESOURCE_ID_CONFLICT,
        self::VALIDATION_FAILED,
        self::REQUEST_METHOD_NOT_ALLOWED,
        self::REQUEST_IDEMPOTENCY_KEY_MISSING,
        self::REQUEST_IDEMPOTENCY_KEY_REUSED,
        self::ATTENDANCE_PERIOD_ATTENDANCE_OFF,
        self::ATTENDANCE_HELD_EVENT_DECIDED,
        self::CHILD_LEAVE_START_IN_PAST,
        self::CHILD_LEAVE_TOO_FAR_AHEAD,
        self::CHILD_LEAVE_NO_SCHOOL_DAY,
        self::CHILD_LEAVE_OVERLAPS,
        self::CHILD_LEAVE_NOTE_REQUIRED,
        self::CHILD_LEAVE_NOT_WAITING,
        self::CHILD_LEAVE_NOT_YOURS_TO_ANSWER,
        self::DISCIPLINE_DAY_NOT_ALLOWED,
        self::DISCIPLINE_ALREADY_ACKNOWLEDGED,
        self::DISCIPLINE_WITHDRAWN,
        self::DISCIPLINE_NOT_YOURS,
        self::LEAVE_NOT_STAFF,
        self::LEAVE_TYPE_UNAVAILABLE,
        self::LEAVE_REQUEST_DATES_REVERSED,
        self::LEAVE_REQUEST_NO_SCHOOL_DAY,
        self::LEAVE_REQUEST_OUTSIDE_LEAVE_YEAR,
        self::LEAVE_REQUEST_YEAR_NOT_OPEN,
        self::LEAVE_REQUEST_TOO_LONG,
        self::LEAVE_REQUEST_HALF_DAY_SINGLE_DAY,
        self::LEAVE_REQUEST_OVERLAPS,
        self::LEAVE_REQUEST_OVER_BALANCE,
        self::LEAVE_REQUEST_NO_APPROVER,
        self::LEAVE_REQUEST_NOT_WAITING,
        self::LEAVE_REQUEST_NOT_YOURS_TO_DECIDE,
        self::STAFF_ATTENDANCE_NOT_A_SCHOOL_DAY,
        self::STAFF_ATTENDANCE_ALREADY_MARKED,
        self::FEES_DUPLICATE_JOURNAL_NUMBER,
        self::FEES_RECEIPT_SHARED,
        self::FEES_RECEIPT_VOIDED,
        self::FEES_RECEIPT_NOT_READY,
        self::OVERVIEW_NOT_A_SCHOOL_DAY,
        self::OVERVIEW_NOTHING_TO_REMIND,
        self::REQUEST_REJECTED,
        self::SERVER_ERROR,
    ];
}
