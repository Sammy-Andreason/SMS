<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeStaffPosition;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Livewire\Staff\PositionForm;
use App\Modules\People\Livewire\Staff\Show as StaffShow;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffPosition;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

/**
 * A staff member's position (P3, T8): dated rows, the one in force the latest dated on or before the school's today;
 * a second change on one date updates that day's row. people.staff.manage.
 */
afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

function positionStaff(School $school, string $name = 'Karma Wangchuk'): Staff
{
    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle(['name' => $name, 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => ['facilitator']]));
}

/**
 * @param  array<string, mixed>  $input
 */
function changePosition(School $school, Staff $staff, array $input): StaffPosition
{
    return inSchool($school, fn (): StaffPosition => app(ChangeStaffPosition::class)->handle($staff, $input));
}

/**
 * @param  array<string, mixed>  $input
 */
function positionError(School $school, Staff $staff, array $input): ?FieldError
{
    try {
        changePosition($school, $staff, $input);
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

it('records a position and shows the one in force today, keeping the history', function (): void {
    [$a] = twoSchools();
    // 1 March in Thimphu (UTC+6) is still 28 February in UTC until 18:00: the school's date counts.
    Carbon::setTestNow('2027-02-28 20:00:00');
    $staff = positionStaff($a);
    ActsInSchool::setupAdmin($a);

    changePosition($a, $staff, ['title' => 'Facilitator', 'department' => 'Science', 'effective_from' => '2025-02-01']);
    changePosition($a, $staff, ['title' => 'Head of Science', 'department' => 'Science', 'effective_from' => '2027-03-01']);
    // Dated ahead: in the history, not yet in force.
    changePosition($a, $staff, ['title' => 'Vice Principal', 'department' => '', 'effective_from' => '2027-08-01']);

    $current = inSchool($a, fn (): ?StaffPosition => $staff->currentPosition());
    expect($current?->title)->toBe('Head of Science')
        ->and($current?->department)->toBe('Science')
        ->and($current?->effective_from->toDateString())->toBe('2027-03-01');

    // Before the first dated row, none.
    Carbon::setTestNow('2025-01-15 10:00:00');
    expect(inSchool($a, fn (): ?StaffPosition => $staff->currentPosition()))->toBeNull();
    Carbon::setTestNow('2027-02-28 20:00:00');

    // The page: the current one, then the history newest first, with Change for a manager.
    Livewire::test(StaffShow::class, ['staff' => $staff])
        ->assertSee(__('people.staff.position.title'))
        ->assertSee('Head of Science')
        ->assertSee(__('people.staff.position.history'))
        ->assertSeeInOrder(['Vice Principal', '1 Aug 2027', 'Head of Science', '1 Mar 2027', 'Facilitator', '1 Feb 2025'])
        ->assertSeeHtml('href="'.route('people.staff.position', ['school' => $a, 'staff' => $staff]).'"');

    // A viewer sees the position but no Change.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    Livewire::test(StaffShow::class, ['staff' => $staff])
        ->assertSee('Head of Science')
        ->assertDontSeeHtml('href="'.route('people.staff.position', ['school' => $a, 'staff' => $staff]).'"');

    // Today and today + 366 days (the school's) are accepted; a day later is refused.
    ActsInSchool::setupAdmin($a);
    changePosition($a, $staff, ['title' => 'Principal', 'effective_from' => '2028-03-01']);
    $error = positionError($a, $staff, ['title' => 'Principal', 'effective_from' => '2028-03-02']);
    expect($error?->field)->toBe('effective_from')
        ->and($error?->messageKey)->toBe('people.staff.position.effective_from_too_late');
});

it('updates the row when the position is changed twice on one date', function (): void {
    [$a] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    $staff = positionStaff($a);
    ActsInSchool::setupAdmin($a);

    $first = changePosition($a, $staff, ['title' => 'Facilitator', 'department' => 'Maths', 'effective_from' => '2027-03-10']);
    $second = changePosition($a, $staff, ['title' => 'Senior Facilitator', 'department' => '', 'effective_from' => '2027-03-10']);

    expect($second->id)->toBe($first->id)
        ->and(inSchool($a, fn (): int => StaffPosition::query()->where('staff_id', $staff->id)->count()))->toBe(1)
        ->and(inSchool($a, fn (): ?StaffPosition => $staff->currentPosition())?->title)->toBe('Senior Facilitator')
        ->and(inSchool($a, fn (): ?StaffPosition => $staff->currentPosition())?->department)->toBeNull();

    // The update is audited.
    $events = inSchool($a, fn (): array => dbRows('select action from audit_events where subject_id = ? order by occurred_at, id', [$first->id]));
    expect(array_column($events, 'action'))->toContain('people.staff_position.updated');

    // The form: prefilled from the position in force, today's date, and a save goes back to the staff page.
    Livewire::test(PositionForm::class, ['staff' => $staff])
        ->assertSet('title', 'Senior Facilitator')
        ->assertSet('effectiveFrom', '2027-03-10')
        ->set('title', 'Head of Maths')
        ->set('department', 'Maths')
        ->set('effectiveFrom', '2027-04-01')
        ->call('save')
        ->assertRedirect(route('people.staff.show', ['school' => $a, 'staff' => $staff]));
    expect(inSchool($a, fn (): int => StaffPosition::query()->where('staff_id', $staff->id)->count()))->toBe(2);

    // Refusals show under their fields.
    Livewire::test(PositionForm::class, ['staff' => $staff])
        ->set('title', '')
        ->call('save')
        ->assertHasErrors(['title']);
});

it('refuses a position with no title, an over-long title or department, or no valid date', function (): void {
    [$a] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    $staff = positionStaff($a);
    ActsInSchool::setupAdmin($a);

    $cases = [
        [['title' => '  ', 'effective_from' => '2027-03-10'], 'title', 'people.staff.position.title_required'],
        [['title' => str_repeat('a', 101), 'effective_from' => '2027-03-10'], 'title', 'people.staff.position.title_required'],
        [['title' => 'Facilitator', 'department' => str_repeat('d', 101), 'effective_from' => '2027-03-10'], 'department', 'people.staff.position.department_invalid'],
        [['title' => 'Facilitator', 'effective_from' => ''], 'effective_from', 'people.staff.position.effective_from_invalid'],
        [['title' => 'Facilitator', 'effective_from' => '2027-02-30'], 'effective_from', 'people.staff.position.effective_from_invalid'],
    ];
    foreach ($cases as [$input, $field, $key]) {
        $error = positionError($a, $staff, $input);
        expect($error?->field)->toBe($field)->and($error?->messageKey)->toBe($key);
    }

    // At the limits: 100 characters each.
    changePosition($a, $staff, ['title' => str_repeat('a', 100), 'department' => str_repeat('d', 100), 'effective_from' => '2027-03-10']);
    expect(inSchool($a, fn (): int => StaffPosition::query()->count()))->toBe(1);
});

it('refuses a position change without people.staff.manage', function (): void {
    [$a] = twoSchools();
    $staff = positionStaff($a);

    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    expect(fn () => changePosition($a, $staff, ['title' => 'Facilitator', 'effective_from' => '2027-03-10']))
        ->toThrow(AuthorizationException::class);
    Livewire::test(PositionForm::class, ['staff' => $staff])->assertForbidden();

    // No access bound (a job, the console): refused too (ruling T67).
    ActsInSchool::none();
    expect(fn () => changePosition($a, $staff, ['title' => 'Facilitator', 'effective_from' => '2027-03-10']))
        ->toThrow(AuthorizationException::class);
    expect(inSchool($a, fn (): int => StaffPosition::query()->count()))->toBe(0);
});

it('keeps each school\'s rows apart', function (): void {
    [$a, $b] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    $inA = positionStaff($a);
    $inB = positionStaff($b, 'Pema Dorji');

    ActsInSchool::setupAdmin($a);
    changePosition($a, $inA, ['title' => 'Facilitator', 'effective_from' => '2027-03-01']);
    ActsInSchool::setupAdmin($b);
    changePosition($b, $inB, ['title' => 'Librarian', 'effective_from' => '2027-03-01']);

    expect(inSchool($a, fn (): array => StaffPosition::query()->pluck('title')->all()))->toBe(['Facilitator'])
        ->and(inSchool($b, fn (): array => StaffPosition::query()->pluck('title')->all()))->toBe(['Librarian']);

    // Another school's staff member is not found by the form's route.
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    http()->actingAs($admin, 'web')->get("/s/{$a->slug}/staff/{$inB->id}/position")->assertNotFound();
    http()->actingAs($admin, 'web')->get("/s/{$a->slug}/staff/{$inA->id}/position")->assertOk();
});
