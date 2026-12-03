<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AssignFeeHead;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\People\Livewire\Students\Show as StudentShow;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('the student page links to fees for those who may see them', function (): void {
    ['school' => $school, 'section' => $section, 'accountant' => $accountant] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);
    app(SetFeePlan::class)->handle($enrolment, FeePlan::Annual, CarbonImmutable::parse('2027-01-01'));
    app(AssignFeeHead::class)->handle($enrolment, FeeHead::query()->where('code', 'HOS')->sole(), CarbonImmutable::parse('2026-12-01'));
    $student = Student::query()->findOrFail($enrolment->student_id);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    ActsInSchool::none();
    $studentPage = "/s/{$school->slug}/students/{$student->id}";
    $feesPage = "/s/{$school->slug}/fees/students/{$student->id}";

    // The principal may see the student and their fees: the student page links to them.
    http()->actingAs($principal, 'web')->get($studentPage)->assertOk()->assertSee($feesPage)->assertSee(__('fees.student.tab'));
    http()->actingAs($principal, 'web')->get($feesPage)->assertOk()->assertSee('Pema Dorji');

    // A facilitator sees the student, not who has paid (D33): no link, and the page is closed.
    http()->actingAs($facilitator, 'web')->get($studentPage)->assertOk()->assertDontSee($feesPage);
    http()->actingAs($facilitator, 'web')->get($feesPage)->assertForbidden();

    // The accountant may see the student (ruling, C4 review) and their fees: the link too. The questionnaire's
    // health and partnership parts stay behind their own permissions.
    http()->actingAs($accountant, 'web')->get($studentPage)->assertOk()->assertSee($feesPage);
    $access = ActsInSchool::signedIn($school, $accountant);
    expect($access->can('people.student.health.view'))->toBeFalse()
        ->and($access->can('people.student.partnership.view'))->toBeFalse()
        ->and($access->can('people.student.manage'))->toBeFalse();
    Livewire::test(StudentShow::class, ['student' => $student])->set('tab', 'questionnaire')->call('openHealth')->assertForbidden();
    ActsInSchool::none();

    // The accountant reads the enrolment's fee side: the billing period, the plan history and the assigned heads.
    http()->actingAs($accountant, 'web')->get($feesPage)->assertOk()
        ->assertSee('November 2026 to February 2027')
        ->assertSee(__('fees.plan.monthly'))->assertSee(__('fees.plan.annual'))->assertSee('January 2027')
        ->assertSee('Hostel')->assertSee('December 2026');

    // Fees switched off: no link, and the page answers as if it were not there.
    ActsInSchool::setupAdmin($school);
    app(SwitchModule::class)->handle('fees', false);
    ActsInSchool::none();
    http()->actingAs($principal, 'web')->get($studentPage)->assertOk()->assertDontSee($feesPage);
    http()->actingAs($principal, 'web')->get($feesPage)->assertNotFound();
});

it('answers 404 for another school\'s student', function (): void {
    ['school' => $school, 'accountant' => $accountant] = FeeEnrolments::school();
    $b = School::factory()->create();
    $theirs = inSchool($b, fn (): Student => Student::factory()->create());
    ActsInSchool::none();

    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/students/{$theirs->id}")->assertNotFound();
});

it('shows a student with no fee enrolment yet as on the defaults, making none', function (): void {
    ['school' => $school, 'section' => $section, 'accountant' => $accountant] = FeeEnrolments::school();
    $enrolment = FeeEnrolments::enrol($section);
    ActsInSchool::none();

    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/students/{$enrolment->student_id}")->assertOk()
        ->assertSee(__('fees.student.not_set_up'));
    expect(inSchool($school, fn (): int => FeeEnrolment::query()->count()))->toBe(0);
});

it('lists the student\'s charges with what is still owed', function (): void {
    ['section' => $section, 'school' => $school] = FeeDues::school();
    $enrolment = FeeEnrolments::enrol($section);
    FeeDues::generate($enrolment, '2026-03-01');
    FeeDues::generate($enrolment, '2026-04-01');
    $student = Student::query()->findOrFail($enrolment->student_id);

    http()->get("/s/{$school->slug}/fees/students/{$student->id}")->assertOk()
        ->assertSee(__('fees.student.charges'))
        ->assertSeeInOrder(['Tuition, March 2026', '1 Mar 2026', '10 Mar 2026', 'Nu. 14,000.00', 'Tuition, April 2026', '1 Apr 2026', '10 Apr 2026'])
        ->assertSee(__('fees.student.charges_total', ['total' => 'Nu. 28,000.00']));
});

it('lists the student\'s payments with what went to charges and what is held in advance', function (): void {
    ['school' => $school, 'pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    // One transfer for both children: Pema's part settles her March tuition and leaves Nu. 6,000 in advance.
    FeePayments::record([[$pema->student_id, 20_000], [$karma->student_id, 3_000]]);

    http()->get("/s/{$school->slug}/fees/students/{$pema->student_id}")->assertOk()
        ->assertSee(__('fees.student.payments'))
        ->assertSeeInOrder(['RCT-2026-000001', '12 Mar 2026', 'mBoB', 'MB-1001', 'Nu. 20,000.00', 'Nu. 14,000.00', 'Nu. 6,000.00'])
        ->assertDontSee('Nu. 23,000.00')
        ->assertSee(__('fees.student.advance_total', ['total' => 'Nu. 6,000.00']))
        ->assertSee(__('fees.student.charges_total', ['total' => 'Nu. 0.00']));
});
