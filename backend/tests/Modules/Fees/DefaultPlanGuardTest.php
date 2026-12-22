<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AddPlanToCalendar;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\FeeSetup;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;

/*
 * The school's default plan is never one a running year's fee calendar cannot bill (F1.2 review F1): saving
 * `fees.default_plan` is refused while the calendar of a school year not yet ended has no rows of that plan, since
 * every student with no fee enrolment yet would then be refused by EnsureFeeEnrolment (which stays as the backstop).
 * And "Generate now" names the year and the plan of such a refusal (F1.2 review F2).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** $action's refusal as "field|key: message", or null. */
function dpgRefused(Closure $action): ?string
{
    try {
        $action();
    } catch (FieldError $e) {
        return "{$e->field}|{$e->messageKey}: {$e->message()}";
    }

    return null;
}

/**
 * FeeDues' school (its 2026 year runs to 15 December) with the year's four quarterly rows taken away while unused.
 *
 * @return array{school: School, year: AcademicYear, accountant: User, section: Section}
 */
function dpgYearWithoutQuarterly(): array
{
    $fixture = FeeDues::school();
    FeePlanInstalment::query()->where('plan', FeePlan::Quarterly)->get()->each(fn (FeePlanInstalment $row) => $row->delete());

    return $fixture;
}

it('refuses quarterly as the default while a running year has no quarterly rows, naming the year, and takes it once AddPlanToCalendar has added them', function (): void {
    ['year' => $year] = dpgYearWithoutQuarterly();

    expect(dpgRefused(fn () => app(SaveSetting::class)->handle('fees.default_plan', 'quarterly')))
        ->toBe('fees.default_plan|fees.setup.default_plan_not_in_calendar: The 2026 fee calendar has no quarterly instalments, so quarterly cannot be the default plan. Add the plan on the Calendar screen first.')
        ->and(app(Settings::class)->fresh('fees.default_plan')->string('fees.default_plan'))->toBe('monthly');

    // The default saved unchanged, and another plan the year has, still save.
    app(SaveSetting::class)->handle('fees.default_plan', 'monthly');
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');
    expect(app(Settings::class)->fresh('fees.default_plan')->string('fees.default_plan'))->toBe('annual');

    app(AddPlanToCalendar::class)->handle($year, FeePlan::Quarterly);
    app(SaveSetting::class)->handle('fees.default_plan', 'quarterly');
    expect(app(Settings::class)->fresh('fees.default_plan')->string('fees.default_plan'))->toBe('quarterly');
});

it('takes quarterly as the default when only a year already ended lacks its rows', function (): void {
    ['year' => $year] = dpgYearWithoutQuarterly();

    // The 2026 year ended on 15 December: in January its calendar bills nobody new.
    Carbon::setTestNow('2027-01-10 10:00:00');
    expect(dpgRefused(fn () => app(SaveSetting::class)->handle('fees.default_plan', 'quarterly')))->toBeNull()
        ->and(AcademicYear::query()->whereKey($year->id)->sole()->ends_on->toDateString())->toBe('2026-12-15');
});

it('names the year and the plan when "Generate now" is refused for a default plan with no rows (the backstop)', function (): void {
    ['section' => $section] = dpgYearWithoutQuarterly();
    FeeEnrolments::enrol($section, 'Karma');
    // A default stored before the guard existed: written straight to the row, as no save can write it now.
    SchoolSetting::query()->create(['key' => 'fees.default_plan', 'value' => 'quarterly']);
    app(Settings::class)->forget();

    Livewire::test(FeeSetup::class)->set('section', $section->id)->call('generateNow')
        ->assertSee(trans_choice('fees.setup.generated_refused', 1, ['count' => 1, 'reason' => __('fees.enrolment.plan_not_in_calendar', ['year' => '2026', 'plan' => 'quarterly'])]))
        ->assertDontSee(':year')
        ->assertDontSee(':plan');
});
