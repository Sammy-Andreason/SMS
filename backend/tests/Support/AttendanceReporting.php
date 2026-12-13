<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Attendance\Models\MonthlySummary;
use App\Modules\Attendance\Queries\AttendanceReports;
use App\Modules\Attendance\Queries\ReportPeriod;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\Section;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Pest\TestSuite;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The report tests' fixtures (AttendanceReportTest, MonthlySummaryTest, ReportsApiTest, ReportsScreenTest), on top of
 * AttendanceSync::school(): the clock is Wednesday 6 May 2026; April 2026 has 22 school days (Wed 1 to Thu 30, no
 * closure).
 */
final class AttendanceReporting
{
    /**
     * The weekdays of April 2026, as Y-m-d.
     *
     * @return list<string>
     */
    public static function april(): array
    {
        $days = [];
        for ($day = CarbonImmutable::parse('2026-04-01'); $day->month === 4; $day = $day->addDay()) {
            if (! $day->isWeekend()) {
                $days[] = $day->toDateString();
            }
        }

        return $days;
    }

    /**
     * Pushes one morning roll call of $section on each of $days as $by, with the exceptions given per day (a list
     * of [enrolment, status]) and the left-early marks given per day (a list of [enrolment, period]). Returns the
     * morning session ids by day.
     *
     * @param  list<string>  $days
     * @param  array<string, list<array{0: Enrolment, 1: string}>>  $exceptions
     * @param  array<string, list<array{0: Enrolment, 1: int}>>  $leftEarly
     * @return array<string, string>
     */
    public static function rollCalls(School $school, User $by, Section $section, array $days, array $exceptions = [], array $leftEarly = []): array
    {
        $sessions = [];
        $events = [];
        $ids = [];

        foreach ($days as $day) {
            $ids[$day] = $morning = AttendanceSync::id();
            $sessions[] = AttendanceSync::morning($morning, $section, $day);
            foreach ($exceptions[$day] ?? [] as [$enrolment, $status]) {
                $events[] = AttendanceSync::mark(AttendanceSync::id(), $morning, $enrolment, $status, $day.'T02:30:00Z');
            }
            foreach ($leftEarly[$day] ?? [] as [$enrolment, $period]) {
                $sessions[] = AttendanceSync::period($periodId = AttendanceSync::id(), $section, $period, $day);
                $events[] = AttendanceSync::mark(AttendanceSync::id(), $periodId, $enrolment, 'left_early', $day.'T06:00:00Z', $period);
            }
        }

        $response = AttendanceSync::push($school, $by, AttendanceSync::body($sessions, $events))->assertOk();
        foreach (AttendanceSync::events(AttendanceSync::json($response)) as $answer) {
            if (($answer['outcome'] ?? null) !== 'applied') {
                throw new LogicException('A fixture event was not applied: '.json_encode($answer));
            }
        }

        return $ids;
    }

    /** Places $enrolment in $section from $from (its other placement must already end before). */
    public static function moveTo(School $school, Enrolment $enrolment, Section $section, string $from): void
    {
        app(CurrentSchool::class)->run($school, fn () => EnrolmentPlacement::factory()->create([
            'enrolment_id' => $enrolment->id, 'section_id' => $section->id, 'starts_on' => $from,
        ]));
    }

    /** A new student of $section placed from $from to $to, in $school. */
    public static function placed(School $school, Section $section, string $first, ?int $rollNo, string $from, ?string $to = null): Enrolment
    {
        return app(CurrentSchool::class)->run($school, fn (): Enrolment => AttendanceSync::placed($section, $first, $rollNo, $from, $to));
    }

    /** A signed-in student login for $enrolment's student (email $email). */
    public static function studentLogin(School $school, Enrolment $enrolment, string $email): User
    {
        app(CurrentSchool::class)->run($school, fn () => Student::query()->findOrFail($enrolment->student_id)
            ->forceFill(['email' => $email, 'login_enabled' => true])->save());
        $identifier = Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}");

        return app(IdentityBinder::class)->onVerified($identifier);
    }

    /**
     * Every monthly summary row of $school, as plain values, in a stable order.
     *
     * @return list<array{string, string, int, int, int, int}>
     */
    public static function summaries(School $school): array
    {
        return app(CurrentSchool::class)->run($school, fn (): array => array_values(MonthlySummary::query()
            ->orderBy('enrolment_id')->orderBy('month')->get()
            ->map(fn (MonthlySummary $s): array => [$s->enrolment_id, $s->month->format('Y-m'), $s->days_present, $s->days_absent, $s->days_leave, $s->days_left_early])
            ->all()));
    }

    /**
     * $enrolment's summary for $month (Y-m): [present, absent, leave, left early], or null when there is none.
     *
     * @return array{int, int, int, int}|null
     */
    public static function summaryOf(School $school, Enrolment $enrolment, string $month): ?array
    {
        $row = app(CurrentSchool::class)->run($school, fn (): ?MonthlySummary => MonthlySummary::query()
            ->where('enrolment_id', $enrolment->id)->where('month', $month.'-01')->first());

        return $row === null ? null : [$row->days_present, $row->days_absent, $row->days_leave, $row->days_left_early];
    }

    /**
     * $enrolment's report for $period, in $school.
     *
     * @return array<string, mixed>
     */
    public static function student(School $school, Enrolment $enrolment, ReportPeriod $period): array
    {
        return app(CurrentSchool::class)->run($school, fn (): array => app(AttendanceReports::class)->student($enrolment, $period));
    }

    /**
     * $section's report for $period, in $school.
     *
     * @return array{rows: list<array<string, mixed>>, percent_present: float}
     */
    public static function section(School $school, Section $section, ReportPeriod $period): array
    {
        return app(CurrentSchool::class)->run($school, fn (): array => app(AttendanceReports::class)->section($section, $period));
    }

    /**
     * The row of $enrolment in a section report.
     *
     * @param  array{rows: list<array<string, mixed>>, percent_present: float}  $report
     * @return array<string, mixed>
     */
    public static function row(array $report, Enrolment $enrolment): array
    {
        foreach ($report['rows'] as $row) {
            if ($row['enrolment_id'] === $enrolment->id) {
                return $row;
            }
        }

        throw new LogicException('No such row.');
    }

    /**
     * A report's (or row's) counts only.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function counts(array $report): array
    {
        return array_intersect_key($report, array_flip(['school_days', 'present', 'absent', 'leave', 'left_early', 'no_roll_call', 'percent_present']));
    }

    /**
     * GETs an attendance report path (after /attendance/reports/) of $school as $user.
     *
     * @return TestResponse<Response>
     */
    public static function get(School $school, User $user, string $path): TestResponse
    {
        Auth::forgetGuards();
        Sanctum::actingAs($user);
        app(CurrentSchool::class)->clear();
        $test = TestSuite::getInstance()->test;

        if (! $test instanceof TestCase) {
            throw new LogicException('Only inside a running test.');
        }

        return $test->getJson("/api/v1/schools/{$school->id}/attendance/reports/{$path}");
    }
}
