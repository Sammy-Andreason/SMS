<?php

declare(strict_types=1);

use App\Modules\Attendance\Livewire\Reports\Index as ReportsIndex;
use App\Modules\Attendance\Livewire\Reports\Section as SectionReport;
use App\Modules\School\Models\Section;
use App\Modules\School\SectionStatus;
use App\Platform\Authorization\Role;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\AttendanceReporting as R;
use Tests\Support\AttendanceSync as S;

afterEach(function (): void {
    ActsInSchool::none();
});

it('shows the reports screen to the principal and refuses a librarian', function (): void {
    Queue::fake();
    $f = S::school();
    R::rollCalls($f['school'], $f['karma'], $f['a'], R::april(), ['2026-04-07' => [[$f['tashi'], 'absent']]]);
    R::rollCalls($f['school'], $f['karma'], $f['a'], [S::TODAY], [S::TODAY => [[$f['zeko'], 'leave']]]);
    $librarian = ActsInSchool::userWithRole($f['school'], Role::Librarian);
    $slug = $f['school']->slug;
    Auth::forgetGuards();

    // Over HTTP: the principal opens both pages; the librarian neither.
    http()->actingAs($f['deki'], 'web')->get("/s/{$slug}/attendance/reports")->assertOk()
        ->assertSee(__('attendance.reports.title'))->assertSee('V · A')->assertSee('V · B');
    http()->actingAs($f['deki'], 'web')->get("/s/{$slug}/attendance/reports/sections/{$f['a']->id}")->assertOk()
        ->assertSee('Tashi Wangmo');
    http()->actingAs($librarian, 'web')->get("/s/{$slug}/attendance/reports")->assertForbidden();
    http()->actingAs($librarian, 'web')->get("/s/{$slug}/attendance/reports/sections/{$f['a']->id}")->assertForbidden();

    // The principal's section table for April: Tashi 21 of 22, the class 65 of 66.
    ActsInSchool::signedIn($f['school'], $f['deki']);
    $report = Livewire::test(SectionReport::class, ['section' => $f['a']])->set('kind', 'month')->set('month', '2026-04');
    $report->assertSeeInOrder(['Choki Wangmo', '100.0', 'Tashi Wangmo', '21', '1', '95.5', 'Zeko Wangmo'])->assertSee('98.5');
    $report->set('kind', 'range')->set('from', '2026-04-01')->set('to', '2027-06-01');
    $report->assertHasErrors('to');

    // Today's absentees.
    Livewire::test(ReportsIndex::class)->set('tab', 'absent')->assertSee('Zeko Wangmo')->assertSee(__('attendance.mark_status.leave'))->assertDontSee('Choki Wangmo');

    // A facilitator sees their own section only; another section is not found, even if its id is sent later.
    ActsInSchool::signedIn($f['school'], $f['pema']);
    Livewire::test(ReportsIndex::class)->assertSee('V · B')->assertDontSee('V · A');
    Livewire::test(SectionReport::class, ['section' => $f['a']])->assertNotFound();

    ActsInSchool::signedIn($f['school'], $librarian);
    Livewire::test(ReportsIndex::class)->assertForbidden();
});

it('lists only the current active sections, not a void one (M6)', function (): void {
    $f = S::school();
    inSchool($f['school'], fn () => Section::factory()->create([
        'academic_year_id' => $f['year']->id, 'class_id' => $f['five']->id, 'name' => 'C', 'status' => SectionStatus::Void,
    ]));

    ActsInSchool::signedIn($f['school'], $f['deki']);
    Livewire::test(ReportsIndex::class)->assertSee('V · A')->assertSee('V · B')->assertDontSee('V · C');
});
