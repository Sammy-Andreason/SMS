<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\RenderReceipt;
use App\Modules\Fees\Actions\ReprintReceipt;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Livewire\Payments\Index;
use App\Modules\Fees\Livewire\Payments\Receipt;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use App\Platform\Files\FileStore;
use App\Platform\Files\Models\StoredFile;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;

/*
 * The payments list (design 7.1): every payment, newest first, filtered by date, method, deposit account and clerk,
 * searched by receipt number, journal number or student; a voided one struck through. And one payment's receipt:
 * the stored PDF, Print, and Reprint (audited).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** Voids $payment (VoidPayment), as the clerk who recorded it, the same day. */
function plVoid(FeePayment $payment): void
{
    app(VoidPayment::class)->handle($payment, 'Bounced cheque');
}

it('searches by receipt number and journal number and strikes through voided ones', function (): void {
    ['pema' => $pema, 'section' => $section, 'accountant' => $accountant] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $first = FeePayments::record([[$pema->student_id, 1_000]], on: '2026-03-12', ref: 'MB-1001');
    FeePayments::record([[$karma->student_id, 2_000]], on: '2026-04-02', ref: 'MP-2002', method: PaymentMethod::Mpay);
    FeePayments::record([[$pema->student_id, 300]], on: '2026-04-03', method: PaymentMethod::Cash, ref: null);
    plVoid($first);

    $list = Livewire::test(Index::class);
    $list->assertSeeInOrder(['RCT-2026-000003', 'RCT-2026-000002', 'RCT-2026-000001']);
    $list->assertSeeHtml('line-through');

    // By receipt number; by journal number, typed any way; by student.
    $list->set('search', '000002')->assertSee('RCT-2026-000002')->assertDontSee('RCT-2026-000001')->assertDontSee('RCT-2026-000003');
    $list->set('search', 'mb1001')->assertSee('RCT-2026-000001')->assertDontSee('RCT-2026-000002');
    $list->set('search', 'Karma')->assertSee('RCT-2026-000002')->assertDontSee('RCT-2026-000001');
    $list->set('search', $karma->student->admission_no)->assertSee('RCT-2026-000002')->assertDontSee('RCT-2026-000001');
    $list->set('search', 'Pema Dorji')->assertSee('RCT-2026-000001')->assertSee('RCT-2026-000003')->assertDontSee('RCT-2026-000002');
    $list->set('search', '');

    // Filters: method, deposit account, clerk, dates.
    $list->set('filterValues.method', 'cash')->assertSee('RCT-2026-000003')->assertDontSee('RCT-2026-000002')->set('filterValues.method', '');
    $list->set('filterValues.account', FeePayments::account('1010'))->assertSee('RCT-2026-000003')->assertDontSee('RCT-2026-000001')->set('filterValues.account', '');
    $list->set('from', '2026-04-01')->set('to', '2026-04-02')->assertSee('RCT-2026-000002')->assertDontSee('RCT-2026-000001')->assertDontSee('RCT-2026-000003');
    // A date the browser sends that is not one filters nothing.
    $list->set('from', 'yesterday')->set('to', '')->assertSee('RCT-2026-000001');
    // Their clerk; a clerk who recorded nothing here is no choice, so it filters nothing.
    $list->set('filterValues.clerk', $accountant->id)->assertSee('RCT-2026-000001')->assertSee('RCT-2026-000002');
    $list->set('filterValues.clerk', (string) Str::uuid7())->assertSee('RCT-2026-000001');
});

it('lists this school\'s payments only, for those who may see fee status', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 1_000]]);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    $other = School::query()->whereKeyNot($school->id)->firstOrFail();
    ActsInSchool::none();

    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/payments")->assertOk()->assertSee('RCT-2026-000001');
    http()->actingAs($facilitator, 'web')->get("/s/{$school->slug}/fees/payments")->assertForbidden();
    expect(inSchool($other, fn (): int => FeePayment::query()->count()))->toBe(0);
});

it('shows the receipt, prints it, and reprints it audited', function (): void {
    ['school' => $school, 'pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    ActsInSchool::signedIn($school, $accountant);

    // Before its PDF is stored, the print view comes from the payment's rows.
    $print = "/s/{$school->slug}/fees/payments/{$payment->id}/receipt/print";
    ActsInSchool::none();
    http()->actingAs($accountant, 'web')->get($print)->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertSee('RCT-2026-000001')->assertSee('Ngultrum fourteen thousand only');

    ActsInSchool::signedIn($school, $accountant);
    app(RenderReceipt::class)->handle($payment);
    $stored = StoredFile::query()->findOrFail($payment->refresh()->receipt_file_id);
    $bytes = app(FileStore::class)->contents($stored);
    ActsInSchool::none();

    // Then the stored PDF, inline, byte for byte.
    $response = http()->actingAs($accountant, 'web')->get($print)->assertOk()->assertHeader('Content-Type', 'application/pdf')
        // Framed by the record screen and the receipt page: nothing forbids framing it.
        ->assertHeaderMissing('X-Frame-Options');
    expect($response->getContent())->toBe($bytes);

    // The receipt page: the stored PDF, and Reprint, which is audited.
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/payments/{$payment->id}/receipt")->assertOk()
        ->assertSee('RCT-2026-000001')->assertSee($print)->assertSee(__('fees.payments.receipt.reprint'))
        // The receipt opens in a new tab too, shown by the browser (live test M6).
        ->assertSee(__('fees.payments.receipt.open_tab'))->assertSee('target="_blank"', false);
    ActsInSchool::signedIn($school, $principal);
    $screen = Livewire::test(Receipt::class, ['payment' => $payment]);
    $screen->call('reprint');
    $screen->assertDispatched('receipt-print');
    expect(AuditEvent::query()->where('action', ReprintReceipt::AUDIT)->count())->toBe(1);

    // Another school's payment (here: one this school does not have) is not found.
    $theirs = inSchool(School::query()->whereKeyNot($school->id)->firstOrFail(), fn (): FeePayment => FeePayment::factory()->create());
    ActsInSchool::none();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/payments/{$theirs->id}/receipt")->assertNotFound();
    http()->actingAs($principal, 'web')->get("/s/{$school->slug}/fees/payments/{$theirs->id}/receipt/print")->assertNotFound();
});

it('a reprint of a receipt not stored yet reloads the frame before it prints', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);

    $screen = Livewire::test(Receipt::class, ['payment' => $payment]);
    $screen->call('reprint')->assertDispatched('receipt-print', reload: true);
    // Stored now: the next reprint prints the frame as it is.
    $screen->call('reprint')->assertDispatched('receipt-print', reload: false);
    expect($payment->refresh()->receipt_file_id)->not->toBeNull()
        ->and($school->id)->toBe($payment->school_id);
});

it('refuses a facilitator the receipt, its print route and a reprint', function (): void {
    ['school' => $school, 'pema' => $pema] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);
    $facilitator = ActsInSchool::userWithRole($school, Role::Facilitator);
    ActsInSchool::none();

    http()->actingAs($facilitator, 'web')->get("/s/{$school->slug}/fees/payments/{$payment->id}/receipt")->assertForbidden();
    http()->actingAs($facilitator, 'web')->get("/s/{$school->slug}/fees/payments/{$payment->id}/receipt/print")->assertForbidden();

    ActsInSchool::signedIn($school, $facilitator);
    expect(fn () => app(ReprintReceipt::class)->handle($payment))->toThrow(AuthorizationException::class);
    expect(AuditEvent::query()->where('action', ReprintReceipt::AUDIT)->count())->toBe(0);
});

it('voids a payment from its receipt page, with a reason, for whoever may', function (): void {
    ['school' => $school, 'pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    $payment = FeePayments::record([[$pema->student_id, 14_000]]);

    // The accountant on the day it was recorded: Void asks for a reason first.
    $screen = Livewire::test(Receipt::class, ['payment' => $payment]);
    $screen->assertSee(__('fees.payments.receipt.void'))->call('askVoid')->assertSet('asking', 'void')
        ->assertSee(__('fees.payments.receipt.void_confirm', ['receipt' => 'RCT-2026-000001', 'amount' => 'Nu. 14,000.00']));
    $screen->set('reason', '   ')->call('void')->assertHasErrors(['reason']);
    $screen->assertSet('asking', 'void');
    expect($payment->refresh()->voided_at)->toBeNull();
    $screen->set('reason', 'Entered against the wrong student')->call('void')
        ->assertSet('asking', '')
        ->assertDispatched('receipt-voided', url: route('fees.payments.print', ['school' => $school, 'payment' => $payment]));
    expect($payment->refresh()->void_reason)->toBe('Entered against the wrong student');

    // Voided: the page says when, by whom and why, and offers no second void.
    Livewire::test(Receipt::class, ['payment' => $payment])
        ->assertSee(__('fees.payment.voided_note', ['date' => '15 Nov 2026', 'name' => $accountant->display_name, 'reason' => 'Entered against the wrong student']))
        ->assertDontSee(__('fees.payments.receipt.void_confirm_label'))
        // No stored PDF, but the frame shows the VOID copy, not the print view.
        ->assertDontSee(__('fees.receipt.print_view'))
        ->assertDontSeeHtml('wire:click="askVoid"');

    // The next day only the principal is offered Void; a second void from a stale page is shown over the form.
    $other = FeePayments::record([[$pema->student_id, 100]], ref: 'MB-2');
    Carbon::setTestNow('2026-11-16 10:00:00');
    Livewire::test(Receipt::class, ['payment' => $other])->assertDontSeeHtml('wire:click="askVoid"');
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));
    $stale = Livewire::test(Receipt::class, ['payment' => $other])->assertSeeHtml('wire:click="askVoid"')->call('askVoid')->set('reason', 'Bounced');
    app(VoidPayment::class)->handle($other, 'Bounced');
    $stale->call('void')->assertHasErrors(['formError']);
    $stale->assertSet('asking', '');
});
