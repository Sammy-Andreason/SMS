<?php

declare(strict_types=1);

use App\Modules\Attendance\MarkStatus;
use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Sync\ApplyMark;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Identity\Models\User;
use App\Platform\Sync\SyncCounter;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Tests\Support\AttendanceSync as S;

// ApplyMark's own refusals (B2-m11): the push and the decision never reach them, so they are called here directly.

/**
 * Today's morning roll call of section A, pushed with Tashi absent: [school fixture, session id, Tashi's event id].
 *
 * @return array{0: array{school: School, year: AcademicYear, five: SchoolClass, a: Section, b: Section, karma: User, pema: User, deki: User, karmaStaff: Staff, dekiStaff: Staff, choki: Enrolment, tashi: Enrolment, zeko: Enrolment}, 1: string, 2: string}
 */
function applyMarkDay(): array
{
    $f = S::school();
    [$session, $absent] = [S::id(), S::id()];
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark($absent, $session, $f['tashi'], 'absent')]))->assertOk();

    return [$f, $session, $absent];
}

/** Runs $work in $school, in a transaction holding the attendance counter, as every caller of ApplyMark does. */
function underCounter(School $school, Closure $work): mixed
{
    return inSchool($school, fn () => DB::transaction(function () use ($work): mixed {
        app(SyncCounter::class)->lock(ApplyMark::STREAM);

        return $work(app(ApplyMark::class));
    }));
}

it('refuses to run outside a transaction', function (): void {
    [$f, $session, $absent] = applyMarkDay();

    inSchool($f['school'], function () use ($f, $session, $absent): void {
        $mark = AttendanceMark::query()->where('session_id', $session)->where('enrolment_id', $f['tashi']->id)->firstOrFail();
        $event = AttendanceMarkEvent::query()->findOrFail($absent);

        // The test's own wrapping transaction is the baseline: at its level the caller holds no transaction of its own.
        expect(fn () => app(ApplyMark::class)->handle($mark, $event))->toThrow(LogicException::class, 'ApplyMark::handle()');
    });
});

it('refuses defaults that are saved, of another session, or carry an event', function (): void {
    [$f, $session, $absent] = applyMarkDay();

    underCounter($f['school'], function (ApplyMark $apply) use ($session, $absent, $f): void {
        $model = AttendanceSession::query()->findOrFail($session);
        $saved = AttendanceMark::query()->where('session_id', $session)->firstOrFail();
        $other = new AttendanceMark(['session_id' => S::id(), 'enrolment_id' => $f['tashi']->id, 'status' => MarkStatus::Present]);
        $withEvent = new AttendanceMark(['session_id' => $session, 'enrolment_id' => $f['tashi']->id, 'status' => MarkStatus::Present, 'winning_event_id' => $absent]);

        foreach ([$saved, $other, $withEvent] as $mark) {
            expect(fn () => $apply->defaults($model, [$mark]))->toThrow(LogicException::class, 'takes only new marks of the session');
        }
    });
});

it('refuses an event of another student or session, and a mark changed since it was read', function (): void {
    [$f, $session, $absent] = applyMarkDay();

    underCounter($f['school'], function (ApplyMark $apply) use ($session, $absent, $f): void {
        $event = AttendanceMarkEvent::query()->findOrFail($absent);
        $choki = AttendanceMark::query()->where('session_id', $session)->where('enrolment_id', $f['choki']->id)->firstOrFail();
        expect(fn () => $apply->handle($choki, $event))->toThrow(LogicException::class, 'own session and student');

        $tashi = AttendanceMark::query()->where('session_id', $session)->where('enrolment_id', $f['tashi']->id)->firstOrFail();
        $tashi->change_seq = 1;
        expect(fn () => $apply->handle($tashi, $event))->toThrow(LogicException::class, 'has changed since it was read');
    });
});

it('needs a transaction for a batch', function (): void {
    [$f] = applyMarkDay();

    $outside = function () use ($f): void {
        inSchool($f['school'], fn () => app(ApplyMark::class)->batch(fn () => null));
    };

    expect($outside)->toThrow(LogicException::class, 'ApplyMark::batch()');
});

it('needs a transaction for defaults and for a mark', function (): void {
    [$f, $session, $absent] = applyMarkDay();

    $outside = fn (Closure $call) => fn () => inSchool($f['school'], fn () => $call(app(ApplyMark::class), AttendanceSession::query()->findOrFail($session), AttendanceMarkEvent::query()->findOrFail($absent)));

    expect($outside(fn (ApplyMark $apply, AttendanceSession $model) => $apply->defaults($model, [])))->toThrow(LogicException::class, 'ApplyMark::defaults()')
        ->and($outside(fn (ApplyMark $apply, AttendanceSession $model, AttendanceMarkEvent $event) => $apply->handle(new AttendanceMark, $event)))->toThrow(LogicException::class, 'ApplyMark::handle()');
});

it('recounts a batch once at its end, a batch inside it joining it', function (): void {
    [$f, $session] = applyMarkDay();

    $counts = underCounter($f['school'], function (ApplyMark $apply) use ($session, $f): array {
        $seen = [];
        $apply->batch(function () use ($apply, $session, $f, &$seen): void {
            foreach ([$f['choki'], $f['zeko']] as $enrolment) {
                $apply->batch(function () use ($apply, $session, $enrolment): void {
                    $event = AttendanceMarkEvent::factory()->create(['session_id' => $session, 'enrolment_id' => $enrolment->id, 'status' => MarkStatus::Absent]);
                    $apply->handle(AttendanceMark::query()->where('session_id', $session)->where('enrolment_id', $enrolment->id)->firstOrFail(), $event);
                });
                // Not yet recounted: Tashi's absence only.
                $seen[] = AttendanceSession::query()->findOrFail($session)->present_count;
            }
        });

        return [...$seen, AttendanceSession::query()->findOrFail($session)->present_count];
    });

    expect($counts)->toBe([2, 2, 0])
        ->and(inSchool($f['school'], fn (): int => AuditEvent::query()->where('action', 'attendance.session.updated')->where('subject_id', $session)->count()))->toBe(2);
});

it('never counts a period below none present', function (): void {
    $f = S::school();
    $third = S::id();
    S::push($f['school'], $f['karma'], S::body([S::period($third, $f['a'], 3)], []))->assertOk();
    // A fourth student placed by a back-dated placement after the period was made: its roster stays three (S242).
    $late = inSchool($f['school'], fn () => S::placed($f['a'], 'Pelden', 4, '2026-05-01'));

    S::push($f['school'], $f['karma'], S::body([], array_map(
        fn ($enrolment): array => S::mark(S::id(), $third, $enrolment, 'absent'),
        [$f['choki'], $f['tashi'], $f['zeko'], $late],
    )))->assertOk();

    expect(inSchool($f['school'], fn (): array => AttendanceSession::query()->findOrFail($third)->only(['roster_count', 'present_count'])))
        ->toBe(['roster_count' => 3, 'present_count' => 0]);
});
