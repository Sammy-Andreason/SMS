<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\MarkRefundPaid;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\Livewire\Approvals\Refunds as RefundApprovals;
use App\Modules\Fees\Livewire\Refunds\Index as Refunds;
use App\Modules\Fees\Livewire\Refunds\WriteOffs;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolModule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeDues;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;

/*
 * The refund screens (design 7.1, C10b): the accountant asks for a refund from a payment holding advance on the
 * student's page; the principal decides it on the approvals screen's Refunds tab, never their own; the accountant
 * marks it paid, or voids it, on Refunds and write-offs, which lists the write-off requests too.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('asks for a refund from the student page, which then holds it out of the advance', function (): void {
    ['school' => $school, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    $student = Student::query()->findOrFail($pema->student_id);

    $page = Livewire::test(StudentFees::class, ['student' => $student])->assertSeeHtml("askRefund('{$line->id}')");
    $page->call('askRefund', $line->id);
    $page->assertSet('refundAmount', '6000.00');
    $page->set('refundAmount', '7000')->set('reason', 'Paid twice')->call('confirmRefund');
    $page->assertHasErrors('refundAmount');
    $page->set('refundAmount', '6000')->call('confirmRefund');
    $page->assertHasNoErrors();
    $page->assertSet('asking', '');
    $page->assertSee(__('fees.refund.requested', ['amount' => 'Nu. 6,000.00']));
    // Nothing is left in advance, so no second Request refund.
    $page->assertSee(__('fees.student.advance_total', ['total' => 'Nu. 0.00']))->assertDontSeeHtml("askRefund('{$line->id}')");
    expect(FeeRefund::query()->sole()->only(['status', 'reason']))->toEqual(['status' => RefundStatus::Submitted, 'reason' => 'Paid twice']);

    // Another student's line is not this page's; the principal sees no Request refund.
    $page->call('askRefund', (string) Str::uuid7())->assertNotFound();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    Livewire::test(StudentFees::class, ['student' => $student])->assertDontSeeHtml('askRefund(');
});

it('the principal decides refunds on their tab, never their own', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line] = FeeRefunds::school();
    inSchool($school, fn () => SchoolModule::query()->updateOrCreate(['module_key' => 'fees'], ['enabled_at' => now()]));
    $first = FeeRefunds::request($line, 2_000, 'Paid twice');
    $second = FeeRefunds::request($line, 1_000, 'Overpaid in March');

    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/approvals/refunds")->assertForbidden();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/approvals/refunds")->assertOk()->assertSee(__('fees.approvals.tabs.refunds'));

    ActsInSchool::signedIn($school, $principal);
    $screen = Livewire::test(RefundApprovals::class)->assertSee('Pema Dorji')->assertSee('Nu. 2,000.00')->assertSee('Paid twice')->assertSee('Overpaid in March');
    $screen->call('askRowAction', 'approve_refund', $first->id);
    $screen->assertSee(__('fees.approvals.refund_warning'));
    $screen->call('confirmRowAction')->assertHasNoErrors();
    $screen->call('askRowAction', 'reject_refund', $second->id)->call('confirmRowAction');
    $screen->assertHasErrors('reason');
    $screen->set('reason', 'Keep it for next term')->call('confirmRowAction')->assertHasNoErrors();
    $screen->assertSee(__('ui.table.empty_title'));

    expect($first->refresh()->status)->toBe(RefundStatus::Approved)
        ->and($second->refresh()->only(['status', 'decision_reason']))->toEqual(['status' => RefundStatus::Rejected, 'decision_reason' => 'Keep it for next term'])
        ->and(app(SourceJournals::class)->journal('fees.refund', $first->id, 'paid'))->toBeNull();
});

it('marks an approved refund paid and voids one from Refunds and write-offs', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'pema' => $pema, 'line' => $line] = FeeRefunds::school();
    inSchool($school, fn () => SchoolModule::query()->updateOrCreate(['module_key' => 'fees'], ['enabled_at' => now()]));
    $waiting = FeeRefunds::request($line, 1_000, 'Asked by the family');
    $approved = FeeRefunds::approve($school, FeeRefunds::request($line, 5_000, 'Paid twice'), $principal, $accountant);
    // April charged after (the advance is all asked back, so none is applied to it), and part of it asked to be written off.
    FeeDues::generate($pema, '2026-04-01');
    app(RequestWriteOff::class)->handle(FeeCancellations::chargeFor($pema, '2026-04-01'), Money::ngultrum(4_000), 'The family cannot pay');

    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/refunds")->assertOk()->assertSee(__('fees.refunds.title'));
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/refunds")->assertForbidden();

    ActsInSchool::signedIn($school, $accountant);
    $screen = Livewire::test(Refunds::class)
        ->assertSee(__('fees.refunds.status.submitted'))->assertSee(__('fees.refunds.status.approved'))
        ->assertSeeHtml("askRowAction('mark_paid', '{$approved->id}')")->assertDontSeeHtml("askRowAction('mark_paid', '{$waiting->id}')");
    // The write-off requests, with theirs, on their own tab.
    http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/refunds/write-offs")->assertOk();
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(WriteOffs::class)->assertSee('The family cannot pay')->assertSee('Nu. 4,000.00')->assertSee(__('fees.refunds.writeoff_status.submitted'));

    // Mark paid: the method chooses the accounts it may be paid from; a transfer needs its number.
    $screen->call('askRowAction', 'mark_paid', $approved->id);
    $screen->assertSet('asking', 'pay')->assertSet('payMethod', 'bank_transfer')->assertSet('payAccount', FeePayments::account('1100'))->assertSet('payOn', '2026-11-15');
    $screen->set('payMethod', 'cash')->assertSet('payAccount', FeePayments::account('1010'));
    $screen->set('payMethod', 'bank_transfer')->set('payOn', '2026-11-16')->call('confirmPay');
    $screen->assertHasErrors('payReference');
    $screen->set('payReference', 'TR-5501')->call('confirmPay');
    $screen->assertHasErrors('payOn');
    $screen->set('payOn', '2026-11-15')->call('confirmPay');
    $screen->assertHasNoErrors();
    $screen->assertSet('asking', '');
    $screen->assertSee(__('fees.refunds.paid_now', ['voucher' => 'RF-2026-000001', 'amount' => 'Nu. 5,000.00']));
    expect($approved->refresh()->status)->toBe(RefundStatus::Paid);

    // Void the waiting one, with a reason, in the kit's dialog.
    $screen->call('askRowAction', 'void', $waiting->id)->call('confirmRowAction');
    $screen->assertHasErrors('reason');
    $screen->set('reason', 'The family will keep it as credit')->call('confirmRowAction');
    $screen->assertHasNoErrors();
    expect($waiting->refresh()->status)->toBe(RefundStatus::Void)
        // A confirm with no dialog open does nothing; another school's id is not found.
        ->and(fn () => $screen->call('confirmPay'))->not->toThrow(Throwable::class);
    $screen->call('askRowAction', 'mark_paid', (string) Str::uuid7())->assertNotFound();
});

it('shows a refusal of Mark paid that is not one of its fields, such as a refund voided in another tab', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line] = FeeRefunds::school();
    $approved = FeeRefunds::approve($school, FeeRefunds::request($line), $principal, $accountant);

    $screen = Livewire::test(Refunds::class);
    $screen->call('askRowAction', 'mark_paid', $approved->id)->set('payReference', 'TR-5501');
    // Meanwhile, in another tab, it is voided.
    app(VoidRefund::class)->handle($approved->refresh(), 'Asked by mistake');
    $screen->call('confirmPay');

    // Review M1: the dialog closes and the refusal shows above the table, not behind the dialog.
    $screen->assertSet('asking', '');
    $screen->assertHasErrors('rowAction');
    $screen->assertSee(__('fees.refund.not_approved'));
    expect(app(SourceJournals::class)->journal('fees.refund', $approved->id, 'paid'))->toBeNull();
});

it('shows a refusal above the table with its placeholders filled (C10b re-review N1)', function (): void {
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'line' => $line] = FeeRefunds::school();
    $approved = FeeRefunds::approve($school, FeeRefunds::request($line), $principal, $accountant);
    // A refusal with a placeholder that is none of the dialog's fields.
    app()->instance(MarkRefundPaid::class, new class
    {
        public function handle(): void
        {
            throw new FieldError('refund', 'fees.payments.record.on_charge', ['charge' => 'March tuition', 'owed' => 'Nu. 14,000.00']);
        }
    });

    $screen = Livewire::test(Refunds::class);
    $screen->call('askRowAction', 'mark_paid', $approved->id)->set('payReference', 'TR-5501')->call('confirmPay');

    $screen->assertSet('asking', '');
    $screen->assertHasErrors('rowAction');
    $screen->assertSee('March tuition (owed Nu. 14,000.00)');
});

it('guards both tabs of Refunds and write-offs the same way: by their route alone (C10b re-review N3)', function (): void {
    ['school' => $school] = FeeRefunds::school();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Facilitator));

    http()->get(route('fees.refunds', ['school' => $school]))->assertForbidden();
    http()->get(route('fees.refunds.write-offs', ['school' => $school]))->assertForbidden();
});
