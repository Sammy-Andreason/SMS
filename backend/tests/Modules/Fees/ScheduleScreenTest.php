<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\Livewire\Schedule;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** The fees school of the schedule screen tests: its 2026 year current, class V, fees on, so a draft at Nu. 14,000. */
function scheduleScreenSchool(): FeeScheduleVersion
{
    [$a] = twoSchools();
    feesBooksOf($a);
    yearAndClassV();
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));

    return FeeScheduleVersion::query()->sole();
}

it('shows the three plan totals as calculated', function (): void {
    scheduleScreenSchool();
    $tuition = FeeHead::query()->where('code', 'TUI')->sole();

    // The default: Nu. 14,000 a month, so 12 x 14,000, 2 x 84,000 and 1 x 168,000, each Nu. 168,000 a year.
    $screen = Livewire::test(Schedule::class);
    $screen->assertSet("amounts.{$tuition->id}.all", '14000.00')
        ->assertSee(__('fees.schedule.instalments', ['count' => 12, 'amount' => 'Nu. 14,000.00']))
        ->assertSee(__('fees.schedule.instalments', ['count' => 2, 'amount' => 'Nu. 84,000.00']))
        ->assertSee(__('fees.schedule.instalments', ['count' => 1, 'amount' => 'Nu. 168,000.00']))
        ->assertSee(__('fees.schedule.year_total', ['amount' => 'Nu. 168,000.00']));

    // As typed: 5% off half-yearly is 2 x Nu. 79,800; a class's own price gets its own totals.
    $five = SchoolClass::query()->where('name', 'V')->sole();
    $screen->set('planRates.half_yearly', '5')
        ->set("amounts.{$tuition->id}.{$five->id}", '15,000')
        ->assertSee(__('fees.schedule.instalments', ['count' => 2, 'amount' => 'Nu. 79,800.00']))
        ->assertSee(__('fees.schedule.instalments', ['count' => 2, 'amount' => 'Nu. 85,500.00']))
        ->assertSee(__('fees.schedule.instalments', ['count' => 1, 'amount' => 'Nu. 180,000.00']))
        ->call('save')
        ->assertSee(__('fees.schedule.saved'));
    $screen->assertHasNoErrors();

    expect(FeeScheduleLine::query()->where('class_id', $five->id)->sole()->amount->format())->toBe('Nu. 15,000.00');

    // A refusal shows under its own cell or field, and saves nothing.
    $screen->set("amounts.{$tuition->id}.all", '0')->call('save')->assertHasErrors(["amounts.{$tuition->id}.all"]);
    $screen->set("amounts.{$tuition->id}.all", 'fourteen')->call('save')->assertHasErrors(["amounts.{$tuition->id}.all"]);
    $screen->set("amounts.{$tuition->id}.all", '14000')->set('planRates.annual', '100')->call('save')->assertHasErrors(['planRates.annual']);
    expect(FeeScheduleLine::query()->whereNull('class_id')->sole()->amount->format())->toBe('Nu. 14,000.00');
});

it('publishes from the screen with a confirm', function (): void {
    $draft = scheduleScreenSchool();
    $tuition = FeeHead::query()->where('code', 'TUI')->sole();

    // The month defaults to the year's first fee month; Publish asks first, and publishes nothing until confirmed.
    $screen = Livewire::test(Schedule::class);
    $screen->assertSet('effectiveFrom', '2026-03-01')
        ->set("amounts.{$tuition->id}.all", '14,500')
        // Publish without the dialog having been opened does nothing (M5).
        ->call('publish');
    expect($draft->refresh()->status)->toBe(ScheduleStatus::Draft);

    // A month outside the year is the Action's refusal, under the month.
    $screen->set('effectiveFrom', '2027-03-01')->call('askPublish')->assertSet('confirming', true)->call('publish')
        ->assertHasErrors(['effectiveFrom']);
    $screen->assertSet('confirming', false)
        ->set('effectiveFrom', '2026-04-01')->call('askPublish')
        ->assertSet('confirming', true)
        ->assertSee(__('fees.schedule.publish_confirm', ['month' => 'April 2026']));
    expect($draft->refresh()->status)->toBe(ScheduleStatus::Draft);

    $screen->call('cancelPublish')->assertSet('confirming', false)
        ->call('askPublish')->call('publish')
        ->assertRedirect();
    $screen->assertHasNoErrors();

    // What was shown is what was published: the typed price, from April, audited.
    expect($draft->refresh()->status)->toBe(ScheduleStatus::Published)
        ->and($draft->effective_from->toDateString())->toBe('2026-04-01')
        ->and(FeeScheduleLine::query()->where('fee_schedule_version_id', $draft->id)->sole()->amount->format())->toBe('Nu. 14,500.00');

    // Now read-only, with a draft to start for the next change, which starts from the published prices.
    Livewire::test(Schedule::class)
        ->assertSee(__('fees.schedule.read_only'))
        ->assertSee('Nu. 14,500.00')
        ->assertSee(__('fees.schedule.start_draft'))
        ->call('startDraft')
        ->assertSet("amounts.{$tuition->id}.all", '14500.00')
        ->assertSee(__('fees.schedule.save'));
    expect(FeeScheduleVersion::query()->where('status', ScheduleStatus::Draft)->count())->toBe(1);
});

it('keeps the publish confirm and the published view to the server', function (): void {
    $draft = scheduleScreenSchool();
    $tuition = FeeHead::query()->where('code', 'TUI')->sole();

    // The confirm flag cannot be set by the browser: only askPublish() opens it.
    expect(fn () => Livewire::test(Schedule::class)->set('confirming', true))->toThrow(CannotUpdateLockedPropertyException::class);

    // A published version's read-only view shows its stored lines and rates, whatever the browser sends.
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(14_000)]], ['half_yearly' => '0.05']);
    Livewire::test(Schedule::class, ['version' => $draft->id])
        ->assertSet('version', $draft->id)
        ->set("amounts.{$tuition->id}.all", '99,999')
        ->set('planRates.half_yearly', '50')
        ->assertSee(__('fees.schedule.read_only'))
        ->assertSee('Nu. 14,000.00')
        ->assertDontSee('Nu. 99,999.00')
        ->assertSee('5%')
        ->assertDontSee('50%');
});

it('offers the first fee month no published version has', function (): void {
    $draft = scheduleScreenSchool();
    $tuition = FeeHead::query()->where('code', 'TUI')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(14_000)]], []);

    // March is taken, so a new draft is offered April.
    Livewire::test(Schedule::class)->call('startDraft')->assertSet('effectiveFrom', '2026-04-01');
});

it('shows what an instalment the new price falls inside is charged, split at the month (phase C review I2)', function (): void {
    $draft = scheduleScreenSchool();
    $tuition = FeeHead::query()->where('code', 'TUI')->sole();
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(14_000)]], []);
    $split = fn (string $month, string $amount): string => __('fees.schedule.split_instalment', ['effective' => 'October 2026', 'month' => $month, 'amount' => $amount]);

    // Nu. 15,000 from October: the half-yearly instalment from September is 14,000 + 5 x 15,000, the annual one
    // 7 x 14,000 + 5 x 15,000, as a monthly payer pays the same months; a whole instalment is at the new price.
    $screen = Livewire::test(Schedule::class)->call('startDraft')
        ->set("amounts.{$tuition->id}.all", '15,000')
        ->set('effectiveFrom', '2026-10-01')
        ->assertSee(__('fees.schedule.instalments', ['count' => 2, 'amount' => 'Nu. 90,000.00']))
        ->assertSee($split('September 2026', 'Nu. 89,000.00'))
        ->assertSee($split('March 2026', 'Nu. 173,000.00'))
        ->assertDontSee($split('October 2026', 'Nu. 15,000.00'));

    // Published, it reads the same; the first version, which nothing came before, splits nothing.
    $screen->call('askPublish')->call('publish')->assertHasNoErrors();
    $october = FeeScheduleVersion::query()->where('effective_from', '2026-10-01')->sole();
    Livewire::test(Schedule::class, ['version' => $october->id])->assertSee($split('September 2026', 'Nu. 89,000.00'));
    Livewire::test(Schedule::class, ['version' => $draft->id])->assertDontSee(__('fees.schedule.split_instalment', ['effective' => 'March 2026', 'month' => 'March 2026', 'amount' => 'Nu. 168,000.00']))
        ->assertDontSee('Nu. 89,000.00');
});

it('the schedule screen needs fees.setup.manage and fees on', function (): void {
    [$school] = twoSchools();
    $accountant = feesBooksOf($school);
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-11-01'));
    ActsInSchool::none();

    http()->actingAs($accountant)->get("/s/{$school->slug}/fees/schedule")->assertOk()->assertSee(__('fees.schedule.title'));
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($school, $role))->get("/s/{$school->slug}/fees/schedule")->assertForbidden();
    }
});
