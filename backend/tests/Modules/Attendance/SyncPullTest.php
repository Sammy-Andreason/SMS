<?php

declare(strict_types=1);

use App\Modules\Attendance\Models\AttendanceMark;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\SessionKind;
use App\Modules\Attendance\Sync\ApplyMark;
use App\Modules\Attendance\Sync\ConflictRule;
use App\Modules\Attendance\Sync\SyncPull;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Staff;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\SchoolClosure;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Identity\Models\User;
use App\Platform\Sync\SyncCounter;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceSync as S;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/**
 * Karma takes section A's roll call today (6 May 2026) and records Tashi absent: three default marks (changes 1 to 3),
 * then the absence (change 4, Tashi's mark).
 *
 * @param  array{school: School, karma: User, a: Section, tashi: Enrolment}  $f
 */
function pullFixtureMorning(array $f): string
{
    $session = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($session, $f['a'])], [S::mark(S::id(), $session, $f['tashi'], 'absent')]))->assertOk();

    return $session;
}

/**
 * $field of each row of a pull answer's $list.
 *
 * @param  array<string, mixed>  $json
 * @return list<mixed>
 */
function pulled(array $json, string $list, string $field): array
{
    $out = [];
    foreach (is_array($json[$list] ?? null) ? $json[$list] : [] as $row) {
        $out[] = is_array($row) ? ($row[$field] ?? null) : null;
    }

    return $out;
}

/**
 * A pull answer as the app reads it.
 *
 * @return array<string, mixed>
 */
function pullAnswer(JsonResource $answer): array
{
    $json = json_decode((string) $answer->response()->getContent(), true);

    return is_array($json) ? array_filter($json, is_string(...), ARRAY_FILTER_USE_KEY) : [];
}

/**
 * The pull answer of $user in $school from $cursor, which must be 200.
 *
 * @return array<string, mixed>
 */
function pullJson(School $school, User $user, int|string|null $cursor = null): array
{
    return S::json(S::pull($school, $user, $cursor)->assertOk());
}

it('returns the facilitator\'s roll-call sections with today\'s roster and every recent mark from cursor 0', function (): void {
    $f = S::school();
    $session = pullFixtureMorning($f);

    $json = pullJson($f['school'], $f['karma'], 0);

    $student = fn (Enrolment $enrolment, string $first): array => [
        'enrolment_id' => $enrolment->id,
        'student_id' => $enrolment->student_id,
        'name' => $first.' Wangmo',
        'roll_no' => $enrolment->roll_no,
        'prefill' => null,
    ];
    expect($json)->toBe([
        // Tashi's absence was the fourth change.
        'cursor' => '4',
        'today' => S::TODAY,
        'period_attendance' => true,
        // Seven school days back from Wednesday 6 May: Monday 27 April (the push's review window, S160).
        'review_window_from' => '2026-04-27',
        'sections' => [
            ['id' => $f['a']->id, 'label' => 'V · A', 'takes_roll_call' => true, 'roster' => [$student($f['choki'], 'Choki'), $student($f['tashi'], 'Tashi'), $student($f['zeko'], 'Zeko')]],
            // Period attendance is on and Karma takes periods: every other current section, for periods only (S27).
            ['id' => $f['b']->id, 'label' => 'V · B', 'takes_roll_call' => false, 'roster' => []],
        ],
        'sessions' => [
            ['id' => $session, 'section_id' => $f['a']->id, 'date' => S::TODAY, 'kind' => 'morning', 'period_no' => null, 'subject_id' => null],
        ],
        'marks' => [
            ['session_id' => $session, 'enrolment_id' => $f['choki']->id, 'status' => 'present', 'left_at_period' => null, 'change_seq' => 1],
            ['session_id' => $session, 'enrolment_id' => $f['zeko']->id, 'status' => 'present', 'left_at_period' => null, 'change_seq' => 3],
            ['session_id' => $session, 'enrolment_id' => $f['tashi']->id, 'status' => 'absent', 'left_at_period' => null, 'change_seq' => 4],
        ],
    ]);

    // No cursor is cursor 0.
    expect(pullJson($f['school'], $f['karma']))->toBe($json);
});

it('returns only marks changed after the cursor, and the new cursor', function (): void {
    $f = S::school();
    $session = pullFixtureMorning($f);

    // Zeko's default mark is change 3: a cursor of 3 has seen it.
    $after3 = pullJson($f['school'], $f['karma'], 3);
    expect(pulled($after3, 'marks', 'enrolment_id'))->toBe([$f['tashi']->id])
        ->and($after3['cursor'])->toBe('4')
        // Sessions come whole on every pull: a period session has no change number of its own.
        ->and(pulled($after3, 'sessions', 'id'))->toBe([$session]);

    // Nothing after 4: no marks, and the cursor given back.
    $after4 = pullJson($f['school'], $f['karma'], 4);
    expect($after4['marks'])->toBe([])
        ->and($after4['cursor'])->toBe('4')
        ->and(pulled($after4, 'sessions', 'id'))->toBe([$session]);

    // A cursor past every change (another school's numbers, say) is given back as it came.
    expect(pullJson($f['school'], $f['karma'], 90)['cursor'])->toBe('90');

    // A new change: only it, and its number.
    $later = S::id();
    S::push($f['school'], $f['karma'], S::body([], [S::mark($later, $session, $f['zeko'], 'absent')]))->assertOk();
    $after = pullJson($f['school'], $f['karma'], 4);
    expect($after['marks'])->toBe([
        ['session_id' => $session, 'enrolment_id' => $f['zeko']->id, 'status' => 'absent', 'left_at_period' => null, 'change_seq' => 5],
    ])->and($after['cursor'])->toBe('5');
});

it('adds every current section for period attendance, and none when it is off', function (): void {
    $f = S::school();
    $pema = $f['pema'];
    $mine = pullFixtureMorning($f);
    // Pema's roll call of B, and a period of A taken by Pema.
    $theirs = S::id();
    $period = S::id();
    $bob = inSchool($f['school'], fn () => S::placed($f['b'], 'Bumpa', 1, '2026-03-01'));
    S::push($f['school'], $pema, S::body([S::morning($theirs, $f['b']), S::period($period, $f['a'], 2)], [
        S::mark(S::id(), $period, $f['zeko'], 'absent'),
    ]))->assertOk();

    $karma = pullJson($f['school'], $f['karma'], 0);
    expect(pulled($karma, 'sections', 'id'))->toBe([$f['a']->id, $f['b']->id])
        ->and(pulled($karma, 'sections', 'takes_roll_call'))->toBe([true, false])
        ->and(pulled($karma, 'sessions', 'id'))->toEqualCanonicalizing([$mine, $theirs, $period])
        ->and(pulled($karma, 'marks', 'enrolment_id'))->toContain($bob->id);

    $theirsJson = pullJson($f['school'], $pema, 0);
    expect(pulled($theirsJson, 'sections', 'id'))->toBe([$f['a']->id, $f['b']->id])
        ->and(pulled($theirsJson, 'sections', 'takes_roll_call'))->toBe([false, true]);

    S::setting($f['school'], $f['deki'], 'attendance.period_attendance', false);

    $off = pullJson($f['school'], $f['karma'], 0);
    expect($off['period_attendance'])->toBeFalse()
        ->and(pulled($off, 'sections', 'id'))->toBe([$f['a']->id])
        // Section A's sessions only, its period included: the marks of the sections pulled, whoever took them.
        ->and(pulled($off, 'sessions', 'id'))->toEqualCanonicalizing([$mine, $period])
        ->and(pulled($off, 'marks', 'enrolment_id'))->not->toContain($bob->id);
});

it('never returns another school\'s or an old year\'s sections', function (): void {
    $f = S::school();
    pullFixtureMorning($f);

    // Karma's own school: last year's section of hers, and a void one.
    inSchool($f['school'], function () use ($f): void {
        $old = AcademicYear::factory()->closed()->create(['name' => '2025', 'starts_on' => '2025-03-01', 'ends_on' => '2025-12-15']);
        $section = Section::factory()->create(['academic_year_id' => $old->id, 'class_id' => $f['five']->id, 'name' => 'A', 'class_facilitator_staff_id' => $f['karmaStaff']->id]);
        S::placed($section, 'Old', 1, '2025-03-01');
        Section::factory()->create(['academic_year_id' => $f['year']->id, 'class_id' => $f['five']->id, 'name' => 'C', 'status' => SectionStatus::Void, 'class_facilitator_staff_id' => $f['karmaStaff']->id]);
    });
    // Another school where the same person is a facilitator, with a roll call taken today.
    $other = S::school();
    $otherSession = pullFixtureMorning($other);

    $json = pullJson($f['school'], $f['karma'], 0);
    expect(pulled($json, 'sections', 'id'))->toBe([$f['a']->id, $f['b']->id])
        ->and(pulled($json, 'sessions', 'id'))->not->toContain($otherSession)
        ->and(pulled($json, 'marks', 'session_id'))->not->toContain($otherSession);

    $there = pullJson($other['school'], $other['karma'], 0);
    expect(pulled($there, 'sections', 'id'))->toBe([$other['a']->id, $other['b']->id])
        ->and(pulled($there, 'sessions', 'id'))->toBe([$otherSession]);
});

it('builds the roster from today\'s placements', function (): void {
    $f = S::school();
    // Yesterday's roll call of A, with Sonam (who moves to B today) and Dawa (who leaves after yesterday).
    [$sonam, $dawa, $nima] = inSchool($f['school'], fn (): array => [
        S::placed($f['a'], 'Sonam', 4, '2026-03-01', '2026-05-05'),
        S::placed($f['a'], 'Dawa', 5, '2026-03-01', '2026-05-05'),
        // Joins A tomorrow.
        S::placed($f['a'], 'Nima', 6, '2026-05-07'),
    ]);
    inSchool($f['school'], function () use ($f, $sonam): void {
        EnrolmentPlacement::factory()->create(['enrolment_id' => $sonam->id, 'section_id' => $f['b']->id, 'starts_on' => '2026-05-06']);
    });
    $yesterday = S::id();
    $sonamAbsent = S::id();
    S::push($f['school'], $f['karma'], S::body([S::morning($yesterday, $f['a'], '2026-05-05')], [
        S::mark($sonamAbsent, $yesterday, $sonam, 'absent', '2026-05-05T03:55:00Z'),
    ]))->assertOk();

    $json = pullJson($f['school'], $f['karma'], 0);
    $sections = is_array($json['sections'] ?? null) ? array_values($json['sections']) : [];
    $rosterOf = fn (int $i): array => array_column(is_array($sections[$i] ?? null) && is_array($sections[$i]['roster'] ?? null) ? $sections[$i]['roster'] : [], 'enrolment_id');

    expect($rosterOf(0))->toBe([$f['choki']->id, $f['tashi']->id, $f['zeko']->id])
        ->and($rosterOf(1))->toBe([$sonam->id])
        // Yesterday's marks still come, Sonam's and Dawa's included, though neither is on A's roster today.
        ->and(pulled($json, 'marks', 'enrolment_id'))->toContain($sonam->id, $dawa->id)
        ->and(pulled($json, 'marks', 'enrolment_id'))->not->toContain($nima->id);
});

it('starts the window at the earliest day a push to an existing session is not held', function (string $now, ?array $closure, string $from, string $dayBefore): void {
    $f = S::school();
    Carbon::setTestNow($now);
    if ($closure !== null) {
        inSchool($f['school'], fn () => SchoolClosure::factory()->create(['name' => 'Break', 'first_day' => $closure[0], 'last_day' => $closure[1]]));
    }
    [$inside, $outside] = inSchool($f['school'], fn (): array => [
        AttendanceSession::factory()->create(['section_id' => $f['a']->id, 'attendance_date' => $from, 'taken_by_staff_id' => $f['karmaStaff']->id]),
        AttendanceSession::factory()->create(['section_id' => $f['a']->id, 'attendance_date' => $dayBefore, 'taken_by_staff_id' => $f['karmaStaff']->id]),
    ]);

    $json = pullJson($f['school'], $f['karma'], 0);

    expect($json['review_window_from'])->toBe($from)
        ->and(pulled($json, 'sessions', 'id'))->toBe([$inside->id])
        ->and(pulled($json, 'sessions', 'id'))->not->toContain($outside->id);

    // The same line the push holds at (ConflictRule::mustHold on an existing session, S160).
    inSchool($f['school'], function () use ($from, $dayBefore): void {
        $calendar = app(SchoolCalendar::class);
        $today = app(SchoolClock::class)->today();
        expect(ConflictRule::mustHold($calendar->schoolDaysAgo(CarbonImmutable::parse($from), $today), 7, false))->toBeFalse()
            ->and(ConflictRule::mustHold($calendar->schoolDaysAgo(CarbonImmutable::parse($dayBefore), $today), 7, false))->toBeTrue();
    });
})->with([
    'a school day' => ['2026-05-06 04:00:00', null, '2026-04-27', '2026-04-24'],
    // Saturday 9 May counts no school day of its own.
    'a Saturday' => ['2026-05-09 04:00:00', null, '2026-04-29', '2026-04-28'],
    // A break on 4 and 5 May reaches two school days further back.
    'a break inside the window' => ['2026-05-06 04:00:00', ['2026-05-04', '2026-05-05'], '2026-04-23', '2026-04-22'],
]);

it('answers 422 validation.failed for a cursor that is not a whole change number', function (string $cursor): void {
    $f = S::school();

    S::pull($f['school'], $f['karma'], $cursor)
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation.failed');
})->with([
    'negative' => ['-1'],
    'a word' => ['abc'],
    'a fraction' => ['1.5'],
    'a time' => ['2026-05-06T04:00:00Z'],
    'leading zero' => ['07'],
    'signed' => ['+4'],
    'empty' => [''],
    'past a bigint' => ['9999999999999999999'],
]);

it('is not to be resumed from a push\'s cursor, which can be past another phone\'s change (S155)', function (): void {
    $f = S::school();
    $pema = $f['pema'];
    $session = pullFixtureMorning($f);
    $pulled = pullJson($f['school'], $f['karma'], 0)['cursor'];

    // Pema takes period 2 of A and marks Choki absent (change 5); then Karma pushes her own change (6).
    $period = S::id();
    S::push($f['school'], $pema, S::body([S::period($period, $f['a'], 2)], [S::mark(S::id(), $period, $f['choki'], 'absent')]))->assertOk();
    $pushed = S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['zeko'], 'absent')]))->assertOk()->json('cursor');

    expect($pushed)->toBe('6');
    // From the pull's own cursor: Pema's change arrives, and Karma's.
    $right = pullJson($f['school'], $f['karma'], is_string($pulled) ? $pulled : '');
    expect(pulled($right, 'marks', 'change_seq'))->toBe([5, 6])
        ->and($right['cursor'])->toBe('6');
    // From the push's: Pema's change would be lost.
    expect(pullJson($f['school'], $f['karma'], is_string($pushed) ? $pushed : '')['marks'])->toBe([]);
});

it('sends a section new to the caller only its marks after the cursor: the app pulls again from 0', function (): void {
    $f = S::school();
    $session = pullFixtureMorning($f);
    S::setting($f['school'], $f['deki'], 'attendance.period_attendance', false);
    $before = pullJson($f['school'], $f['karma'], 0);
    expect(pulled($before, 'sections', 'id'))->toBe([$f['a']->id]);

    // Pema's roll call of B, while Karma does not have B.
    $bob = inSchool($f['school'], fn () => S::placed($f['b'], 'Bumpa', 1, '2026-03-01'));
    $pema = $f['pema'];
    S::push($f['school'], $pema, S::body([S::morning(S::id(), $f['b'])], []))->assertOk();
    // Karma's own later change moves her cursor past Bumpa's default mark (change 5).
    S::push($f['school'], $f['karma'], S::body([], [S::mark(S::id(), $session, $f['zeko'], 'absent')]))->assertOk();
    $cursor = pullJson($f['school'], $f['karma'], is_string($before['cursor']) ? $before['cursor'] : '')['cursor'];
    expect($cursor)->toBe('6');

    S::setting($f['school'], $f['deki'], 'attendance.period_attendance', true);
    $grown = pullJson($f['school'], $f['karma'], is_string($cursor) ? $cursor : '');
    // B is new in `sections`, but its marks were changed before the cursor.
    expect(pulled($grown, 'sections', 'id'))->toBe([$f['a']->id, $f['b']->id])
        ->and(pulled($grown, 'marks', 'enrolment_id'))->not->toContain($bob->id);
    expect(pulled(pullJson($f['school'], $f['karma'], 0), 'marks', 'enrolment_id'))->toContain($bob->id);
});

it('does not say a section is the caller\'s roll call when the caller may not take roll calls (S156)', function (): void {
    $f = S::school();
    inSchool($f['school'], fn (): int => SchoolRolePermission::query()
        ->where('role_id', app(SchoolRoles::class)->builtIn(Role::Facilitator)->id)
        ->where('permission', 'attendance.roll_call.take')
        ->update(['granted' => false]));

    $json = pullJson($f['school'], $f['karma'], 0);

    // Section A is still pulled for its periods, but Karma's push of its roll call would be refused.
    expect(pulled($json, 'sections', 'id'))->toBe([$f['a']->id, $f['b']->id])
        ->and(pulled($json, 'sections', 'takes_roll_call'))->toBe([false, false]);
});

/** Sets whether $role holds $permission in $school (its stored grant row, made when missing). */
function grantRole(School $school, Role $role, string $permission, bool $granted): void
{
    inSchool($school, function () use ($role, $permission, $granted): void {
        $roleId = app(SchoolRoles::class)->builtIn($role)->id;
        $row = SchoolRolePermission::query()->where('role_id', $roleId)->where('permission', $permission)->first()
            ?? SchoolRolePermission::factory()->make(['role_id' => $roleId, 'permission' => $permission]);
        $row->granted = $granted;
        $row->save();
    });
}

it('says a section is the caller\'s roll call when the caller holds attendance.roll_call.any but not .take (S164)', function (): void {
    $f = S::school();
    grantRole($f['school'], Role::Facilitator, 'attendance.roll_call.take', false);
    grantRole($f['school'], Role::Facilitator, 'attendance.roll_call.any', true);

    $json = pullJson($f['school'], $f['karma'], 0);

    expect(pulled($json, 'sections', 'id'))->toBe([$f['a']->id, $f['b']->id])
        ->and(pulled($json, 'sections', 'takes_roll_call'))->toBe([true, false]);
});

it('refuses a pull by a caller with no staff record (S156)', function (): void {
    // No built-in role gives attendance.sync without a staff record, so the access is made by hand.
    $f = S::school();
    Auth::forgetGuards();
    Auth::shouldUse('web');
    Auth::guard('web')->setUser($f['deki']);
    app(CurrentSchool::class)->set($f['school']);
    app()->instance(AccessContext::class, new AccessContext($f['deki']->id, [], null, [], null, app(PermissionRegistry::class), ['attendance.sync', 'attendance.roll_call.any'], false));

    try {
        expect(fn () => app(SyncPull::class)->handle(0))->toThrow(AuthorizationException::class);
    } finally {
        app()->forgetInstance(AccessContext::class);
        app(CurrentSchool::class)->clear();
    }
});

/*
 * On two real connections: another phone's push has stepped the counter to 2 and written a mark with it, not yet
 * committed. The pull does not wait for it and does not move past it; once it commits, a pull from the same cursor
 * gets it. A third writer meanwhile queues behind it on the counter (it takes 3 only after 2 is committed), so a
 * change number is never visible before a smaller one.
 */
it('does not skip a mark committed late by a slow writer', function (): void {
    $school = null;
    $user = null;
    $holder = null;

    try {
        RaceConnection::open();
        Carbon::setTestNow(S::NOW);
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        $staff = Staff::factory()->create(['name' => 'Karma']);
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $five = SchoolClass::factory()->create(['name' => 'V', 'position' => 7]);
        $a = Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $five->id, 'name' => 'A', 'class_facilitator_staff_id' => $staff->id]);
        [$choki, $tashi, $zeko] = [S::placed($a, 'Choki', 1, '2026-03-01'), S::placed($a, 'Tashi', 2, '2026-03-01'), S::placed($a, 'Zeko', 3, '2026-03-01')];
        $session = AttendanceSession::factory()->create(['section_id' => $a->id, 'attendance_date' => S::TODAY, 'kind' => SessionKind::Morning, 'taken_by_staff_id' => $staff->id]);
        $write = fn (Enrolment $enrolment) => DB::transaction(fn () => app(ApplyMark::class)->defaults($session, [
            new AttendanceMark(['session_id' => $session->id, 'enrolment_id' => $enrolment->id, 'status' => 'present', 'left_at_period' => null, 'winning_event_id' => null]),
        ]));
        $write($choki);
        // Karma, signed in (SyncPull reads the request's access).
        Auth::guard('web')->setUser($user);
        Auth::shouldUse('web');
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Facilitator], $staff->id, [], null, app(PermissionRegistry::class)));

        $holder = RaceHolder::start('attendance_pull_race_holder', <<<'PHP'
            $pdo->prepare($c['insert'])->execute([$c['counter'], $c['school'], 'attendance']);
            $pdo->prepare($c['lock'])->execute([$c['school'], 'attendance']);
            $pdo->prepare($c['step'])->execute([2, $c['school'], 'attendance']);
            $pdo->prepare("insert into attendance_marks (id, school_id, session_id, enrolment_id, status, left_at_period, winning_event_id, change_seq, created_at, updated_at) values (?, ?, ?, ?, 'present', null, null, 2, now(), now())")
                ->execute([$c['mark'], $c['school'], $c['session'], $c['enrolment']]);
            echo 'held';
            PHP, [
            'school' => $school->id, 'counter' => (string) Str::uuid7(), 'insert' => SyncCounter::INSERT, 'lock' => SyncCounter::LOCK, 'step' => SyncCounter::STEP,
            'mark' => (string) Str::uuid7(), 'session' => $session->id, 'enrolment' => $tashi->id,
        ]);

        $started = microtime(true);
        $first = pullAnswer(app(SyncPull::class)->handle(0));
        $pullTook = microtime(true) - $started;
        expect($pullTook)->toBeLessThan(0.5)
            ->and(pulled($first, 'marks', 'change_seq'))->toBe([1])
            ->and($first['cursor'])->toBe('1');

        // A third writer waits for the holder's commit, then takes 3.
        $started = microtime(true);
        $write($zeko);
        expect(microtime(true) - $started)->toBeGreaterThan(0.3)
            ->and($holder->output())->toBe('held');

        $second = pullAnswer(app(SyncPull::class)->handle(1));
        expect(pulled($second, 'marks', 'enrolment_id'))->toBe([$tashi->id, $zeko->id])
            ->and(pulled($second, 'marks', 'change_seq'))->toBe([2, 3])
            ->and($second['cursor'])->toBe('3');
    } finally {
        $holder?->close();
        app()->forgetInstance(AccessContext::class);
        RaceConnection::close(null, fn () => null);
        if ($school instanceof School) {
            ActsInSchool::purgeAudit($school);
            ActsInSchool::purgeFacts($school, ['attendance_monthly_summaries', 'attendance_marks', 'attendance_sessions', 'sync_counters', 'enrolment_placements', 'enrolments', 'students', 'sections', 'classes', 'academic_years', 'staff', 'school_settings']);
        }
        $user?->delete();
    }
});
