<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceMarkEvent;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Queries\FinalisedMonths;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Sync\SyncCounterRow;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Pest\TestSuite;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * The sync tests' fixtures (SyncPushTest, SyncReplayTest, DecideHeldEventTest, SyncPullTest). The clock is Wednesday
 * 6 May 2026, 10:00 in Thimphu (04:00 UTC). In the school: the 2026 year, class V with sections A (class facilitator
 * Karma) and B (class facilitator Pema), a principal (Deki), and Choki, Tashi and Zeko placed in A from 1 March.
 */
final class AttendanceSync
{
    /** Now, in UTC: 10:00 in Thimphu. */
    public const string NOW = '2026-05-06 04:00:00';

    public const string TODAY = '2026-05-06';

    /**
     * @return array{school: School, year: AcademicYear, five: SchoolClass, a: Section, b: Section, karma: User, pema: User, deki: User, karmaStaff: Staff, dekiStaff: Staff, choki: Enrolment, tashi: Enrolment, zeko: Enrolment}
     */
    public static function school(): array
    {
        Carbon::setTestNow(self::NOW);
        $school = School::factory()->create();
        $karma = ActsInSchool::userWithRole($school, Role::Facilitator, 'karma@example.com');
        $pema = ActsInSchool::userWithRole($school, Role::Facilitator, 'pema@example.com');
        $deki = ActsInSchool::userWithRole($school, Role::Principal, 'deki@example.com');
        $karmaStaff = ActsInSchool::staffOf($school, 'karma@example.com');
        $pemaStaff = ActsInSchool::staffOf($school, 'pema@example.com');
        $dekiStaff = ActsInSchool::staffOf($school, 'deki@example.com');

        return app(CurrentSchool::class)->run($school, function () use ($school, $karma, $pema, $deki, $karmaStaff, $pemaStaff, $dekiStaff): array {
            $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
            $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
            $a = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A', 'class_facilitator_staff_id' => $karmaStaff->id]);
            $b = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'B', 'class_facilitator_staff_id' => $pemaStaff->id]);

            return [
                'school' => $school, 'year' => $year, 'five' => $five, 'a' => $a, 'b' => $b,
                'karma' => $karma, 'pema' => $pema, 'deki' => $deki, 'karmaStaff' => $karmaStaff, 'dekiStaff' => $dekiStaff,
                'choki' => self::placed($a, 'Choki', 1, '2026-03-01'),
                'tashi' => self::placed($a, 'Tashi', 2, '2026-03-01'),
                'zeko' => self::placed($a, 'Zeko', 3, '2026-03-01'),
            ];
        });
    }

    /** A new student's enrolment in $section's year and class, placed in $section from $from to $to (current school). */
    public static function placed(Section $section, string $first, ?int $rollNo, string $from, ?string $to = null): Enrolment
    {
        $student = Student::factory()->create(['first_name' => $first, 'last_name' => 'Wangmo']);
        $enrolment = Enrolment::factory()->create([
            'student_id' => $student->id, 'academic_year_id' => $section->academic_year_id, 'class_id' => $section->class_id, 'roll_no' => $rollNo,
        ]);
        EnrolmentPlacement::factory()->create(['enrolment_id' => $enrolment->id, 'section_id' => $section->id, 'starts_on' => $from, 'ends_on' => $to]);

        return $enrolment;
    }

    /** A new client id, as a phone makes one. */
    public static function id(): string
    {
        return (string) Str::uuid7();
    }

    /**
     * A push body.
     *
     * @param  list<array<string, mixed>>  $sessions
     * @param  list<array<string, mixed>>  $events
     * @return array<string, mixed>
     */
    public static function body(array $sessions, array $events, string $sentAt = '2026-05-06T04:00:00Z', string $deviceId = '0196a000-0000-7000-8000-000000000001'): array
    {
        return ['device_id' => $deviceId, 'device_sent_at' => $sentAt, 'sessions' => $sessions, 'events' => $events];
    }

    /** @return array<string, mixed> a morning session of $section on $date */
    public static function morning(string $id, Section $section, string $date = self::TODAY): array
    {
        return ['id' => $id, 'section_id' => $section->id, 'date' => $date, 'kind' => 'morning', 'period_no' => null, 'subject_id' => null];
    }

    /** @return array<string, mixed> period $period of $section on $date */
    public static function period(string $id, Section $section, int $period, string $date = self::TODAY): array
    {
        return ['id' => $id, 'section_id' => $section->id, 'date' => $date, 'kind' => 'period', 'period_no' => $period, 'subject_id' => null];
    }

    /** @return array<string, mixed> a mark event */
    public static function mark(string $id, string $sessionId, Enrolment|string $enrolment, string $status, string $recordedAt = '2026-05-06T03:55:00Z', ?int $leftAt = null): array
    {
        return [
            'id' => $id, 'session_id' => $sessionId, 'enrolment_id' => $enrolment instanceof Enrolment ? $enrolment->id : $enrolment,
            'status' => $status, 'left_at_period' => $leftAt, 'recorded_at_device' => $recordedAt,
        ];
    }

    /**
     * POSTs $body to $school's sync as $user.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    public static function push(School $school, User $user, array $body): TestResponse
    {
        Auth::forgetGuards();
        Sanctum::actingAs($user);
        app(CurrentSchool::class)->clear();

        return self::test()->postJson("/api/v1/schools/{$school->id}/attendance/sync", $body);
    }

    /**
     * GETs $school's sync pull as $user, from $cursor (none: the parameter left out).
     *
     * @return TestResponse<Response>
     */
    public static function pull(School $school, User $user, int|string|null $cursor = null): TestResponse
    {
        Auth::forgetGuards();
        Sanctum::actingAs($user);
        app(CurrentSchool::class)->clear();
        $query = $cursor === null ? '' : '?cursor='.urlencode((string) $cursor);

        return self::test()->getJson("/api/v1/schools/{$school->id}/attendance/sync{$query}");
    }

    /**
     * The answer to one event of a push answer, by id.
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    public static function answer(TestResponse $response, string $eventId): array
    {
        foreach (self::events(self::json($response)) as $event) {
            if (($event['id'] ?? null) === $eventId) {
                return $event;
            }
        }

        throw new LogicException("No answer for event [{$eventId}].");
    }

    /**
     * A push answer's body.
     *
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    public static function json(TestResponse $response): array
    {
        $json = $response->json();

        return is_array($json) ? array_filter($json, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    /**
     * The event answers of a push answer's body.
     *
     * @param  array<string, mixed>  $json
     * @return list<array<string, mixed>>
     */
    public static function events(array $json): array
    {
        $out = [];
        foreach (is_array($json['events'] ?? null) ? $json['events'] : [] as $event) {
            if (is_array($event)) {
                $out[] = array_filter($event, is_string(...), ARRAY_FILTER_USE_KEY);
            }
        }

        return $out;
    }

    /**
     * $field of each event answer, by event id.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    public static function byEvent(array $json, string $field): array
    {
        $out = [];
        foreach (self::events($json) as $event) {
            $out[is_string($event['id'] ?? null) ? $event['id'] : ''] = $event[$field] ?? null;
        }

        return $out;
    }

    /**
     * The stored ids of the sessions of a push answer's body, in order.
     *
     * @param  array<string, mixed>  $json
     * @return list<mixed>
     */
    public static function sessionIds(array $json): array
    {
        $out = [];
        foreach (is_array($json['sessions'] ?? null) ? $json['sessions'] : [] as $session) {
            $out[] = is_array($session) ? ($session['id'] ?? null) : null;
        }

        return $out;
    }

    /**
     * Stands in for FinaliseMonth (B7): the months (Y-m) given count as finalised in every school, for the rest of the test.
     *
     * @param  list<string>  $months
     */
    public static function finalised(array $months): void
    {
        app()->instance(FinalisedMonths::class, new class($months) extends FinalisedMonths
        {
            /** @param  list<string>  $months */
            public function __construct(private readonly array $months) {}

            public function contains(CarbonImmutable $date): bool
            {
                return in_array($date->format('Y-m'), $this->months, true);
            }
        });
    }

    /** Sets an attendance setting in $school as its principal $deki. */
    public static function setting(School $school, User $deki, string $key, mixed $value): void
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        ActsInSchool::signedIn($school, $deki);
        app(SaveSetting::class)->handle($key, $value);
        Auth::guard('web')->forgetUser();
        app(CurrentSchool::class)->clear();
    }

    /**
     * Everything the sync writes in $school, as plain rows, to compare two states.
     *
     * @return array<string, mixed>
     */
    public static function state(School $school): array
    {
        return app(CurrentSchool::class)->run($school, fn (): array => [
            'sessions' => AttendanceSession::query()->orderBy('id')->get()->map(fn (AttendanceSession $s): array => $s->only(['id', 'section_id', 'kind', 'period_no', 'roster_count', 'present_count', 'taken_by_staff_id']))->all(),
            'marks' => AttendanceMark::query()->orderBy('id')->get()->map(fn (AttendanceMark $m): array => $m->only(['id', 'session_id', 'enrolment_id', 'status', 'left_at_period', 'winning_event_id', 'change_seq']))->all(),
            'events' => AttendanceMarkEvent::query()->orderBy('id')->get()->map(fn (AttendanceMarkEvent $e): array => [
                ...$e->only(['id', 'status', 'outcome', 'superseded_by_event_id', 'replaced_event_id']),
                'effective_recorded_at' => $e->effective_recorded_at->format('Y-m-d H:i:s.u'),
            ])->all(),
            'counter' => SyncCounterRow::query()->pluck('value', 'stream')->all(),
        ]);
    }

    /** The mark of $enrolment in $sessionId, read in $school. */
    public static function markOf(School $school, string $sessionId, Enrolment $enrolment): ?AttendanceMark
    {
        return app(CurrentSchool::class)->run($school, fn (): ?AttendanceMark => AttendanceMark::query()
            ->where('session_id', $sessionId)->where('enrolment_id', $enrolment->id)->first());
    }

    /** The mark of $enrolment in $sessionId, read in $school; it must exist. */
    public static function markIn(School $school, string $sessionId, Enrolment $enrolment): AttendanceMark
    {
        return self::markOf($school, $sessionId, $enrolment) ?? throw new LogicException('No such mark.');
    }

    /** The stored event $id, read in $school. */
    public static function eventOf(School $school, string $id): ?AttendanceMarkEvent
    {
        return app(CurrentSchool::class)->run($school, fn (): ?AttendanceMarkEvent => AttendanceMarkEvent::query()->find($id));
    }

    private static function test(): TestCase
    {
        $test = TestSuite::getInstance()->test;

        return $test instanceof TestCase ? $test : throw new LogicException('Only inside a running test.');
    }
}
