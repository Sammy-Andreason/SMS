<?php

declare(strict_types=1);

use App\Modules\Attendance\Models\ChildLeaveRequest;
use App\Modules\Attendance\Queries\ChildLeaveQueue;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Leave\StaffDaySource;
use App\Modules\Leave\StaffDayStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves as L;

/*
 * The child leave routes: a parent's list, ask and cancel for their own child; the roll-call taker's queue, accept
 * and decline. The clock is Wednesday 6 May 2026 in Thimphu (S::NOW).
 */

beforeEach(function (): void {
    Mail::fake();
});

it('refuses another parent\'s child with 404', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    [, $tashiParent] = L::parentOf($f['school'], $f['tashi'], 'Ugyen Dorji', 'ugyen@example.com');
    $tashis = L::asked($f['school'], $tashiParent, $f['tashi'], L::body('2026-05-07', '2026-05-07'));

    L::ask($f['school'], $parent, $f['tashi'], L::body('2026-05-07', '2026-05-07'))->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    L::list($f['school'], $parent, $f['tashi'])->assertNotFound()->assertJsonPath('code', 'resource.not_found'); // as discipline notes (S230)
    L::cancel($f['school'], $parent, $f['tashi'], $tashis)->assertNotFound();
    // Tashi's request named under Choki's URL is not found either.
    L::cancel($f['school'], $parent, $f['choki'], $tashis)->assertNotFound();
    expect(L::stored($f['school'], $tashis)->status->value)->toBe('waiting');

    // A link that has ended counts no more.
    inSchool($f['school'], fn () => GuardianStudent::query()->where('student_id', $f['tashi']->student_id)->update(['ended_at' => now(), 'ended_by_user_id' => $f['deki']->id, 'end_reason' => 'Moved away']));
    L::list($f['school'], $tashiParent, $f['tashi'])->assertForbidden();

    // A staff member holds no child_leave.request.
    L::ask($f['school'], $f['karma'], $f['choki'], L::body('2026-05-07', '2026-05-07'))->assertForbidden();
});

it('lets no parent of another family cancel or see a child\'s leave, nor a guardian whose link to the child ended', function (): void {
    $f = S::school();
    [, $tashiParent] = L::parentOf($f['school'], $f['tashi'], 'Ugyen Dorji', 'ugyen@example.com');
    $tashis = L::asked($f['school'], $tashiParent, $f['tashi'], L::body('2026-05-07', '2026-05-07'));
    // Another family: Choki's parent, a parent of this school with a child of their own.
    [$sonam, $parent] = L::parentOf($f['school'], $f['choki']);

    L::cancel($f['school'], $parent, $f['tashi'], $tashis)->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    L::cancel($f['school'], $parent, $f['choki'], $tashis)->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    L::list($f['school'], $parent, $f['tashi'])->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    L::list($f['school'], $parent, $f['choki'])->assertOk()->assertJsonPath('data', []);
    expect(L::stored($f['school'], $tashis)->status->value)->toBe('waiting');

    // Linked to Tashi too, Sonam sees the request; once that link ends, Sonam can neither see nor cancel it, while
    // still a parent here through Choki.
    $link = inSchool($f['school'], fn (): GuardianStudent => GuardianStudent::factory()->create(['guardian_id' => $sonam->id, 'student_id' => $f['tashi']->student_id]));
    L::list($f['school'], $parent, $f['tashi'])->assertOk()->assertJsonPath('data.*.id', [$tashis]);
    inSchool($f['school'], fn () => $link->forceFill(['ended_at' => now(), 'ended_by_user_id' => $f['deki']->id, 'end_reason' => 'Moved away'])->save());

    L::cancel($f['school'], $parent, $f['tashi'], $tashis)->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    L::list($f['school'], $parent, $f['tashi'])->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    expect(L::stored($f['school'], $tashis)->status->value)->toBe('waiting');
    // The child's own guardian still may.
    L::cancel($f['school'], $tashiParent, $f['tashi'], $tashis)->assertOk()->assertJsonPath('data.status', 'cancelled');
});

it('lists a child\'s requests newest first, to any current guardian', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    [, $father] = L::parentOf($f['school'], $f['choki'], 'Ugyen Dorji', 'ugyen@example.com');
    $older = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-11', '2026-05-11'));
    $newer = L::asked($f['school'], $father, $f['choki'], L::body('2026-05-07', '2026-05-07'));

    L::list($f['school'], $parent, $f['choki'])->assertOk()
        ->assertJsonPath('data.*.id', [$newer, $older])
        ->assertJsonPath('data.0.asked_by', 'Ugyen Dorji')
        ->assertJsonPath('meta.next_cursor', null);
});

it('repeats a create with the same id as the same request', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = S::id();

    $first = L::ask($f['school'], $parent, $f['choki'], L::body(S::TODAY, S::TODAY, id: $id))->assertCreated()->assertJsonPath('data.id', $id);
    // Sent again, even with other days: the stored request, unchanged, and no second notice.
    $again = L::ask($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07', id: $id))->assertOk();
    expect($again->json())->toBe($first->json())
        ->and(inSchool($f['school'], fn (): int => ChildLeaveRequest::query()->count()))->toBe(1)
        ->and(L::inbox($f['school'], 'attendance.child_leave_asked'))->toHaveCount(1);

    // The same id under another child's URL is not that child's.
    [, $tashiParent] = L::parentOf($f['school'], $f['tashi'], 'Ugyen Dorji', 'ugyen@example.com');
    L::ask($f['school'], $tashiParent, $f['tashi'], L::body(S::TODAY, S::TODAY, id: $id))->assertStatus(409)->assertJsonPath('code', 'resource.id_conflict');

    // An id another school holds.
    $other = School::factory()->create();
    $otherChild = inSchool($other, function (): Enrolment {
        $year = AcademicYear::factory()->current()->create(['starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $section = Section::factory()->create(['academic_year_id' => $year->id]);

        return S::placed($section, 'Nima', 1, '2026-03-01');
    });
    [, $otherParent] = L::parentOf($other, $otherChild, 'Pem Zangmo', 'pem@example.com');
    L::ask($other, $otherParent, $otherChild, L::body(S::TODAY, S::TODAY, id: $id))->assertStatus(409)->assertJsonPath('code', 'resource.id_conflict');
});

it('needs an Idempotency-Key to cancel, accept or decline, and replays a repeat', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    $id = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07'));

    $plain = fn (string $path) => http()->postJson("/api/v1/schools/{$f['school']->id}/{$path}");
    Sanctum::actingAs($f['karma']);
    $plain("attendance/leave-requests/{$id}/accept")->assertStatus(400)->assertJsonPath('code', 'request.idempotency_key_missing');

    $key = (string) Str::uuid7();
    L::answer($f['school'], $f['karma'], $id, true, key: $key)->assertOk();
    L::answer($f['school'], $f['karma'], $id, true, key: $key)->assertOk()->assertHeader('Idempotent-Replay', 'true');
    expect(L::inbox($f['school'], 'attendance.child_leave_answered'))->toHaveCount(1);
});

it('gives the roll-call taker a queue of their sections\' waiting and answered requests', function (): void {
    $f = S::school();
    $tashiInB = inSchool($f['school'], fn () => S::placed($f['b'], 'Sangay', 1, '2026-03-01'));
    [, $chokiParent] = L::parentOf($f['school'], $f['choki']);
    [, $bParent] = L::parentOf($f['school'], $tashiInB, 'Ugyen Dorji', 'ugyen@example.com');
    $a1 = L::asked($f['school'], $chokiParent, $f['choki'], L::body('2026-05-07', '2026-05-07'));
    $a2 = L::asked($f['school'], $chokiParent, $f['choki'], L::body('2026-05-11', '2026-05-11'));
    $b1 = L::asked($f['school'], $bParent, $tashiInB, L::body('2026-05-07', '2026-05-07'));
    L::answer($f['school'], $f['karma'], $a2, true)->assertOk();
    $cancelled = L::asked($f['school'], $chokiParent, $f['choki'], L::body('2026-05-12', '2026-05-12'));
    L::cancel($f['school'], $chokiParent, $f['choki'], $cancelled)->assertOk();

    L::queue($f['school'], $f['karma'])->assertOk()->assertJsonPath('data.*.id', [$a1]);
    L::queue($f['school'], $f['karma'], 'answered')->assertOk()->assertJsonPath('data.*.id', [$a2]);
    L::queue($f['school'], $f['pema'])->assertOk()->assertJsonPath('data.*.id', [$b1])
        ->assertJsonPath('data.0.student_name', 'Sangay Wangmo')
        ->assertJsonPath('data.0.section_label', 'V · B');
    // The principal answers for every section.
    L::queue($f['school'], $f['deki'])->assertOk()->assertJsonPath('data.*.id', [$a1, $b1]);
    L::queue($f['school'], $f['karma'], 'cancelled')->assertStatus(422)->assertJsonValidationErrors('status');

    // A parent holds no child_leave.decide.
    L::queue($f['school'], $chokiParent)->assertForbidden();
    $accountant = ActsInSchool::userWithRole($f['school'], Role::Accountant);
    L::queue($f['school'], $accountant)->assertForbidden();
});

it('lists a waiting request to the one who may answer it: the taker of its section on its first day (review Minor 4)', function (): void {
    $f = S::school();
    [, $parent] = L::parentOf($f['school'], $f['choki']);
    // Karma, class facilitator of A, is away today (Wednesday 6 May) and on Monday 11 May (the office's leave marks).
    inSchool($f['school'], function () use ($f): void {
        foreach (['2026-05-06', '2026-05-11'] as $day) {
            StaffAttendanceDay::factory()->create(['staff_id' => $f['karmaStaff']->id, 'date' => $day, 'status' => StaffDayStatus::Leave, 'source' => StaffDaySource::Office]);
        }
    });
    $thursday = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-07', '2026-05-07'));
    $monday = L::asked($f['school'], $parent, $f['choki'], L::body('2026-05-11', '2026-05-12'));

    // Thursday's is Karma's to answer though she does not take A today; Monday's is the principal's, not hers.
    L::queue($f['school'], $f['karma'])->assertOk()->assertJsonPath('data.*.id', [$thursday]);
    L::queue($f['school'], $f['deki'])->assertOk()->assertJsonPath('data.*.id', [$thursday, $monday]);
    // Pema takes B only, whatever day.
    L::queue($f['school'], $f['pema'])->assertOk()->assertJsonPath('data', []);

    // What each is shown, each may answer; what Karma is not shown, she may not.
    L::answer($f['school'], $f['karma'], $monday, true)->assertForbidden()->assertJsonPath('code', 'child_leave.not_yours_to_answer');
    L::answer($f['school'], $f['karma'], $thursday, true)->assertOk();
    L::queue($f['school'], $f['karma'])->assertOk()->assertJsonPath('data', []);
});

it('asks who takes a section once for each first day, however many requests wait for that day (ChildLeaveQueue)', function (): void {
    $f = S::school();
    [, $chokiParent] = L::parentOf($f['school'], $f['choki']);
    $thursday = L::asked($f['school'], $chokiParent, $f['choki'], L::body('2026-05-07', '2026-05-07'));
    // The queries one waitingFor() makes, and what it lists to Karma, the class facilitator of A.
    $queue = fn (): array => inSchool($f['school'], function () use ($f): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $ids = app(ChildLeaveQueue::class)->waitingFor($f['karmaStaff']->id);

        return [$ids, count(DB::getQueryLog())];
    });
    [$listed, $queriesForOne] = $queue();
    expect($listed)->toBe([$thursday]);

    // Two more children of A, away from the same Thursday: three requests, one section and one first day.
    $more = [$thursday];
    foreach (['Tashi' => 'tashi.parent@example.com', 'Dorji' => 'dorji.parent@example.com'] as $first => $email) {
        $child = inSchool($f['school'], fn () => S::placed($f['a'], $first, null, '2026-03-01'));
        [, $parent] = L::parentOf($f['school'], $child, "{$first} Parent", $email);
        $more[] = L::asked($f['school'], $parent, $child, L::body('2026-05-07', '2026-05-07'));
    }

    [$listed, $queriesForThree] = $queue();
    expect($listed)->toEqualCanonicalizing($more)
        ->and($queriesForThree)->toBe($queriesForOne);
});
