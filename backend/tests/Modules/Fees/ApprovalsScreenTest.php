<?php

declare(strict_types=1);

use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\Livewire\Approvals\Index as Approvals;
use App\Modules\Fees\Livewire\Concessions\Form as ConcessionForm;
use App\Modules\Fees\Livewire\Concessions\Index as Concessions;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Authorization\Role;
use App\Platform\Settings\Models\SchoolModule;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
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
