<?php

declare(strict_types=1);

use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Approvals\Livewire\Inbox;
use App\Platform\Authorization\Role;
use App\Platform\Modules\ModuleRegistry;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Tests\Support\ActsInSchool;
use Tests\Support\ArchitectureRules;
use Tests\Support\AttendanceReporting as R;
use Tests\Support\AttendanceSync as S;
use Tests\Support\ChildLeaves;
use Tests\Support\OverviewApi as O;
use Tests\Support\SourceFile;

/*
 * The principal's today in the app (G1): today's students by the morning roll calls, every section's roll call with
 * its taker, who took it and when, whether its taker was reminded, and the links to the web reports and approvals.
 * Read through Part 1's contracts only (P38).
 */

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('counts today\'s students present, absent and on leave from the roll calls taken', function (): void {
    $f = O::school();
    R::rollCalls($f['school'], $f['karma'], $f['a'], [S::TODAY], [S::TODAY => [[$f['tashi'], 'absent'], [$f['zeko'], 'leave']]]);

    $json = O::today($f['school'], $f['deki'])->assertOk();

    expect($json->json('date'))->toBe(S::TODAY)
        ->and($json->json('school_day'))->toBeTrue()
        ->and($json->json('students'))->toBe(['present' => 1, 'absent' => 1, 'leave' => 1, 'sections_without_roll_call' => 1])
        // Today's staff, all not marked yet (G2's StaffTodayTest covers the lists).
        ->and($json->collect('staff')->keys()->all())->toBe(['present', 'on_leave', 'not_marked', 'absent'])
        ->and($json->collect('staff.not_marked')->pluck('name')->all())->toBe(['Deki Yangzom', 'Karma Dorji', 'Pema Choden'])
        // No fee figure of any kind.
        ->and($json->collect()->keys()->all())->toBe(['date', 'school_day', 'students', 'roll_call', 'can_remind', 'staff', 'approvals_waiting', 'links']);
});

it('lists every section with its taker, who took it and when, or not taken', function (): void {
    $f = O::school();
    // A third section with no class facilitator: its roll call is the principal's.
    $c = O::section($f['school'], $f['a'], 'C', null);
    R::rollCalls($f['school'], $f['deki'], $f['a'], [S::TODAY]);

    $json = O::today($f['school'], $f['deki'])->assertOk();

    expect($json->json('roll_call'))->toBe([
        ['section_id' => $f['a']->id, 'label' => 'V · A', 'taker_staff_id' => $f['karmaStaff']->id, 'taker_name' => 'Karma Dorji', 'taken' => true, 'taken_at' => '2026-05-06T04:00:00+00:00', 'taken_by_name' => 'Deki Yangzom', 'reminded_at' => null],
        ['section_id' => $f['b']->id, 'label' => 'V · B', 'taker_staff_id' => $f['pemaStaff']->id, 'taker_name' => 'Pema Choden', 'taken' => false, 'taken_at' => null, 'taken_by_name' => null, 'reminded_at' => null],
        ['section_id' => $c->id, 'label' => 'V · C', 'taker_staff_id' => $f['dekiStaff']->id, 'taker_name' => 'Deki Yangzom', 'taken' => false, 'taken_at' => null, 'taken_by_name' => null, 'reminded_at' => null],
    ])->and($json->json('can_remind'))->toBeTrue();

    // Pema is reminded at 10:05; only the principal's own section is left, so there is no one left to remind.
    Carbon::setTestNow('2026-05-06 04:05:00');
    O::remind($f['school'], $f['deki'])->assertOk();
    $json = O::today($f['school'], $f['deki'])->assertOk();

    expect($json->json('roll_call.*.reminded_at'))->toBe([null, '2026-05-06T04:05:00+00:00', null])
        ->and($json->json('can_remind'))->toBeFalse();
});

it('shows today\'s staff only to a holder of staff.attendance.view as well (Phase G review I1)', function (): void {
    $f = O::school();
    // Custom roles: one ticks only "see today", the other also "see staff attendance".
    $todayOnly = O::customRole($f['school'], 'sonam@example.com', 'Sonam Tobgay', ['overview.today.view']);
    $both = O::customRole($f['school'], 'tandin@example.com', 'Tandin Wangmo', ['overview.today.view', 'staff.attendance.view']);

    $json = O::today($f['school'], $todayOnly)->assertOk();
    expect($json->json('staff'))->toBeNull()
        ->and($json->collect()->keys()->all())->toBe(['date', 'school_day', 'students', 'roll_call', 'can_remind', 'staff', 'approvals_waiting', 'links'])
        ->and($json->json('students.sections_without_roll_call'))->toBe(2);

    expect(O::today($f['school'], $both)->assertOk()->collect('staff.not_marked')->pluck('name')->all())
        ->toBe(['Deki Yangzom', 'Karma Dorji', 'Pema Choden', 'Sonam Tobgay', 'Tandin Wangmo']);
});

it('names who took a roll call when they take no section of their own', function (): void {
    $f = O::school();
    // Deki, the principal, takes no section today, yet takes V A's roll call for Karma.
    R::rollCalls($f['school'], $f['deki'], $f['a'], [S::TODAY]);

    $json = O::today($f['school'], $f['deki'])->assertOk();

    expect($json->json('roll_call.*.taken_by_name'))->toBe(['Deki Yangzom', null])
        ->and($json->json('roll_call.*.taker_name'))->toBe(['Karma Dorji', 'Pema Choden']);
});

it('answers school_day false on a holiday with nothing to remind', function (): void {
    $f = O::school();
    ChildLeaves::holiday($f['school'], S::TODAY);

    $json = O::today($f['school'], $f['deki'])->assertOk();

    expect($json->json('school_day'))->toBeFalse()
        ->and($json->json('students'))->toBe(['present' => 0, 'absent' => 0, 'leave' => 0, 'sections_without_roll_call' => 0])
        ->and($json->json('roll_call'))->toBe([])
        ->and($json->json('can_remind'))->toBeFalse();
});

it('links the web attendance reports and approvals', function (): void {
    $f = O::school();

    $json = O::today($f['school'], $f['deki'])->assertOk();

    expect($json->json('links'))->toBe([
        'attendance_reports' => route('attendance.reports', ['school' => $f['school']]),
        'approvals' => route(Inbox::ROUTE, ['school' => $f['school']]),
    ])->and($json->json('links.attendance_reports'))->toEndWith('/s/'.$f['school']->slug.'/attendance/reports')
        // Nothing waits for the principal here (no module with an approval queue is on).
        ->and($json->json('approvals_waiting'))->toBe(0);
});

it('refuses a facilitator and answers only this school', function (): void {
    $f = O::school();
    // Another school, with its own principal and a section with no roll call today.
    $other = School::factory()->create();
    $otherPrincipal = ActsInSchool::userWithRole($other, Role::Principal, 'sangay@example.com');
    app(CurrentSchool::class)->run($other, function (): void {
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        $six = SchoolClass::factory()->create(['name' => 'VI', 'position' => 8]);
        Section::factory()->create(['academic_year_id' => $year->id, 'class_id' => $six->id, 'name' => 'A']);
    });

    O::today($f['school'], $f['karma'])->assertForbidden();
    O::today($f['school'], $otherPrincipal)->assertForbidden();

    $mine = O::today($f['school'], $f['deki'])->assertOk();
    $theirs = O::today($other, $otherPrincipal)->assertOk();

    expect($mine->json('roll_call.*.label'))->toBe(['V · A', 'V · B'])
        ->and($theirs->json('roll_call.*.label'))->toBe(['VI · A'])
        ->and($theirs->json('students.sections_without_roll_call'))->toBe(1);
});

it('reads attendance only through Part 1\'s contracts', function (): void {
    $files = SourceFile::in(['app/Modules/Overview']);
    $problems = [];

    foreach ($files as $file) {
        $underHttp = str_contains($file->path, '/Http/');
        foreach ($file->references() as $reference) {
            $name = $reference['name'];
            if (str_starts_with($name, 'App\\Modules\\Attendance\\') && ! str_starts_with($name, 'App\\Modules\\Attendance\\Contracts\\')) {
                $problems[] = "{$file->path}:{$reference['line']} names [{$name}]";
            }
            if ($underHttp && preg_match('/^App\\\\Modules\\\\(?!Overview\\\\)\w+\\\\Contracts\\\\/', $name) === 1) {
                $problems[] = "{$file->path}:{$reference['line']} names the contract [{$name}] under Http";
            }
        }
    }

    $modules = ArchitectureRules::modules(ModuleRegistry::all());
    expect($files)->not->toBe([])
        ->and($problems)->toBe([])
        ->and(ArchitectureRules::thinEntryPoints($files, $modules))->toBe([])
        ->and(array_values(array_filter(ArchitectureRules::moduleImports($modules), fn (string $p): bool => str_contains($p, 'Modules/Overview/'))))->toBe([]);
});
