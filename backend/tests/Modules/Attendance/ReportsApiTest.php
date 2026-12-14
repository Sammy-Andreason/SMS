<?php

declare(strict_types=1);

use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Platform\Authorization\Role;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceReporting as R;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves;

it('lists today\'s absentees for the principal and only their own sections for a facilitator', function (): void {
    Queue::fake();
    $f = S::school();
    $dawa = R::placed($f['school'], $f['b'], 'Dawa', 1, '2026-03-01');
    R::placed($f['school'], $f['b'], 'Yangchen', 2, '2026-03-01');
    R::rollCalls($f['school'], $f['karma'], $f['a'], [S::TODAY], [S::TODAY => [[$f['zeko'], 'leave'], [$f['tashi'], 'absent']]]);
    R::rollCalls($f['school'], $f['pema'], $f['b'], [S::TODAY], [S::TODAY => [[$dawa, 'absent']]]);
    $librarian = ActsInSchool::userWithRole($f['school'], Role::Librarian);

    $row = fn (Enrolment $e, string $name, string $section, string $status): array => ['student_id' => $e->student_id, 'name' => $name, 'section' => $section, 'status' => $status];

    R::get($f['school'], $f['deki'], 'absent-today')->assertOk()->assertExactJson(['data' => [
        $row($f['tashi'], 'Tashi Wangmo', 'V · A', 'absent'),
        $row($f['zeko'], 'Zeko Wangmo', 'V · A', 'leave'),
        $row($dawa, 'Dawa Wangmo', 'V · B', 'absent'),
    ]]);
    R::get($f['school'], $f['karma'], 'absent-today')->assertOk()->assertExactJson(['data' => [
        $row($f['tashi'], 'Tashi Wangmo', 'V · A', 'absent'),
        $row($f['zeko'], 'Zeko Wangmo', 'V · A', 'leave'),
    ]]);
    R::get($f['school'], $f['pema'], 'absent-today')->assertOk()->assertExactJson(['data' => [$row($dawa, 'Dawa Wangmo', 'V · B', 'absent')]]);
    R::get($f['school'], $librarian, 'absent-today')->assertForbidden();

    // The section report: the principal any section, a facilitator only their own (another is not found).
    R::get($f['school'], $f['deki'], "sections/{$f['b']->id}?period=day&date=".S::TODAY)->assertOk()
        ->assertJsonPath('data.section_id', $f['b']->id)
        ->assertJsonPath('data.label', 'V · B')
        ->assertJsonPath('data.percent_present', 50)
        ->assertJsonPath('data.rows.0.name', 'Dawa Wangmo')
        ->assertJsonPath('data.rows.0.absent', 1);
    R::get($f['school'], $f['karma'], "sections/{$f['a']->id}?period=day&date=".S::TODAY)->assertOk()
        ->assertJsonPath('data.percent_present', 33.3)
        ->assertJsonCount(3, 'data.rows');
    R::get($f['school'], $f['karma'], "sections/{$f['b']->id}")->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    R::get($f['school'], $f['karma'], "students/{$dawa->student_id}")->assertNotFound();
    R::get($f['school'], $f['karma'], "students/{$f['tashi']->student_id}?period=day&date=".S::TODAY)->assertOk()
        ->assertJsonPath('data.absent', 1);

    // A bad period is refused, once the target is known to be visible.
    R::get($f['school'], $f['deki'], "sections/{$f['a']->id}?period=range&from=2026-01-01&to=2027-03-01")->assertUnprocessable();
    R::get($f['school'], $f['deki'], "sections/{$f['a']->id}?period=month&month=2026-13")->assertUnprocessable();
    R::get($f['school'], $f['deki'], "sections/{$f['a']->id}?period=week")->assertUnprocessable();
});

it('lets a parent read only their own child and a student only themselves', function (): void {
    Queue::fake();
    $f = S::school();
    R::rollCalls($f['school'], $f['karma'], $f['a'], [S::TODAY], [S::TODAY => [[$f['tashi'], 'absent']]]);
    [, $parent] = ChildLeaves::parentOf($f['school'], $f['tashi']);
    $choki = R::studentLogin($f['school'], $f['choki'], 'choki@example.com');

    R::get($f['school'], $parent, "students/{$f['tashi']->student_id}?period=day&date=".S::TODAY)->assertOk()
        ->assertExactJson(['data' => [
            'student_id' => $f['tashi']->student_id, 'enrolment_id' => $f['tashi']->id, 'name' => 'Tashi Wangmo',
            'period' => ['kind' => 'day', 'from' => S::TODAY, 'to' => S::TODAY],
            'school_days' => 1, 'present' => 0, 'absent' => 1, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 0.0,
        ]]);
    // A day with no enrolment of the child (before the year began): 200, no enrolment and all zeros (S205).
    R::get($f['school'], $parent, "students/{$f['tashi']->student_id}?period=day&date=2026-02-02")->assertOk()
        ->assertExactJson(['data' => [
            'student_id' => $f['tashi']->student_id, 'enrolment_id' => null, 'name' => 'Tashi Wangmo',
            'period' => ['kind' => 'day', 'from' => '2026-02-02', 'to' => '2026-02-02'],
            'school_days' => 0, 'present' => 0, 'absent' => 0, 'leave' => 0, 'left_early' => 0, 'no_roll_call' => 0, 'percent_present' => 0.0,
        ]]);
    // By default the month so far.
    R::get($f['school'], $parent, "students/{$f['tashi']->student_id}")->assertOk()
        ->assertJsonPath('data.period', ['kind' => 'month', 'from' => '2026-05-01', 'to' => '2026-05-31'])
        ->assertJsonPath('data.school_days', 4)
        ->assertJsonPath('data.no_roll_call', 3);
    R::get($f['school'], $parent, "students/{$f['choki']->student_id}")->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    R::get($f['school'], $parent, "sections/{$f['a']->id}")->assertForbidden();
    R::get($f['school'], $parent, 'absent-today')->assertOk()->assertExactJson(['data' => [
        ['student_id' => $f['tashi']->student_id, 'name' => 'Tashi Wangmo', 'section' => 'V · A', 'status' => 'absent'],
    ]]);

    R::get($f['school'], $choki, "students/{$f['choki']->student_id}?period=day&date=".S::TODAY)->assertOk()
        ->assertJsonPath('data.present', 1)
        ->assertJsonPath('data.percent_present', 100);
    R::get($f['school'], $choki, "students/{$f['tashi']->student_id}")->assertNotFound();
    R::get($f['school'], $choki, "sections/{$f['a']->id}")->assertForbidden();
    R::get($f['school'], $choki, 'absent-today')->assertOk()->assertExactJson(['data' => []]);

    // A year report names its year; another school's year is not found.
    R::get($f['school'], $parent, "students/{$f['tashi']->student_id}?period=year&academic_year_id={$f['year']->id}")->assertOk()
        ->assertJsonPath('data.period', ['kind' => 'year', 'from' => '2026-03-01', 'to' => '2026-12-15']);
});

it('treats a child who has left the school as no longer the parent\'s child, on reports and leave as on discipline (M3)', function (): void {
    Queue::fake();
    $f = S::school();
    R::rollCalls($f['school'], $f['karma'], $f['a'], [S::TODAY], [S::TODAY => [[$f['tashi'], 'absent'], [$f['zeko'], 'absent']]]);
    [$guardian, $parent] = ChildLeaves::parentOf($f['school'], $f['tashi']);
    inSchool($f['school'], fn () => GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $f['zeko']->student_id]));
    R::get($f['school'], $parent, "students/{$f['zeko']->student_id}")->assertOk();
    ChildLeaves::list($f['school'], $parent, $f['zeko'])->assertOk();

    // Zeko leaves the school; the link to the parent is not ended.
    inSchool($f['school'], fn () => Student::query()->whereKey($f['zeko']->student_id)->update(['status' => StudentStatus::Left]));

    R::get($f['school'], $parent, "students/{$f['zeko']->student_id}")->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    ChildLeaves::list($f['school'], $parent, $f['zeko'])->assertNotFound()->assertJsonPath('code', 'resource.not_found');
    R::get($f['school'], $parent, 'absent-today')->assertOk()->assertJsonPath('data.*.student_id', [$f['tashi']->student_id]);
    // Tashi, still at the school, is unchanged.
    R::get($f['school'], $parent, "students/{$f['tashi']->student_id}")->assertOk();
    ChildLeaves::list($f['school'], $parent, $f['tashi'])->assertOk();
});
