<?php

declare(strict_types=1);

use App\Modules\School\Actions\SaveClosure;
use App\Modules\School\Calendar\StaffWorkingCalendar;
use App\Modules\School\ClosedFor;
use App\Modules\School\ClosureKind;
use App\Modules\School\Contracts\SchoolCalendar;
use App\Modules\School\Contracts\StaffCalendar;
use App\Modules\School\Livewire\Calendar\Index as CalendarIndex;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

/*
 * The staff working calendar (design 2026-12-18): a staff working day is one of the school's weekdays outside every
 * "everyone is off" closure. The academic year does not limit it, and a "students only" closure does not close it.
 */

afterEach(function (): void {
    ActsInSchool::none();
});

function staffCalDay(string $day): CarbonImmutable
{
    return CarbonImmutable::parse($day);
}

function staffCalClosure(School $school, string $first, string $last, ClosedFor $closedFor, ClosureKind $kind = ClosureKind::Break): SchoolClosure
{
    return inSchool($school, fn (): SchoolClosure => SchoolClosure::factory()->create(['kind' => $kind, 'closed_for' => $closedFor, 'first_day' => $first, 'last_day' => $last]));
}

/**
 * @param  list<CarbonImmutable>  $days
 * @return list<string>
 */
function staffCalDays(array $days): array
{
    return array_map(fn (CarbonImmutable $day): string => $day->toDateString(), $days);
}

it('names who a closure is for, and makes a closure for everyone unless told otherwise', function (): void {
    [$a] = twoSchools();

    expect(array_column(ClosedFor::cases(), 'value'))->toBe(['everyone', 'students'])
        ->and(inSchool($a, fn (): ClosedFor => SchoolClosure::factory()->create()->refresh()->closed_for))->toBe(ClosedFor::Everyone);
});

it('counts the school weekdays outside the academic year and inside a students-only closure, never inside an everyone closure', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => AcademicYear::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']));
    // Monday 22 to Friday 26 March: students only. Wednesday 10 March: everyone. Both ends count.
    staffCalClosure($a, '2027-03-22', '2027-03-26', ClosedFor::Students);
    staffCalClosure($a, '2027-03-10', '2027-03-11', ClosedFor::Everyone, ClosureKind::Holiday);

    inSchool($a, function (): void {
        $staff = app(StaffCalendar::class);
        $school = app(SchoolCalendar::class);

        expect($staff)->toBeInstanceOf(StaffWorkingCalendar::class)
            // Inside the students-only break: staff work, students do not.
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-22')))->toBeTrue()
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-26')))->toBeTrue()
            ->and($school->isSchoolDay(staffCalDay('2027-03-22')))->toBeFalse()
            // Before the year starts and after it ends: staff work.
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-02-26')))->toBeTrue()
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-12-16')))->toBeTrue()
            ->and($school->isSchoolDay(staffCalDay('2027-12-16')))->toBeFalse()
            // The everyone closure, its first and last day, and the days either side of it.
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-09')))->toBeTrue()
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-10')))->toBeFalse()
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-11')))->toBeFalse()
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-12')))->toBeTrue()
            // A weekend is nobody's working day; a time of day changes nothing.
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-27')))->toBeFalse()
            ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-28')))->toBeFalse()
            ->and($staff->isStaffWorkingDay(CarbonImmutable::parse('2027-03-12 23:30:00')))->toBeTrue()
            ->and($staff->isStaffWorkingDay(CarbonImmutable::parse('2027-03-11 23:30:00')))->toBeFalse();
    });
});

it('lists the staff working days between two dates, both included, in order', function (): void {
    [$a] = twoSchools();
    staffCalClosure($a, '2027-03-10', '2027-03-10', ClosedFor::Everyone, ClosureKind::Holiday);
    staffCalClosure($a, '2027-03-08', '2027-03-09', ClosedFor::Students);

    inSchool($a, function (): void {
        $staff = app(StaffCalendar::class);

        // Friday 5 to Friday 12 March, a time of day on both ends: the weekend and the holiday are left out.
        expect(staffCalDays($staff->staffWorkingDaysBetween(CarbonImmutable::parse('2027-03-05 18:00:00'), CarbonImmutable::parse('2027-03-12 01:00:00'))))
            ->toBe(['2027-03-05', '2027-03-08', '2027-03-09', '2027-03-11', '2027-03-12'])
            ->and(staffCalDays($staff->staffWorkingDaysBetween(staffCalDay('2027-03-05'), staffCalDay('2027-03-05'))))->toBe(['2027-03-05'])
            ->and($staff->staffWorkingDaysBetween(staffCalDay('2027-03-06'), staffCalDay('2027-03-07')))->toBe([])
            // A last day before the first holds no day.
            ->and($staff->staffWorkingDaysBetween(staffCalDay('2027-03-12'), staffCalDay('2027-03-05')))->toBe([]);

        // Each day is the start of its day.
        expect($staff->staffWorkingDaysBetween(CarbonImmutable::parse('2027-03-05 18:00:00'), staffCalDay('2027-03-05'))[0]->toDateTimeString())->toBe('2027-03-05 00:00:00');
    });
});

it('follows the school weekdays', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    app(SaveSetting::class)->handle('school.weekdays', ['mon', 'sat']);

    $staff = app(StaffCalendar::class);
    expect($staff->isStaffWorkingDay(staffCalDay('2027-03-06')))->toBeTrue()
        ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-08')))->toBeTrue()
        ->and($staff->isStaffWorkingDay(staffCalDay('2027-03-09')))->toBeFalse();
});

it('never reads another school\'s closures, and answers each school from one calendar', function (): void {
    [$a, $b] = twoSchools();
    staffCalClosure($b, '2027-03-09', '2027-03-09', ClosedFor::Everyone, ClosureKind::Holiday);
    staffCalClosure($a, '2027-03-11', '2027-03-11', ClosedFor::Everyone, ClosureKind::Holiday);

    // One instance asked in A, then in B, then in A again: each school its own closures.
    $staff = app(StaffCalendar::class);
    $answers = fn (School $school): array => inSchool($school, fn (): array => [$staff->isStaffWorkingDay(staffCalDay('2027-03-09')), $staff->isStaffWorkingDay(staffCalDay('2027-03-11'))]);

    expect($answers($a))->toBe([true, false])
        ->and($answers($b))->toBe([false, true])
        ->and($answers($a))->toBe([true, false]);
});

it('reads the weekdays and the closures once for a whole range', function (): void {
    [$a] = twoSchools();
    staffCalClosure($a, '2027-03-10', '2027-03-10', ClosedFor::Everyone, ClosureKind::Holiday);

    inSchool($a, function (): void {
        $staff = app(StaffCalendar::class);
        $closureReads = 0;
        DB::listen(function (QueryExecuted $query) use (&$closureReads): void {
            if (str_contains($query->sql, 'school_closures')) {
                $closureReads++;
            }
        });

        $staff->staffWorkingDaysBetween(staffCalDay('2027-03-01'), staffCalDay('2027-06-30'));
        $staff->isStaffWorkingDay(staffCalDay('2027-03-10'));

        expect($closureReads)->toBe(1);
    });
});

it('leaves the student calendar closed inside either kind of closure', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => AcademicYear::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']));
    staffCalClosure($a, '2027-03-09', '2027-03-09', ClosedFor::Students);
    staffCalClosure($a, '2027-03-10', '2027-03-10', ClosedFor::Everyone);

    inSchool($a, function (): void {
        expect(staffCalDays(app(SchoolCalendar::class)->schoolDaysBetween(staffCalDay('2027-03-08'), staffCalDay('2027-03-12'))))
            ->toBe(['2027-03-08', '2027-03-11', '2027-03-12']);
    });
});

it('saves who a closure is for, everyone when it is not said, and refuses anything else', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);
    $input = ['name' => 'Winter break', 'kind' => 'break', 'first_day' => '2027-12-20', 'last_day' => '2027-12-31'];

    $unsaid = app(SaveClosure::class)->handle(null, $input);
    $students = app(SaveClosure::class)->handle(null, [...$input, 'closed_for' => 'students']);
    $everyone = app(SaveClosure::class)->handle(null, [...$input, 'closed_for' => ClosedFor::Everyone]);

    expect($unsaid->refresh()->closed_for)->toBe(ClosedFor::Everyone)
        ->and($students->refresh()->closed_for)->toBe(ClosedFor::Students)
        ->and($everyone->refresh()->closed_for)->toBe(ClosedFor::Everyone)
        ->and(refusedWith(fn () => app(SaveClosure::class)->handle(null, [...$input, 'closed_for' => 'staff'])))->toBe('closed_for|school.calendar.closed_for_invalid')
        ->and(refusedWith(fn () => app(SaveClosure::class)->handle(null, [...$input, 'closed_for' => null])))->toBe('closed_for|school.calendar.closed_for_invalid')
        ->and(__('school.calendar.closed_for_invalid'))->toBe('Choose who is off: everyone, or students only.');

    // A change that does not say keeps what is stored; one that says changes it, audited.
    app(SaveClosure::class)->handle($students, [...$input, 'name' => 'Winter recess']);
    expect($students->refresh()->closed_for)->toBe(ClosedFor::Students);
    app(SaveClosure::class)->handle($students, [...$input, 'closed_for' => 'everyone']);
    expect($students->refresh()->closed_for)->toBe(ClosedFor::Everyone)
        ->and(array_map(fn ($event): string => $event->action, auditTrail($students->id)))->toBe(['school.closure.created', 'school.closure.updated', 'school.closure.updated']);
});

it('offers the choice on the closure form with a hint for each, and shows it in the list', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    Livewire::test(CalendarIndex::class)
        ->assertSet('closedFor', 'everyone')
        ->assertSee('Who is off')
        ->assertSee('Everyone is off')
        ->assertSee('Students only')
        ->assertSee(__('school.calendar.closed_for_hint'))
        ->set('name', 'Winter break')
        ->set('kind', 'break')
        ->set('closedFor', 'students')
        ->set('firstDay', '2027-12-20')
        ->set('lastDay', '2027-12-31')
        ->call('save')
        ->assertSet('closedFor', 'everyone')
        ->assertHasNoErrors();

    $closure = SchoolClosure::query()->sole();
    expect($closure->closed_for)->toBe(ClosedFor::Students)
        ->and(tableRowOf(Livewire::test(CalendarIndex::class)->html(), $closure->id))->toContain('Students only');

    // Opened in the form it shows what is stored; changed, it is saved; anything else shows under the field.
    $editing = Livewire::withQueryParams(['edit' => $closure->id])->test(CalendarIndex::class)->assertSet('closedFor', 'students');
    $editing->set('closedFor', 'nobody')->call('save')->assertHasErrors('closedFor');
    $editing->set('closedFor', 'everyone')->call('save')->assertHasNoErrors();
    Livewire::withQueryParams([]);

    expect($closure->refresh()->closed_for)->toBe(ClosedFor::Everyone)
        ->and(tableRowOf(Livewire::test(CalendarIndex::class)->html(), $closure->id))->toContain('Everyone is off');
});

it('tells the apps who each closure is for', function (): void {
    [$a] = twoSchools();
    inSchool($a, fn () => AcademicYear::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']));
    $holiday = staffCalClosure($a, '2027-03-03', '2027-03-03', ClosedFor::Everyone, ClosureKind::Holiday);
    $break = staffCalClosure($a, '2027-03-08', '2027-03-09', ClosedFor::Students);

    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::Parent));

    http()->getJson("/api/v1/schools/{$a->id}/calendar?from=2027-03-01&to=2027-03-10")
        ->assertOk()
        ->assertExactJson([
            'weekdays' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'closures' => [
                ['id' => $holiday->id, 'name' => $holiday->name, 'kind' => 'holiday', 'closed_for' => 'everyone', 'first_day' => '2027-03-03', 'last_day' => '2027-03-03'],
                ['id' => $break->id, 'name' => $break->name, 'kind' => 'break', 'closed_for' => 'students', 'first_day' => '2027-03-08', 'last_day' => '2027-03-09'],
            ],
            'school_days' => ['2027-03-01', '2027-03-02', '2027-03-04', '2027-03-05', '2027-03-10'],
        ]);
});
