<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\EndConcession;
use App\Modules\Fees\Actions\RejectConcession;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\FeeSetup;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentHead;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\People\Actions\VoidEnrolment;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Actions\SaveSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * The rows the screen shows, as "name: plan (defaults)".
 *
 * @param  Testable<covariant Component>  $screen
 * @return list<string>
 */
function feeSetupRows(Testable $screen): array
{
    $rows = $screen->viewData('rows');
    $shown = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        $shown[] = is_array($row) && is_string($row['name'] ?? null) && is_string($row['plan'] ?? null)
            ? $row['name'].': '.$row['plan'].(($row['onDefaults'] ?? false) === true ? ' (defaults)' : '')
            : '?';
    }

    return $shown;
}

it('lists enrolments still on defaults', function (): void {
    ['school' => $school, 'year' => $year, 'section' => $section] = FeeEnrolments::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $sonam = FeeEnrolments::enrol($section, 'Sonam');
    FeeEnrolments::ensure($karma);
    app(SetFeePlan::class)->handle($sonam, FeePlan::Annual, CarbonImmutable::parse('2026-11-01'));
    // Not of this section, and void: not listed.
    FeeEnrolments::enrol(sectionIn($year, SchoolClass::query()->where('name', 'V')->sole(), 'B'), 'Dawa');
    app(VoidEnrolment::class)->handle(FeeEnrolments::enrol($section, 'Tashi'));
    $made = FeeEnrolment::query()->count();

    // Pema has no fee enrolment yet and Karma's is unconfirmed: both on the defaults (monthly, D5). Sonam's is set.
    $screen = Livewire::test(FeeSetup::class)->set('section', $section->id);
    expect(feeSetupRows($screen))->toBe(['Karma Dorji: Monthly (defaults)', 'Pema Dorji: Monthly (defaults)', 'Sonam Dorji: Annual']);
    // The months offered start at the fees start month (D53): nothing before November is billed.
    $screen->assertSee('November 2026 to February 2027')->assertSee(__('fees.setup.on_defaults'))
        ->assertSee('February 2027')->assertDontSee('October 2026');

    $screen->set('defaultsOnly', true);
    expect(feeSetupRows($screen))->toBe(['Karma Dorji: Monthly (defaults)', 'Pema Dorji: Monthly (defaults)']);

    // Showing the screen made no fee enrolment (Pema's is made when the office first changes it).
    expect(FeeEnrolment::query()->count())->toBe($made)
        ->and($pema->refresh()->id)->not->toBe('');

    // The accountant's screen (fees.enrolment.manage), not a principal's.
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::none();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/setup?section={$section->id}")->assertForbidden();
});

it('sets the plan for selected students in one step', function (): void {
    ['year' => $year, 'section' => $section] = FeeEnrolments::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $sonam = FeeEnrolments::enrol($section, 'Sonam');
    $dawa = FeeEnrolments::enrol(sectionIn($year, SchoolClass::query()->where('name', 'V')->sole(), 'B'), 'Dawa');

    // Pema (no fee enrolment yet) and Karma, half-yearly from January.
    $screen = Livewire::test(FeeSetup::class)->set('section', $section->id)
        ->set('selected', [$pema->id, $karma->id])->set('plan', 'half_yearly')->set('fromMonth', '2027-01-01')
        ->call('setPlan')
        ->assertSee(__('fees.setup.plan_set'))
        ->assertSet('selected', []);
    $screen->assertHasNoErrors();

    $feeEnrolmentOf = fn (Enrolment $enrolment): ?FeeEnrolment => FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->first();
    expect(FeeEnrolments::plans($feeEnrolmentOf($pema) ?? throw new LogicException('Pema has fees')))->toBe([['2026-11-01', 'monthly'], ['2027-01-01', 'half_yearly']])
        ->and(FeeEnrolments::plans($feeEnrolmentOf($karma) ?? throw new LogicException('Karma has fees')))->toBe([['2026-11-01', 'monthly'], ['2027-01-01', 'half_yearly']])
        ->and($feeEnrolmentOf($sonam))->toBeNull()
        // Monthly now (November), half-yearly from January; confirmed, so no longer on the defaults.
        ->and(feeSetupRows($screen))->toBe(['Karma Dorji: Monthly', 'Pema Dorji: Monthly', 'Sonam Dorji: Monthly (defaults)']);
    $screen->assertSee(__('fees.setup.plan_then', ['plan' => __('fees.plan.half_yearly'), 'from' => 'January 2027']));

    // An enrolment of another section, or none chosen: refused, and nobody's fees are made or changed.
    $screen->set('selected', [$sonam->id, $dawa->id])->call('setPlan');
    $screen->assertHasErrors('formError');
    $screen->set('selected', [])->call('setPlan');
    $screen->assertHasErrors('formError');
    expect($feeEnrolmentOf($sonam))->toBeNull()->and($feeEnrolmentOf($dawa))->toBeNull();
});

it('sets one student\'s billing period and heads from the screen', function (): void {
    ['section' => $section] = FeeEnrolments::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $hostel = FeeHead::query()->where('code', 'HOS')->sole();

    // Refused changes make no fee enrolment, and the start month stays open: no head chosen; a period before the
    // fees start month.
    $screen = Livewire::test(FeeSetup::class)->set('section', $section->id)->call('edit', $pema->id)->call('assignHead');
    $screen->assertHasErrors('chosenHead');
    $screen->set('periodFrom', '2026-10-01')->call('savePeriod');
    $screen->assertHasErrors('periodFrom');
    expect(FeeEnrolment::query()->count())->toBe(0)
        ->and(app(FeesStartState::class)->isFrozen())->toBeFalse();

    $screen = Livewire::test(FeeSetup::class)->set('section', $section->id)
        ->call('edit', $pema->id)
        ->assertSet('periodFrom', '2026-11-01')->assertSet('periodTo', '2027-02-01')
        ->set('periodKind', 'custom')->set('periodFrom', '2026-12-01')->set('periodTo', '2027-01-01')
        ->call('savePeriod')->assertSee(__('fees.setup.period_saved'));
    $screen->assertHasNoErrors();
    $fe = FeeEnrolment::query()->where('enrolment_id', $pema->id)->sole();
    expect(FeeEnrolments::period($fe))->toBe(['2026-12-01', '2027-01-31', 'custom']);

    // A period before the fees start month is the Action's refusal, under its field.
    $screen->set('periodFrom', '2026-10-01')->call('savePeriod');
    $screen->assertHasErrors('periodFrom');

    // Hostel from December; then ended at January.
    $screen->set('chosenHead', $hostel->id)->set('headFrom', '2026-12-01')->call('assignHead')->assertSee(__('fees.setup.head_assigned'));
    $screen->assertHasNoErrors();
    $assignment = FeeEnrolmentHead::query()->sole();
    $screen->set('endMonth', '2027-01-01')->call('endHead', $assignment->id);
    $screen->assertHasNoErrors();
    expect($assignment->refresh()->to_month?->toDateString())->toBe('2027-01-01');
    $screen->assertSee('Hostel');

    // Another student's assignment is not found from this one's panel.
    $karma = FeeEnrolments::ensure(FeeEnrolments::enrol($section, 'Karma'));
    $theirs = FeeEnrolmentHead::factory()->create(['fee_enrolment_id' => $karma->id, 'fee_head_id' => $hostel->id]);
    $screen->call('endHead', $theirs->id)->assertNotFound();
});

it('does not open a void enrolment for editing', function (): void {
    ['section' => $section] = FeeEnrolments::school();
    $tashi = FeeEnrolments::enrol($section, 'Tashi');
    app(VoidEnrolment::class)->handle($tashi);

    // Still placed in the section, but void: not listed, and not found by its id either.
    Livewire::test(FeeSetup::class)->set('section', $section->id)->call('edit', $tashi->id)->assertNotFound();
    expect(FeeEnrolment::query()->count())->toBe(0);
});

it('says the year has no calendar yet, and offers no change', function (): void {
    ['section' => $section] = FeeEnrolments::school(calendar: false);
    FeeEnrolments::enrol($section, 'Pema');

    Livewire::test(FeeSetup::class)->set('section', $section->id)
        ->assertSee(__('fees.calendar.missing'))
        ->assertSee('Pema Dorji')
        ->assertDontSee(__('fees.setup.set_plan'))
        ->assertDontSee(__('fees.setup.edit_student', ['name' => 'Pema Dorji']));
});

it('starts the bulk plan at the school\'s default plan', function (): void {
    ['section' => $section] = FeeEnrolments::school();
    app(SaveSetting::class)->handle('fees.default_plan', 'annual');

    Livewire::test(FeeSetup::class)->set('section', $section->id)->assertSet('plan', 'annual');
});

it('generates the section\'s dues now, and says what it did', function (): void {
    ['school' => $school, 'section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    FeeEnrolments::enrol($section, 'Karma');
    // Of another section: not generated from this one.
    $dawa = FeeEnrolments::enrol(sectionIn(AcademicYear::query()->sole(), SchoolClass::query()->where('name', 'V')->sole(), 'B'), 'Dawa');

    // As of today, 15 November: March to November for each of the section's two students.
    $screen = Livewire::test(FeeSetup::class)->set('section', $section->id)->call('generateNow');
    $screen->assertHasNoErrors();
    $screen->assertSee(trans_choice('fees.setup.generated', 18, ['charges' => 18, 'total' => 'Nu. 252,000.00', 'students' => 2]));

    expect(FeeDues::rows($pema))->toHaveCount(9)
        ->and(FeeDues::rows($dawa))->toBe([]);

    // Again: nothing more.
    Livewire::test(FeeSetup::class)->set('section', $section->id)->call('generateNow')
        ->assertSee(__('fees.setup.generated_nothing'));

    // Not for a principal (fees.enrolment.manage).
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    Livewire::test(FeeSetup::class)->assertForbidden();
});

it('says why a student was not charged, and offers "Generate now" only once the year has a published schedule', function (): void {
    ['section' => $section, 'year' => $year] = FeeDues::school(publish: false);
    FeeEnrolments::enrol($section, 'Pema');

    // Nothing published: the button is not offered, and the screen says what it waits for.
    Livewire::test(FeeSetup::class)->set('section', $section->id)
        ->assertDontSee(__('fees.setup.generate_now'))
        ->assertSee(__('fees.setup.generate_needs_schedule'));

    // Published, but today's month closed: nothing is charged, and the screen says why.
    FeeDues::publish($year);
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    Livewire::test(FeeSetup::class)->set('section', $section->id)->call('generateNow')
        ->assertSee(__('fees.setup.generated_nothing'))
        ->assertSee(trans_choice('fees.setup.generated_month_closed', 1, ['count' => 1]));
});

it('shows each student\'s concessions approved or waiting, and leaves out rejected and ended ones', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);
    FeeConcessions::propose($pema, fixedNgultrum: 2_000, type: 'Staff child');
    $rejected = FeeConcessions::propose($karma, '0.5', type: 'Hardship');
    $ended = FeeConcessions::approve($school, FeeConcessions::propose($karma, '0.1', type: 'Sibling'), $principal, $accountant);
    ActsInSchool::signedIn($school, $principal);
    app(RejectConcession::class)->handle($rejected, 'Not eligible this year');
    ActsInSchool::signedIn($school, $accountant);
    app(EndConcession::class)->handle($ended, CarbonImmutable::parse('2026-04-01'), 'Sibling left');

    Livewire::test(FeeSetup::class)->set('section', $section->id)
        ->assertSee('Scholarship, 25% of Tuition')
        ->assertSee(__('fees.concessions.waiting_label', ['concession' => 'Staff child, Nu. 2,000.00 a month of Tuition']))
        ->assertDontSee('Hardship, 50% of Tuition')
        ->assertDontSee('Sibling, 10% of Tuition');
});
