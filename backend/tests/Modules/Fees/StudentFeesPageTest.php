<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AssignFeeHead;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\People\Livewire\Students\Show as StudentShow;
use App\Modules\People\Models\Student;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;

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

it('a voided payment is struck through and holds nothing in advance', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $standing = FeePayments::record([[$pema->student_id, 20_000]]);
    $voided = FeePayments::record([[$pema->student_id, 5_000]], ref: 'MB-2');
    app(VoidPayment::class)->handle($voided, 'Entered twice');

    http()->get("/s/{$school->slug}/fees/students/{$pema->student_id}")->assertOk()
        ->assertSeeHtmlInOrder(['line-through', $voided->receipt_no, __('fees.student.voided')])
        ->assertSee(__('fees.student.advance_total', ['total' => 'Nu. 6,000.00']))
        ->assertDontSee(__('fees.student.advance_total', ['total' => 'Nu. 11,000.00']));
    expect($standing->voided_at)->toBeNull();
});

it('adds a charge by hand, saying so when the head is charged once', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();

    $screen = Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($pema->student_id)]);
    $screen->assertSee(__('fees.adhoc.add'))->call('addCharge')->assertSet('adding', true)->assertSet('chargeEnrolment', $pema->id)->assertSet('chargeDueOn', '2026-11-15');
    $screen->set('chargeHead', FeeDues::head('DEV')->id)->assertSee(__('fees.adhoc.once_head_note'));
    $screen->set('chargeHead', FeeDues::head('MIS')->id)->assertDontSee(__('fees.adhoc.once_head_note'))
        // The opening balance's head is C15's own: not offered.
        ->assertDontSeeHtml('value="'.FeeHead::query()->where('system_key', FeeHead::OPENING_BALANCE)->sole()->id.'"');

    // Refusals show under their fields.
    $screen->set('chargeAmount', 'abc')->call('saveCharge')->assertHasErrors(['chargeAmount']);
    $screen->set('chargeAmount', '500')->set('chargeDescription', ' ')->call('saveCharge')->assertHasErrors(['chargeDescription']);
    $screen->set('chargeDescription', 'Late fee, October')->set('chargeFrom', '2026-12')->call('saveCharge')->assertHasErrors(['chargeTo']);
    $screen->assertSee(__('fees.adhoc.covers_both'));
    $screen->set('chargeFrom', '')->call('saveCharge')->assertHasNoErrors();
    $screen->assertSet('adding', false)->assertSee(__('fees.adhoc.added', ['description' => 'Late fee, October', 'amount' => 'Nu. 500.00']))
        ->assertSee('Late fee, October');
    expect(FeeCharge::query()->where('source', ChargeSource::AdHoc)->sole()->amount->format())->toBe('Nu. 500.00');

    // The form made the charge's id: the same save sent again (a lost response) is that charge, not a second one.
    $formId = $screen->get('chargeFormId');
    expect(FeeCharge::query()->where('source', ChargeSource::AdHoc)->sole()->id)->toBe($formId);
    $screen->call('saveCharge')->assertHasNoErrors();
    expect(FeeCharge::query()->where('source', ChargeSource::AdHoc)->count())->toBe(1);
    // A new form, a new id.
    $screen->call('addCharge')->assertNotSet('chargeFormId', $formId);

    // Without fees.charge.adjust, no Add charge.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($pema->student_id)])
        ->assertDontSee(__('fees.adhoc.add'))
        ->call('addCharge')->assertForbidden();
});

it('cancels a charge and asks for a write-off from the page, saying what waits for the principal', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'pema' => $pema] = FeeCancellations::school();
    FeeCancellations::generateOn($pema, '2026-03-01');
    FeeDues::generate($pema, '2026-11-15');
    $march = FeeCancellations::chargeFor($pema, '2026-03-01');
    $november = FeeCancellations::chargeFor($pema, '2026-11-01');
    $student = Student::query()->findOrFail($pema->student_id);

    $page = Livewire::test(StudentFees::class, ['student' => $student])->assertSeeHtml("askCancel('{$november->id}')")->assertSeeHtml("askWriteOff('{$march->id}')");

    // November, issued today and unpaid: cancelled at once. A reason is needed; a confirm with no dialog does nothing.
    $page->call('confirmCancel')->assertHasNoErrors();
    $page->call('askCancel', $november->id);
    $page->assertSee(__('fees.cancel.confirm', ['charge' => $november->description, 'owed' => 'Nu. 14,000.00']));
    $page->call('confirmCancel');
    $page->assertHasErrors('reason');
    $page->set('reason', 'Left in October')->call('confirmCancel');
    $page->assertHasNoErrors();
    $page->assertSet('asking', '');
    $page->assertSee(__('fees.cancel.done', ['charge' => $november->description, 'amount' => 'Nu. 14,000.00']));
    expect(Outstanding::of([$november])[$november->id]->format())->toBe('Nu. 0.00');

    // March: a write-off of part of it is asked for; then the page says it waits, and offers neither again.
    $page->call('askWriteOff', $march->id);
    $page->assertSet('writeOffAmount', '14000.00');
    $page->set('writeOffAmount', '20000')->set('reason', 'The family cannot pay')->call('confirmWriteOff');
    $page->assertHasErrors('writeOffAmount');
    $page->set('writeOffAmount', '4000')->call('confirmWriteOff');
    $page->assertHasNoErrors();
    $page->assertSee(__('fees.writeoff.requested', ['charge' => $march->description, 'amount' => 'Nu. 4,000.00']));
    $page->assertSee(__('fees.student.waiting.write_off'));
    $page->assertDontSeeHtml("askWriteOff('{$march->id}')");
    $page->assertDontSeeHtml("askCancel('{$november->id}')");

    // Another student's charge is not this page's.
    $page->call('askCancel', (string) Str::uuid7())->assertNotFound();

    // The principal sees the page, but no Cancel or Write off.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    Livewire::test(StudentFees::class, ['student' => $student])->assertDontSeeHtml('askCancel(')->assertDontSeeHtml('askWriteOff(');
});

it('offers no cancel by month for a charge part cancelled already', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    // Half-yearly set today: the half-years are issued today and cancelled at once.
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    $student = Student::query()->findOrFail($pema->student_id);

    $page = Livewire::test(StudentFees::class, ['student' => $student]);
    $page->call('askCancel', $half->id);
    $page->assertSee('July 2026');

    // Nu. 1,000 of it cancelled: an amount still may be, by month no longer (review C1).
    app(CancelCharge::class)->handle($half, Money::ngultrum(1_000), null, 'Overcharged');
    $page = Livewire::test(StudentFees::class, ['student' => $student]);
    $page->call('askCancel', $half->id);
    $page->assertSee(__('fees.cancel.confirm', ['charge' => $half->description, 'owed' => 'Nu. 83,000.00']));
    $page->assertDontSee('July 2026');
});

it('cancels an amount of a charge from the cancel dialog, also one part cancelled already (carry 3)', function (): void {
    ['pema' => $pema] = FeeCancellations::school();
    app(SetFeePlan::class)->handle($pema, FeePlan::HalfYearly, CarbonImmutable::parse('2026-03-01'));
    $half = FeeCancellations::chargeFor($pema, '2026-03-01');
    $student = Student::query()->findOrFail($pema->student_id);
    app(CancelCharge::class)->handle($half, Money::ngultrum(1_000), null, 'Overcharged');

    $page = Livewire::test(StudentFees::class, ['student' => $student]);
    $page->call('askCancel', $half->id)->assertSeeHtml('cancelAmount');
    // An amount and a month together are refused under the amount; text that is no amount, too.
    $page->set('reason', 'Overcharged again')->set('cancelAmount', 'abc')->call('confirmCancel')->assertHasErrors(['cancelAmount']);
    $page->set('cancelAmount', '90,000')->call('confirmCancel')->assertHasErrors(['cancelAmount']);
    $page->set('cancelAmount', '2,000')->call('confirmCancel')->assertHasNoErrors();

    expect(FeeChargeAdjustment::query()->where('fee_charge_id', $half->id)->orderBy('amount')->get()->map(fn (FeeChargeAdjustment $a): string => $a->amount->format())->all())
        ->toBe(['Nu. 1,000.00', 'Nu. 2,000.00']);
});

it('shows the balance at the top and each charge with its status word', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);
    // Nu. 20,000 on 12 March: March paid, Nu. 6,000 held; April charged and the advance applied to it (part paid,
    // and overdue on 15 November); May charged, nothing paid.
    FeePayments::record([[$pema->student_id, 20_000]]);
    FeeDues::generate($pema, '2026-05-01');

    $page = Livewire::test(StudentFees::class, ['student' => $student])->assertOk()
        ->assertSeeInOrder([__('fees.student.balance.owed'), 'Nu. 22,000.00', __('fees.student.balance.overdue'), 'Nu. 22,000.00', __('fees.student.balance.advance'), 'Nu. 0.00'])
        ->assertSee(__('fees.status.word.paid'))->assertSee(__('fees.status.word.overdue'));

    // A support session sees the same, read only.
    ActsInSchool::asSupport($school);
    Livewire::test(StudentFees::class, ['student' => $student])->assertOk()->assertSee('Nu. 22,000.00');
});

it('offers the buttons the user may use, and the statement as a PDF to all who see the page', function (): void {
    ['school' => $school, 'pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);
    $record = route('fees.payments.record', ['school' => $school]);
    $propose = route('fees.concessions.create', ['school' => $school, 'enrolment' => $pema->id]);

    // The accountant records, adds charges and proposes concessions.
    Livewire::test(StudentFees::class, ['student' => $student])->assertOk()
        ->assertSee($record, false)->assertSee(__('fees.student.record_payment'))
        ->assertSee($propose, false)->assertSee(__('fees.student.propose_concession'))
        ->assertSee(__('fees.adhoc.add'))->assertSee(__('fees.student.statement'));

    // The principal sees the page and the statement, and none of the accountant's buttons.
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    Livewire::test(StudentFees::class, ['student' => $student])->assertOk()
        ->assertDontSee(__('fees.student.record_payment'))->assertDontSee(__('fees.student.propose_concession'))->assertDontSee(__('fees.adhoc.add'))
        ->assertSee(__('fees.student.statement'))
        ->call('statement')->assertFileDownloaded(Str::slug($student->fullName()).'-statement.pdf');

    $event = DB::table('audit_events')->where('action', 'fees.statement.printed')->sole();
    expect($event->subject_id)->toBe($student->id);
    ActsInSchool::signedIn($school, $accountant);
});

it('shows the books\' advance with what is free to use beside it while a refund waits (C12 review I3)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    $student = Student::query()->findOrFail($pema->student_id);
    // Nu. 6,000 held; Nu. 2,000 of it asked back: the books hold Nu. 6,000, Nu. 4,000 is free to use.
    FeeRefunds::request($line, 2_000);

    Livewire::test(StudentFees::class, ['student' => $student])
        ->assertSeeInOrder([__('fees.student.balance.advance'), 'Nu. 6,000.00', __('fees.student.balance.free', ['amount' => 'Nu. 4,000.00'])]);

    // All of it asked back: the books' Nu. 6,000, nothing free.
    FeeRefunds::approve($school, FeeRefunds::request($line->refresh(), 4_000), $principal, $accountant);
    Livewire::test(StudentFees::class, ['student' => $student])
        ->assertSeeInOrder([__('fees.student.balance.advance'), 'Nu. 6,000.00', __('fees.student.balance.free', ['amount' => 'Nu. 0.00'])]);
});

it('prints the statement for the period chosen, refusing a day that is none or a period back to front (C12 review M9)', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $student = Student::query()->findOrFail($pema->student_id);

    $page = Livewire::test(StudentFees::class, ['student' => $student])->assertSee(__('fees.student.statement_from'));
    $page->set('statementFrom', 'soon');
    $page->call('statement');
    $page->assertHasErrors('statementFrom');
    $page->set('statementFrom', '2026-04-01');
    $page->set('statementTo', '2026-03-01');
    $page->call('statement');
    $page->assertHasErrors('statementTo');
    $page->set('statementTo', '2026-04-30');
    $page->call('statement');
    $page->assertHasNoErrors();
    $page->assertFileDownloaded(Str::slug($student->fullName()).'-statement.pdf');

    $after = AuditEvent::query()->where('action', 'fees.statement.printed')->sole()->after;
    expect($after)->toMatchArray(['from' => '2026-04-01', 'to' => '2026-04-30']);
});

it('says on the form that a charge for months takes the student\'s concessions, and what was taken off once it is added (full test walk 2, Major 2)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema] = FeeCancellations::school();
    FeeConcessions::approve($school, FeeConcessions::propose($pema), $principal, $accountant);

    $screen = Livewire::test(StudentFees::class, ['student' => Student::query()->findOrFail($pema->student_id)]);
    $screen->call('addCharge')->assertSee(__('fees.adhoc.covers_hint'));
    expect(__('fees.adhoc.covers_hint'))->toContain('concession');

    $screen->set('chargeHead', FeeDues::head('TUI')->id)->set('chargeAmount', '14,000')->set('chargeDescription', 'Tuition, December 2026')
        ->set('chargeFrom', '2026-12')->set('chargeTo', '2026-12')->call('saveCharge')->assertHasNoErrors();
    $screen->assertSee(__('fees.adhoc.added_conceded', ['description' => 'Tuition, December 2026', 'amount' => 'Nu. 14,000.00', 'concession' => 'Nu. 3,500.00']));

    // The approval's own confirm says how a charge already made comes to carry the concession.
    expect(__('fees.approvals.approve_confirm'))->toContain('charges already made stay as they are')->toContain('add it again');
});
