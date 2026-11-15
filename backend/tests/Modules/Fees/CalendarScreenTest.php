<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\Calendar;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A fees school, its 2026 year (1 March to 15 December) current, its accountant signed in; no calendar yet.
 *
 * @return array{School, AcademicYear, User}
 */
function calendarScreenSchool(): array
{
    [$a] = twoSchools();
    $accountant = feesBooksOf($a);
    $year = yearAndClassV()['year'];
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));

    return [$a, $year, $accountant];
}

function screenInstalment(AcademicYear $year, FeePlan $plan, int $seq): FeePlanInstalment
{
    return FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', $plan)->where('seq', $seq)->sole();
}

it('creates the default calendar from the screen and edits a date', function (): void {
    [, $year] = calendarScreenSchool();

    // Bill January and February with December's instalment, then create.
    $screen = Livewire::test(Calendar::class)
        ->assertSee(__('fees.calendar.create'))
        ->set('lastIssueMonth', '12')
        ->call('create')
        ->assertSee(__('fees.calendar.created'));
    $screen->assertHasNoErrors();

    $settingWrites = fn (): int => AuditEvent::query()->where('subject_type', 'platform.school_setting')->count();
    $afterCreate = $settingWrites();
    expect(app(Settings::class)->intOrNull('fees.calendar.last_issue_month'))->toBe(12)
        ->and(FeePlanInstalment::query()->count())->toBe(15)
        ->and(screenInstalment($year, FeePlan::Monthly, 11)->issue_on->toDateString())->toBe('2026-12-01')
        ->and(screenInstalment($year, FeePlan::Monthly, 12)->due_on->toDateString())->toBe('2026-12-10');
    $screen->assertSee('January 2027')->assertSee('1 Dec 2026')->assertSee('March 2026 to August 2026');

    // Edit March's dates: due before issued is refused under its field; then saved.
    $march = screenInstalment($year, FeePlan::Monthly, 1);
    $screen->call('edit', $march->id)
        ->assertSet('editingId', $march->id)
        ->assertSet('issueOn', '2026-03-01')
        ->set('dueOn', '2026-02-27')
        ->call('save')
        ->assertHasErrors(['dueOn']);
    expect($march->refresh()->due_on->toDateString())->toBe('2026-03-10');

    $screen->set('issueOn', '2026-02-20')->set('dueOn', '2026-03-05')->call('save')
        ->assertSee(__('fees.calendar.saved'))
        ->assertSet('editingId', null);
    expect($march->refresh()->issue_on->toDateString())->toBe('2026-02-20')
        ->and($march->due_on->toDateString())->toBe('2026-03-05');

    // A real row of another year of the school, while this one is shown, is not found (M1).
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    app(CreateFeeCalendar::class)->handle($next, 12);
    Livewire::test(Calendar::class)->assertSet('year', $year->id)->call('edit', screenInstalment($next, FeePlan::Monthly, 1)->id)->assertNotFound();

    // Recreate needs its confirm, then puts March back.
    $screen->call('edit', (string) Str::uuid7())->assertNotFound();
    Livewire::test(Calendar::class)->call('recreate');
    expect($march->refresh()->issue_on->toDateString())->toBe('2026-02-20');
    Livewire::test(Calendar::class)
        ->call('askRecreate')->assertSee(__('fees.calendar.recreate_confirm'))
        ->call('recreate')->assertSee(__('fees.calendar.recreated'));
    expect($march->refresh()->issue_on->toDateString())->toBe('2026-03-01');

    // A second create (a stale screen) is the Action's refusal, under the form.
    Livewire::test(Calendar::class)->call('create')->assertHasErrors('formError');

    // The choice was saved by the create; a recreate or create with it unchanged saves nothing again.
    expect($settingWrites())->toBe($afterCreate);
});

it('marks the instalments that fall after the academic year ends, before the calendar is made', function (): void {
    calendarScreenSchool();

    // The year ends 15 December: January and February 2027 are marked, the other ten are not, and by default each
    // is billed in its own month.
    $screen = Livewire::test(Calendar::class)
        ->assertSee(__('fees.calendar.choice', ['date' => '15 December 2026']))
        ->assertSee(__('fees.calendar.with_month', ['month' => 'December 2026']))
        // Two choices only (ruling I1): their own months, or with December's, the year's last month.
        ->assertDontSee(__('fees.calendar.with_month', ['month' => 'October 2026']))
        ->assertDontSee(__('fees.calendar.with_month', ['month' => 'January 2027']))
        ->assertSee('1 January 2027')
        ->assertSee('10 February 2027');
    expect(substr_count($screen->html(), __('fees.calendar.after_year_ends')))->toBe(2);

    // The preview follows the choice before anything is saved.
    $screen->set('lastIssueMonth', '12')->assertDontSee('1 January 2027')->assertDontSee('10 February 2027');
    expect(FeePlanInstalment::query()->count())->toBe(0)
        ->and(app(Settings::class)->intOrNull('fees.calendar.last_issue_month'))->toBeNull();

    // Created with the default (each in its own month), the setting is left unstored: nothing to audit.
    $screen->set('lastIssueMonth', '')->call('create')->assertSee(__('fees.calendar.created'));
    expect(FeePlanInstalment::query()->count())->toBe(15)
        ->and(SchoolSetting::query()->where('key', 'fees.calendar.last_issue_month')->exists())->toBeFalse();
});

it('offers no choice for a year whose fee months all fall within it', function (): void {
    [$a] = twoSchools();
    feesBooksOf($a);
    yearAndClassV('2026-01-01', '2026-12-31');
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));

    $screen = Livewire::test(Calendar::class)
        ->assertSee(__('fees.calendar.create'))
        ->assertDontSee(__('fees.calendar.after_year_ends'))
        ->assertDontSee(__('fees.calendar.own_month'));
    // A month sent anyway is not the screen's to offer: refused, nothing written.
    $screen->set('lastIssueMonth', '10')->call('create')->assertHasErrors('lastIssueMonth');
    expect(FeePlanInstalment::query()->count())->toBe(0);
});

it('the calendar screen and each of its writes need fees.setup.manage', function (): void {
    [$school, $year, $user] = calendarScreenSchool();
    ActsInSchool::none();

    http()->actingAs($user)->get("/s/{$school->slug}/fees/calendar")->assertOk()->assertSee(__('fees.calendar.title'));
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($school, $role))->get("/s/{$school->slug}/fees/calendar")->assertForbidden();
    }

    // Mounted by the accountant, then each write sent by a principal: refused, nothing written.
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    foreach (['create', 'askRecreate', 'recreate', 'save'] as $method) {
        ActsInSchool::signedIn($school, $user);
        $mounted = Livewire::test(Calendar::class)->assertOk();
        ActsInSchool::signedIn($school, $principal);
        $mounted->call($method)->assertForbidden();
    }
    ActsInSchool::signedIn($school, $user);
    $mounted = Livewire::test(Calendar::class);
    ActsInSchool::signedIn($school, $principal);
    $mounted->call('edit', (string) Str::uuid7())->assertForbidden();

    expect(FeePlanInstalment::query()->where('academic_year_id', $year->id)->count())->toBe(0);
});
