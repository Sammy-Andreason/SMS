<?php

declare(strict_types=1);

use App\Modules\School\Actions\DeleteClosure;
use App\Modules\School\Actions\SaveClosure;
use App\Modules\School\Actions\SaveWeekdays;
use App\Modules\School\ClosureKind;
use App\Modules\School\Livewire\Calendar\Index as CalendarIndex;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClosure;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Settings;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

afterEach(function (): void {
    ActsInSchool::none();
});

/**
 * The "field|message key" SaveClosure refused a new closure with, or null when it saved one.
 *
 * @param  array<string, mixed>  $input
 */
function calendarClosureRefusal(array $input): ?string
{
    return refusedWith(fn () => app(SaveClosure::class)->handle(null, $input));
}

/**
 * The "field|message key" SaveWeekdays refused $days with, or null when it saved them.
 *
 * @param  list<string>  $days
 */
function calendarWeekdaysRefusal(array $days): ?string
{
    return refusedWith(fn () => app(SaveWeekdays::class)->handle($days));
}

it('lets the school admin add, change and delete a closure, audited', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    $adding = Livewire::test(CalendarIndex::class)
        ->set('name', '  Founding Day ')
        ->set('kind', 'holiday')
        ->set('firstDay', '2027-03-10')
        ->set('lastDay', '2027-03-10')
        ->call('save')
        ->assertSet('name', '')
        ->assertSet('closureId', null);
    $adding->assertHasNoErrors();

    $closure = SchoolClosure::query()->sole();
    expect($closure->name)->toBe('Founding Day')
        ->and($closure->kind)->toBe(ClosureKind::Holiday)
        ->and($closure->first_day->toDateString())->toBe('2027-03-10')
        ->and($closure->last_day->toDateString())->toBe('2027-03-10');

    // The name links to the closure in the form; save changes it.
    $page = Livewire::test(CalendarIndex::class);
    expect(tableRowOf($page->html(), $closure->id))->toContain("/s/{$a->slug}/setup/calendar?edit={$closure->id}");

    Livewire::withQueryParams(['edit' => $closure->id])->test(CalendarIndex::class)
        ->assertSet('closureId', $closure->id)
        ->assertSet('name', 'Founding Day')
        ->assertSet('firstDay', '2027-03-10')
        ->set('name', 'Winter break')
        ->set('kind', 'break')
        ->set('lastDay', '2027-03-19')
        ->call('save')
        ->assertSet('closureId', null)
        ->assertHasNoErrors();

    $closure->refresh();
    expect($closure->name)->toBe('Winter break')
        ->and($closure->kind)->toBe(ClosureKind::Break)
        ->and($closure->last_day->toDateString())->toBe('2027-03-19')
        ->and(SchoolClosure::query()->count())->toBe(1);

    // Delete waits for its confirm. (The query string set above stays on Livewire's testing manager: cleared.)
    Livewire::withQueryParams([]);
    $editing = Livewire::test(CalendarIndex::class)->call('edit', $closure->id)->call('deleteClosure');
    expect(SchoolClosure::query()->count())->toBe(1);
    $editing->call('askDelete')->assertSet('confirmingDelete', true)->call('deleteClosure')
        ->assertSet('closureId', null)->assertHasNoErrors();

    // Another school's closure, or no id at all, is not found.
    [, $b] = twoSchools();
    $other = inSchool($b, fn (): SchoolClosure => SchoolClosure::factory()->create());
    Livewire::test(CalendarIndex::class)->call('edit', $other->id)->assertNotFound();
    Livewire::test(CalendarIndex::class)->call('edit', 'not-an-id')->assertNotFound();

    expect(SchoolClosure::query()->count())->toBe(0)
        ->and(array_map(fn (AuditEvent $event): string => $event->action, auditTrail($closure->id)))
        ->toBe(['school.closure.created', 'school.closure.updated', 'school.closure.deleted']);
});

it('refuses a last day before the first in words', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    $component = Livewire::test(CalendarIndex::class)
        ->set('name', 'Holiday')
        ->set('kind', 'holiday')
        ->set('firstDay', '2027-03-10')
        ->set('lastDay', '2027-03-09')
        ->call('save');
    $component->assertHasErrors('lastDay');

    expect(livewireErrors($component)->first('lastDay'))->toBe(__('school.calendar.last_before_first'))
        ->and(SchoolClosure::query()->count())->toBe(0);

    $save = calendarClosureRefusal(...);
    $valid = ['name' => 'Holiday', 'kind' => 'holiday', 'first_day' => '2027-03-10', 'last_day' => '2027-03-10'];

    expect($save([...$valid, 'last_day' => '2027-03-09']))->toBe('last_day|school.calendar.last_before_first')
        ->and($save([...$valid, 'name' => '  ']))->toBe('name|school.calendar.name_required')
        ->and($save([...$valid, 'name' => str_repeat('x', 101)]))->toBe('name|school.calendar.name_required')
        ->and($save([...$valid, 'kind' => 'strike']))->toBe('kind|school.calendar.kind_invalid')
        ->and($save([...$valid, 'first_day' => '2027-02-30']))->toBe('first_day|school.calendar.date_invalid')
        ->and($save([...$valid, 'last_day' => '']))->toBe('last_day|school.calendar.date_invalid')
        ->and(SchoolClosure::query()->count())->toBe(0);

    // A closure may overlap another; a name of exactly 100 characters is kept.
    app(SaveClosure::class)->handle(null, $valid);
    app(SaveClosure::class)->handle(null, [...$valid, 'name' => str_repeat('x', 100), 'kind' => 'break', 'last_day' => '2027-03-12']);
    expect(SchoolClosure::query()->count())->toBe(2);
});

it('refuses the calendar screen and the actions to a facilitator', function (): void {
    [$a] = twoSchools();
    $closure = inSchool($a, fn (): SchoolClosure => SchoolClosure::factory()->create());
    $facilitator = ActsInSchool::userWithRole($a, Role::Facilitator);

    http()->actingAs($facilitator, 'web')->get("/s/{$a->slug}/setup/calendar")->assertForbidden();

    ActsInSchool::signedIn($a, $facilitator);
    Livewire::test(CalendarIndex::class)->assertForbidden();

    $input = ['name' => 'Holiday', 'kind' => 'holiday', 'first_day' => '2027-03-10', 'last_day' => '2027-03-10'];
    expect(fn () => app(SaveClosure::class)->handle(null, $input))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveClosure::class)->handle($closure, $input))->toThrow(AuthorizationException::class)
        ->and(fn () => app(DeleteClosure::class)->handle($closure))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SaveWeekdays::class)->handle(['mon']))->toThrow(AuthorizationException::class)
        ->and(SchoolClosure::query()->count())->toBe(1);

    // The admin may open it.
    http()->actingAs(ActsInSchool::userWithRole($a, Role::SchoolAdmin), 'web')->get("/s/{$a->slug}/setup/calendar")->assertOk();
});

it('saves the school weekdays and refuses an empty set', function (): void {
    [$a] = twoSchools();
    ActsInSchool::setupAdmin($a);

    // Ruling S174 (Phase A M10): the weekdays answer for every date, past ones too, so the screen says to change them
    // only between academic years.
    $component = Livewire::test(CalendarIndex::class)
        ->assertSee('change them only between academic years')
        ->assertSet('weekdays', ['mon', 'tue', 'wed', 'thu', 'fri'])
        ->set('weekdays', ['sat', 'mon', 'tue', 'wed', 'thu', 'fri'])
        ->call('saveWeekdays');
    $component->assertHasNoErrors();

    // Kept in week order.
    expect(app(Settings::class)->list('school.weekdays'))->toBe(['mon', 'tue', 'wed', 'thu', 'fri', 'sat']);

    $component->set('weekdays', [])->call('saveWeekdays');
    $component->assertHasErrors('weekdays');
    expect(livewireErrors($component)->first('weekdays'))->toBe(__('school.calendar.weekdays_required'))
        ->and(app(Settings::class)->list('school.weekdays'))->toBe(['mon', 'tue', 'wed', 'thu', 'fri', 'sat']);

    $save = calendarWeekdaysRefusal(...);
    expect($save([]))->toBe('weekdays|school.calendar.weekdays_required')
        ->and($save(['mon', 'funday']))->toBe('weekdays|school.calendar.weekdays_invalid')
        ->and($save(['mon', 'mon']))->toBe('weekdays|school.calendar.weekdays_invalid')
        ->and(app(Settings::class)->list('school.weekdays'))->toBe(['mon', 'tue', 'wed', 'thu', 'fri', 'sat']);

    // The setting's own rules hold for a direct save too.
    $definition = app(Settings::class)->definition('school.weekdays');
    expect($definition->accepts([]))->toBeFalse()
        ->and($definition->accepts(['mon', 'funday']))->toBeFalse()
        ->and($definition->accepts(['sun']))->toBeTrue();
});

it('answers the calendar API with weekdays, closures and the school days in range', function (): void {
    [$a, $b] = twoSchools();
    inSchool($a, function (): void {
        AcademicYear::factory()->create(['starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    });
    $holiday = inSchool($a, fn (): SchoolClosure => SchoolClosure::factory()->create(['name' => 'Founding Day', 'kind' => ClosureKind::Holiday, 'first_day' => '2027-03-03', 'last_day' => '2027-03-03']));
    inSchool($a, fn () => SchoolClosure::factory()->create(['first_day' => '2027-04-01', 'last_day' => '2027-04-02']));
    inSchool($b, fn () => SchoolClosure::factory()->create(['first_day' => '2027-03-04', 'last_day' => '2027-03-04']));

    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::Parent));

    http()->getJson("/api/v1/schools/{$a->id}/calendar?from=2027-02-26&to=2027-03-09")
        ->assertOk()
        ->assertExactJson([
            'weekdays' => ['mon', 'tue', 'wed', 'thu', 'fri'],
            'closures' => [['id' => $holiday->id, 'name' => 'Founding Day', 'kind' => 'holiday', 'closed_for' => 'everyone', 'first_day' => '2027-03-03', 'last_day' => '2027-03-03']],
            'school_days' => ['2027-03-01', '2027-03-02', '2027-03-04', '2027-03-05', '2027-03-08', '2027-03-09'],
        ]);
});

it('refuses a calendar range over 400 days with validation.failed', function (): void {
    [$a] = twoSchools();
    Sanctum::actingAs(ActsInSchool::userWithRole($a, Role::Student));

    http()->getJson("/api/v1/schools/{$a->id}/calendar?from=2027-01-01&to=2028-02-05")->assertOk();

    foreach (['from=2027-01-01&to=2028-02-06', 'from=2027-03-02&to=2027-03-01', 'from=2027-02-30&to=2027-03-01', 'to=2027-03-01', ''] as $query) {
        http()->getJson("/api/v1/schools/{$a->id}/calendar?{$query}")
            ->assertStatus(422)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'validation.failed');
    }
});
