<?php

declare(strict_types=1);

use App\Modules\Attendance\EventOutcome;
use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AbsenceAlert;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\ReviewDecision;
use App\Modules\Attendance\SessionKind;
use App\Platform\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A raw session row like $session's, with $changes (a second writer's insert).
 *
 * @param  array<string, mixed>  $changes
 */
function insertSessionLike(AttendanceSession $session, array $changes): void
{
    $row = DB::table('attendance_sessions')->where('id', $session->id)->first();
    $values = (array) $row;
    DB::table('attendance_sessions')->insert([...$values, 'id' => (string) Str::uuid7(), ...$changes]);
}

it('refuses a second morning session for one section and day', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $morning = AttendanceSession::factory()->create();

        // Nulls not distinct (N9): the two null period numbers are one key.
        expectViolation(fn () => insertSessionLike($morning, []), 'attendance_sessions_natural_key');

        // A period session of the same day, and a morning of the next day, are other keys.
        insertSessionLike($morning, ['kind' => SessionKind::Period->value, 'period_no' => 1]);
        insertSessionLike($morning, ['attendance_date' => '2026-05-05']);
        expectViolation(fn () => insertSessionLike($morning, ['kind' => SessionKind::Period->value, 'period_no' => 1]), 'attendance_sessions_natural_key');

        expect(AttendanceSession::query()->count())->toBe(3);
    });
});

it('refuses a period number on a morning session and none on a period session', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $morning = AttendanceSession::factory()->create();

        expectViolation(fn () => insertSessionLike($morning, ['period_no' => 2]), 'attendance_sessions_period_no_kind_check');
        expectViolation(fn () => insertSessionLike($morning, ['kind' => SessionKind::Period->value]), 'attendance_sessions_period_no_kind_check');
        expectViolation(fn () => insertSessionLike($morning, ['kind' => SessionKind::Period->value, 'period_no' => 13]), 'attendance_sessions_period_no_range_check');
        expectViolation(fn () => insertSessionLike($morning, ['kind' => SessionKind::Period->value, 'period_no' => 0]), 'attendance_sessions_period_no_range_check');

        insertSessionLike($morning, ['kind' => SessionKind::Period->value, 'period_no' => 12]);
        expect(AttendanceSession::query()->where('kind', SessionKind::Period)->count())->toBe(1);
    });
});

it('lets the app role change only a mark\'s state columns, and delete nothing', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $mark = AttendanceMark::factory()->create();
        $other = AttendanceSession::factory()->create(['attendance_date' => '2026-05-05']);
        $event = (string) Str::uuid7();

        $mark->fill(['status' => MarkStatus::LeftEarly, 'left_at_period' => 3, 'winning_event_id' => $event, 'change_seq' => 9])->save();
        expect($mark->fresh()?->status)->toBe(MarkStatus::LeftEarly);

        $table = fn () => DB::table('attendance_marks')->where('id', $mark->id);
        expectViolation(fn () => $table()->update(['session_id' => $other->id]), 'attendance_marks_freeze');
        expectViolation(fn () => $table()->update(['created_at' => now()->subDay()]), 'attendance_marks_freeze');

        // One mark per student and session.
        expectViolation(fn () => DB::table('attendance_marks')->insert([
            ...(array) $table()->first(), 'id' => (string) Str::uuid7(),
        ]), 'attendance_marks_session_enrolment_unique');

        expect(fn () => DB::transaction(fn () => $table()->delete()))->toThrow(QueryException::class, 'permission denied');
    });
});

it('lets the app role set an event\'s review columns once and change nothing else', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $event = AttendanceMarkEvent::factory()->create(['outcome' => EventOutcome::HeldForReview]);
        $reviewer = User::factory()->create();
        $table = fn () => DB::table('attendance_mark_events')->where('id', $event->id);

        expectViolation(fn () => $table()->update(['outcome' => EventOutcome::Applied->value]), 'attendance_mark_events_freeze');
        expectViolation(fn () => $table()->update(['status' => MarkStatus::Present->value]), 'attendance_mark_events_freeze');
        expectViolation(fn () => $table()->update(['superseded_by_event_id' => (string) Str::uuid7()]), 'attendance_mark_events_freeze');

        $event->fill(['review_decision' => ReviewDecision::Accepted, 'reviewed_by_user_id' => $reviewer->id, 'reviewed_at' => now()])->save();
        expect($event->fresh()?->review_decision)->toBe(ReviewDecision::Accepted);

        expectViolation(fn () => $table()->update(['review_decision' => ReviewDecision::Declined->value]), 'attendance_mark_events_freeze');
        expectViolation(fn () => $table()->update(['reviewed_at' => now()->addMinute()]), 'attendance_mark_events_freeze');
        expect(fn () => DB::transaction(fn () => $table()->delete()))->toThrow(QueryException::class, 'permission denied');

        // An absence alert: one open (uncorrected) per student and day, and only its correction is set (once). Once
        // corrected, a new absence that day opens a new alert (S188).
        $alert = AbsenceAlert::factory()->create();
        $alerts = fn () => DB::table('attendance_absence_alerts')->where('id', $alert->id);
        expectViolation(fn () => DB::table('attendance_absence_alerts')->insert([...(array) $alerts()->first(), 'id' => (string) Str::uuid7()]), 'attendance_absence_alerts_open_unique');
        $alert->fill(['corrected_at' => now()])->save();
        $again = AbsenceAlert::factory()->create(['enrolment_id' => $alert->enrolment_id, 'attendance_date' => '2026-05-04']);
        expect($again->exists)->toBeTrue();
        expectViolation(fn () => $alerts()->update(['corrected_at' => now()->addHour()]), 'attendance_absence_alerts_freeze');
        expectViolation(fn () => $alerts()->update(['attendance_date' => '2026-05-05']), 'attendance_absence_alerts_freeze');
        expect(fn () => DB::transaction(fn () => $alerts()->delete()))->toThrow(QueryException::class, 'permission denied');
    });
});

it('labels every case of the attendance enums', function (): void {
    $labels = [
        'attendance.mark_status' => MarkStatus::cases(),
        'attendance.session_kind' => SessionKind::cases(),
        'attendance.event_outcome' => EventOutcome::cases(),
        'attendance.review_decision' => ReviewDecision::cases(),
    ];

    foreach ($labels as $prefix => $cases) {
        foreach ($cases as $case) {
            $key = "{$prefix}.{$case->value}";
            expect(__($key))->not->toBe($key, "{$key} has no label");
        }
    }
});
