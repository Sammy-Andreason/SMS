<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\Approvals\Adjustments;
use App\Modules\Fees\Livewire\Approvals\Index as Approvals;
use App\Modules\Fees\Livewire\Concessions\End as ConcessionEnd;
use App\Modules\Fees\Livewire\Concessions\Form as ConcessionForm;
use App\Modules\Fees\Livewire\Concessions\Index as Concessions;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Queries\Outstanding;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolModule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;

/*
 * The Fees approvals screen (plan N5, design 6.3) and the concessions screens (design 7.1): the principal decides
 * what others proposed, never their own (D34), through the Actions.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('the approvals screen lists only what this user may approve', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
    inSchool($school, fn () => SchoolModule::query()->updateOrCreate(['module_key' => 'fees'], ['enabled_at' => now()]));
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $dawa = FeeEnrolments::enrol($section, 'Dawa');
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    $principal = FeeConcessions::userWith($school, Role::Principal);

    // Pema's by the accountant; Karma's by the one who is both accountant and principal; Dawa's already decided.
    ActsInSchool::signedIn($school, $accountant);
    FeeConcessions::propose($pema);
    FeeConcessions::approve($school, FeeConcessions::propose($dawa), $principal, $accountant);
    ActsInSchool::signedIn($school, $both);
    FeeConcessions::propose($karma, '0.5', type: 'Staff child');

    // The other principal: both waiting ones.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(Approvals::class)->assertSee('Pema Dorji')->assertSee('Karma Dorji')->assertDontSee('Dawa Dorji')
        ->assertSee('Scholarship, 25% of Tuition')->assertSee('Staff child, 50% of Tuition');

    // The one who is both: Pema's, never their own Karma's.
    ActsInSchool::signedIn($school, $both);
    Livewire::test(Approvals::class)->assertSee('Pema Dorji')->assertDontSee('Karma Dorji');

    // By permission: the principal opens it; the accountant, the school admin, a facilitator and support do not.
    ActsInSchool::none();
    http()->actingAs($principal)->get("/s/{$school->slug}/fees/approvals")->assertOk()->assertSee(__('fees.approvals.title'));
    foreach ([Role::Accountant, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($school, $role))->get("/s/{$school->slug}/fees/approvals")->assertForbidden();
    }
});

it('approves and rejects with a reason from the screen', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $approve = FeeConcessions::propose($pema);
    $reject = FeeConcessions::propose($karma, type: 'Hardship');

    ActsInSchool::signedIn($school, $principal);
    $screen = Livewire::test(Approvals::class);
    $screen->call('askRowAction', 'approve', $approve->id)->call('confirmRowAction');
    $screen->assertHasNoErrors();
    // A rejection needs its reason.
    $screen->call('askRowAction', 'reject', $reject->id)->call('confirmRowAction');
    $screen->assertHasErrors('reason');
    $screen->set('reason', 'Not eligible this year')->call('confirmRowAction');
    $screen->assertHasNoErrors();
    $screen->assertDontSee('Pema Dorji')->assertDontSee('Karma Dorji')->assertSee(__('ui.table.empty_title'));

    expect($approve->fresh()?->only(['status', 'decision', 'decided_by_user_id']))->toEqual(['status' => ConcessionStatus::Approved, 'decision' => ApprovalDecision::Approved, 'decided_by_user_id' => $principal->id])
        ->and($reject->fresh()?->only(['status', 'decision_reason']))->toEqual(['status' => ConcessionStatus::Rejected, 'decision_reason' => 'Not eligible this year']);

    // A decided one is off the list: deciding it again finds no row.
    Livewire::test(Approvals::class)->call('runRowAction', 'approve', $approve->id)->assertNotFound();
});

it('proposes a concession from the screen and lists it with its status', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    ActsInSchool::signedIn($school, $accountant);

    $form = Livewire::test(ConcessionForm::class)
        ->set('enrolment', $pema->id)
        ->set('type', FeeConcessionType::query()->where('name', 'Sibling')->sole()->id)
        ->set('percent', '150')->set('fromMonth', '2026-04-01')->set('reason', 'Two siblings at the school');
    $form->call('save')->assertHasErrors('percent');
    $form->set('method', 'fixed_per_month')->set('amount', '1,500')->call('save');
    $form->assertHasNoErrors();
    $form->assertRedirect(route('fees.concessions', ['school' => $school]));

    $concession = FeeConcession::query()->sole();
    expect($concession->only(['fee_head_id', 'status', 'submitted_by_user_id']))->toEqual(['fee_head_id' => FeeDues::head('TUI')->id, 'status' => ConcessionStatus::Submitted, 'submitted_by_user_id' => $accountant->id])
        ->and($concession->amount?->format())->toBe('Nu. 1,500.00');

    Livewire::test(Concessions::class)->assertSee('Pema Dorji')->assertSee('Sibling, Nu. 1,500.00 a month of Tuition')
        ->assertSee('From April 2026')->assertSee(__('fees.concessions.status_submitted'));
});

it('ends an approved concession from the list, at one of its months or before it starts', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $principal = FeeConcessions::userWith($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);
    $scholarship = FeeConcessions::approve($school, FeeConcessions::propose($pema, from: '2026-04-01'), $principal, $accountant);
    $mistake = FeeConcessions::approve($school, FeeConcessions::propose($karma, from: '2026-05-01'), $principal, $accountant);
    $waiting = FeeConcessions::propose($karma, '0.5', type: 'Hardship');

    // End is offered on an approved one only; it opens the end form.
    Livewire::test(Concessions::class)->call('askRowAction', 'end', $scholarship->id)
        ->assertRedirect(route('fees.concessions.end', ['school' => $school, 'concession' => $scholarship]));
    Livewire::test(Concessions::class)->call('runRowAction', 'end', $waiting->id)->assertForbidden();

    // Its own months only (March, before it starts, is not one), and a reason.
    $form = Livewire::test(ConcessionEnd::class, ['concession' => $scholarship])
        ->assertSee('April 2026')->assertSee('February 2027')->assertDontSee('March 2026')
        ->set('lastMonth', '2026-03-01')->set('reason', 'Scholarship withdrawn');
    $form->call('save')->assertHasErrors('lastMonth');
    $form->set('lastMonth', '2026-06-01')->call('save');
    $form->assertRedirect(route('fees.concessions', ['school' => $school]));
    expect($scholarship->fresh()?->only(['status', 'to_month']))->toEqual(['status' => ConcessionStatus::Ended, 'to_month' => CarbonImmutable::parse('2026-06-01')]);

    // Before it starts: ended, and listed as never applied.
    $end = Livewire::test(ConcessionEnd::class, ['concession' => $mistake])->set('lastMonth', ConcessionEnd::BEFORE_START);
    $end->call('save')->assertHasErrors('reason');
    $end->set('reason', 'Approved by mistake')->call('save');
    $end->assertHasNoErrors();
    expect($mistake->fresh()?->to_month?->toDateString())->toBe('2026-04-01');
    Livewire::test(Concessions::class)->assertSee(__('fees.concessions.never_applied'));

    // One a charge already carries cannot be ended before it starts: the form leaves that choice out.
    $applied = FeeConcessions::approve($school, FeeConcessions::propose($pema, '0.1', type: 'Sibling'), $principal, $accountant);
    FeeDues::generate($pema, '2026-04-05');
    Livewire::test(ConcessionEnd::class, ['concession' => $applied])->assertSee('April 2026')->assertDontSee(__('fees.concessions.before_start'));

    // A waiting one has no form.
    Livewire::test(ConcessionEnd::class, ['concession' => $waiting])->assertSee(__('fees.concessions.not_endable'))->assertDontSee(__('fees.concessions.last_month'));
});

it('says when a concession starts inside one of the student\'s instalments', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    ActsInSchool::signedIn($school, $accountant);
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));

    // Half-yearly from March: an April start waits for September's instalment; a September start does not.
    $form = Livewire::test(ConcessionForm::class)->set('enrolment', $pema->id)->set('fromMonth', '2026-04-01');
    $form->assertSee(__('fees.concessions.mid_instalment', ['plan' => __('fees.plan.half_yearly'), 'start' => 'March 2026', 'month' => 'April 2026']));
    $form->set('fromMonth', '2026-09-01')->assertDontSee(__('fees.concessions.mid_instalment', ['plan' => __('fees.plan.half_yearly'), 'start' => 'March 2026', 'month' => 'September 2026']))
        ->assertDontSee('instalment runs from');
});

it('lists the cancellations and write-offs waiting and decides them from their tab', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeCancellations::generateOn($pema, '2026-04-01');
    $march = FeeCancellations::chargeFor($pema, '2026-03-01');
    $april = FeeCancellations::chargeFor($pema, '2026-04-01');
    $cancel = app(CancelCharge::class)->handle($march, null, null, 'Charged twice');
    $writeOff = app(RequestWriteOff::class)->handle($april, Money::ngultrum(4_000), 'The family cannot pay');

    // The maker sees neither (and holds no approve permission: the route refuses).
    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/approvals/adjustments")->assertForbidden();

    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/approvals")->assertOk()->assertSee(__('fees.approvals.tabs.adjustments'));
    ActsInSchool::signedIn($school, $principal);
    $screen = Livewire::test(Adjustments::class)
        ->assertSee('Pema Dorji')->assertSee(__('fees.approvals.asked_cancel', ['amount' => 'Nu. 14,000.00']))->assertSee(__('fees.approvals.asked_write_off', ['amount' => 'Nu. 4,000.00']))
        ->assertSee('Charged twice')->assertSee('The family cannot pay');

    // The cancellation approved (with the warning for its kind), the write-off rejected with a reason.
    $screen->call('askRowAction', 'approve_request', $cancel->id);
    $screen->assertSee(__('fees.approvals.cancellation_warning'));
    $screen->call('confirmRowAction');
    $screen->assertHasNoErrors();
    $screen->call('askRowAction', 'reject_request', $writeOff->id)->call('confirmRowAction');
    $screen->assertHasErrors('reason');
    $screen->set('reason', 'Ask the family first')->call('confirmRowAction');
    $screen->assertHasNoErrors();
    $screen->assertSee(__('ui.table.empty_title'));

    assert($cancel instanceof FeeAdjustmentRequest);
    expect($cancel->fresh()?->status)->toBe(AdjustmentRequestStatus::Approved)
        ->and($writeOff->fresh()?->only(['status', 'decision_reason']))->toEqual(['status' => AdjustmentRequestStatus::Rejected, 'decision_reason' => 'Ask the family first'])
        ->and(Outstanding::of([$march])[$march->id]->format())->toBe('Nu. 0.00');
});
