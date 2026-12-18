<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\ReleaseAllocation;
use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Authorization\Role;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeClaims;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\LivewireHttp;
use Tests\Support\Periods;

/*
 * The Record payment screen (design 7.4): keyboard first, for the 30-second target. Search (name, admission number,
 * a guardian's phone), Enter, the amount prefilled, method, journal number (checked as the field is left), date,
 * deposit account, the allocation shown and editable, Save and print; then a clean form with the search focused
 * and a new form id. A double submit returns the same receipt (design 5.3).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    // The receipt renders after the save; a test of the form does not need its retry run.
    Queue::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** A guardian with $phone (E.164) linked to each of $students. */
function rpsGuardian(string $phone, Student ...$students): Guardian
{
    $guardian = Guardian::factory()->create(['phone' => $phone]);
    foreach ($students as $student) {
        GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $student->id]);
    }

    return $guardian;
}

it('records a payment by keyboard only', function (): void {
    ['pema' => $pema] = FeePayments::school();

    $screen = Livewire::test(Record::class)
        // The search box is focused on open; arrows move the highlight and Enter chooses.
        ->assertSeeHtml('autofocus')
        ->assertSeeHtml('wire:keydown.enter.prevent="chooseHighlighted"')
        ->assertSeeHtml('wire:keydown.arrow-down.prevent="moveHighlight(1)"')
        ->assertSeeHtml('wire:keydown.arrow-up.prevent="moveHighlight(-1)"')
        // The print frame keeps its src across renders (Livewire leaves it alone).
        ->assertSeeHtml('wire:ignore x-ref="printer"')
        ->set('search', 'pema')
        ->assertSee('Pema Dorji')
        ->call('moveHighlight', 1)
        ->call('chooseHighlighted')
        ->assertSet('studentId', $pema->student_id)
        // Prefilled: the overdue and due (her March tuition); the method, the date (today) and the only bank account.
        ->assertSet('amount', '14000.00')
        ->assertSet('method', PaymentMethod::Mbob->value)
        ->assertSet('receivedOn', '2026-11-15')
        ->assertSet('depositAccount', FeePayments::account('1100'))
        ->assertSee('Tuition, March 2026')
        // The journal number, checked as it is left: nothing on it yet.
        ->set('bankRef', 'MB-7001')
        ->call('checkReference');
    $screen->assertHasNoErrors();
    // Save and print is the form's submit: Enter in any field sends it.
    $screen->assertSeeHtml('type="submit"')->call('save');
    $screen->assertHasNoErrors();

    $payment = FeePayment::query()->sole();
    expect($payment->amount->format())->toBe('Nu. 14,000.00')
        ->and($payment->method)->toBe(PaymentMethod::Mbob)
        ->and($payment->bank_ref)->toBe('MB-7001')
        ->and($payment->received_on->toDateString())->toBe('2026-11-15')
        ->and($payment->receipt_no)->toBe('RCT-2026-000001')
        ->and($payment->receipt_file_id)->not->toBeNull()
        ->and((int) FeeAllocation::query()->sum('amount'))->toBe(1_400_000);
    $screen->assertDispatched('receipt-print', url: route('fees.payments.print', ['school' => app(CurrentSchool::class)->require(), 'payment' => $payment->id]));
});

it('the form clears and refocuses after saving', function (): void {
    ['pema' => $pema] = FeePayments::school();

    $screen = Livewire::test(Record::class);
    $firstId = $screen->get('formId');
    $screen->call('choose', $pema->student_id);
    $screen->set('method', PaymentMethod::Cash->value);
    // Cash carries no journal number (C7a): the field is not offered, and only cash on hand takes it.
    $screen->assertDontSeeHtml('id="bankref"');
    $screen->assertSet('depositAccount', FeePayments::account('1010'));
    $screen->set('amount', '500');
    $screen->call('save');
    $screen->assertHasNoErrors();
    $screen->assertDispatched('payment-form-reset');
    $screen->assertSet('search', '');
    $screen->assertSet('studentId', null);
    $screen->assertSet('amount', '');
    $screen->assertSet('bankRef', '');

    expect($screen->get('formId'))->not->toBe($firstId)->and(Str::isUuid($screen->get('formId')))->toBeTrue();
    expect(FeePayment::query()->sole()->method)->toBe(PaymentMethod::Cash);

    // The method remembers the clerk's last choice.
    Livewire::test(Record::class)->assertSet('method', PaymentMethod::Cash->value);
});

it('a double submit on the screen returns the same receipt', function (): void {
    ['pema' => $pema, 'school' => $school, 'accountant' => $accountant] = FeePayments::school();
    ActsInSchool::none();

    $page = http()->actingAs($accountant, 'web')->get("/s/{$school->slug}/fees/payments/record");
    $snapshot = LivewireHttp::nextSnapshot(LivewireHttp::call(LivewireHttp::snapshot($page), 'choose', [$pema->student_id])->assertOk());

    // The same request twice: a double click, or the browser resending it.
    $first = LivewireHttp::call($snapshot, 'save', [], ['bankRef' => 'MB-8001'])->assertOk();
    $second = LivewireHttp::call($snapshot, 'save', [], ['bankRef' => 'MB-8001'])->assertOk();

    $payment = inSchool($school, fn (): FeePayment => FeePayment::query()->sole());
    $url = route('fees.payments.print', ['school' => $school, 'payment' => $payment->id]);
    foreach ([$first, $second] as $response) {
        expect(json_encode($response->json('components.0.effects.dispatches')))->toContain(str_replace('/', '\/', $url));
    }
});

it('shows the first receipt as the journal number field is left', function (): void {
    ['pema' => $pema, 'accountant' => $accountant] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 2_000]], ref: 'MB-1001');

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id);
    // Typed another way: the same number once normalised.
    $screen->set('bankRef', 'mb 1001');
    $screen->call('checkReference');
    $screen->assertHasErrors('bankRef');
    $screen->assertSee('RCT-2026-000001');
    $screen->assertSee('Pema Dorji');
    $screen->assertSee($accountant->display_name);
    // On a cheque the same number only warns.
    $screen->set('method', PaymentMethod::Cheque->value);
    $screen->call('checkReference');
    $screen->assertHasNoErrors();
    $screen->assertSee(__('fees.payment.reference_warning.cheque', ['receipt' => 'RCT-2026-000001', 'date' => '12 Mar 2026', 'students' => 'Pema Dorji', 'amount' => 'Nu. 2,000.00', 'recorder' => $accountant->display_name]));
});

it('warns as the journal number is left that payment proof with it waits in the queue', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $deki = FeeClaims::guardian('Deki Dorji', $pema->student);
    FeePaymentClaim::factory()->create(['student_id' => $pema->student_id, 'sent_by_guardian_id' => $deki->id, 'journal_number' => '77290415', 'journal_key' => '77290415']);

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id);
    $screen->set('bankRef', '7729 0415');
    $screen->call('checkReference');
    // A warning only (review I2, P105): the payment may still be saved.
    $screen->assertHasNoErrors();
    $screen->assertSee(__('fees.payment.reference_warning.claim_waiting'));
    $screen->set('bankRef', '77290416');
    $screen->call('checkReference');
    $screen->assertDontSee(__('fees.payment.reference_warning.claim_waiting'));
});

it('finds a student by a guardian\'s phone in this school only', function (): void {
    ['pema' => $pema, 'section' => $section, 'school' => $school] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    rpsGuardian('+97517111222', $pema->student, $karma->student);
    // Another school's guardian with the same phone, and their child.
    $other = School::query()->whereKeyNot($school->id)->firstOrFail();
    inSchool($other, function (): void {
        rpsGuardian('+97517111222', Student::factory()->create(['first_name' => 'Tashi', 'last_name' => 'Wangmo']));
    });

    $screen = Livewire::test(Record::class);
    $screen->set('search', '17111222');
    $screen->assertSee('Pema Dorji')->assertSee('Karma Dorji');
    $screen->assertDontSee('Tashi Wangmo');
    $screen->set('search', '+975 17 111 222');
    $screen->assertSee('Pema Dorji');
    // By admission number too.
    $screen->set('search', $pema->student->admission_no);
    $screen->assertSee('Pema Dorji')->assertDontSee('Karma Dorji');
    $screen->call('chooseHighlighted');
    // The sibling sharing the guardian is offered below, unticked.
    $screen->assertSet('ticked', []);
    $screen->assertSee(__('fees.payments.record.siblings'));
    $screen->assertSee('Karma Dorji');
});

it('pays two siblings from one amount, the rest to the student first chosen', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    rpsGuardian('+97517111222', $pema->student, $karma->student);

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id);
    $screen->set('ticked', [$karma->student_id]);
    // Karma owes nothing: the amount stays Pema's dues; what is paid over them is held for Pema.
    $screen->assertSet('amount', '14000.00');
    $screen->set('amount', '15000');
    $screen->assertSet("shares.{$pema->student_id}", '15000.00');
    $screen->assertSet("shares.{$karma->student_id}", '0.00');
    // The clerk gives Karma Nu. 1,000 of it: the amount follows the parts.
    $screen->set("shares.{$pema->student_id}", '14000');
    $screen->set("shares.{$karma->student_id}", '1000');
    $screen->assertSet('amount', '15000.00');
    $screen->set('bankRef', 'MB-9001');
    $screen->call('save');
    $screen->assertHasNoErrors();

    $payment = FeePayment::query()->with('lines')->sole();
    expect($payment->lines->mapWithKeys(fn ($line): array => [$line->student_id => $line->amount->format()])->all())
        ->toBe([$pema->student_id => 'Nu. 14,000.00', $karma->student_id => 'Nu. 1,000.00'])
        ->and($screen->get('ticked'))->toBe([]);
});

it('does not save figures changed in the same request as the save, and then saves what it shows', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    rpsGuardian('+97517111222', $pema->student, $karma->student);

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id)->set('ticked', [$karma->student_id])->set('bankRef', 'MB-9500');
    // Cash-like keyboard path: the amount and Karma's part typed, then Enter, all in one request.
    $screen->update(calls: [['method' => 'save', 'params' => [], 'path' => '']], updates: ['amount' => '15000', "shares.{$karma->student_id}" => '1000']);
    expect(FeePayment::query()->count())->toBe(0);
    // A note in the warn style, not an error (C8 re-review N3).
    $screen->assertHasNoErrors();
    $screen->assertSeeHtml('<p class="ui-note ui-note-warn m-0 md:col-span-2" role="status">'.e(__('fees.payments.record.check_amounts')).'</p>');
    $shown = $screen->get('amount');
    expect(is_string($shown))->toBeTrue();
    $shown = is_string($shown) ? $shown : '';

    // Changed again without a save, the figures are what the screen shows: the note goes.
    $screen->set("shares.{$karma->student_id}", '2000')->assertDontSee(__('fees.payments.record.check_amounts'));
    $screen->update(calls: [['method' => 'save', 'params' => [], 'path' => '']], updates: ['amount' => $shown]);
    $screen->assertSee(__('fees.payments.record.check_amounts'));
    // Ticking a student off changes the figures too (simplify #10): the note goes.
    $screen->set('ticked', [])->assertDontSee(__('fees.payments.record.check_amounts'));
    $screen->set('ticked', [$karma->student_id]);
    $shown = $screen->get('amount');
    $shown = is_string($shown) ? $shown : '';

    // Enter again: the figures now on the screen are the ones saved.
    $screen->call('save');
    $screen->assertHasNoErrors();
    $payment = FeePayment::query()->with('lines')->sole();
    expect($payment->amount->formatPlain())->toBe($shown);
});

it('ticking a sibling keeps an amount already typed, and the siblings come before the fields', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-03-01');
    rpsGuardian('+97517111222', $pema->student, $karma->student);

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id)
        // Below the student's charges, before the amount (design 7.4 step 2).
        ->assertSeeHtmlInOrder(['Tuition, March 2026', __('fees.payments.record.siblings'), 'id="amount"']);
    // A parent sends Nu. 20,000 for two children who owe Nu. 14,000 each: the amount typed stays.
    $screen->set('amount', '20000')->set('ticked', [$karma->student_id])
        ->assertSet('amount', '20000')
        ->assertSet("shares.{$pema->student_id}", '14000.00')
        ->assertSet("shares.{$karma->student_id}", '6000.00');
    // Nothing typed yet for a new student: ticking fills in what both owe.
    $screen->call('choose', $pema->student_id)->set('ticked', [$karma->student_id])->assertSet('amount', '28000.00');
});

it('shows a deposit account refusal under its field', function (): void {
    ['pema' => $pema] = FeePayments::school();
    app(AddBankAccount::class)->handle('Bhutan National Bank');

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id)->set('bankRef', 'MB-9600')->call('save')->assertHasErrors('depositAccount');
    $screen->assertHasNoErrors('formError');
});

it('an edited allocation is the split sent, and its refusal shows under it', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $charge = FeeCharge::query()->sole();

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id);
    $screen->assertSet("split.{$pema->student_id}.{$charge->id}", '14000.00');
    $screen->set('bankRef', 'MB-9100');
    $screen->set("split.{$pema->student_id}.{$charge->id}", '20000');
    $screen->call('save');
    $screen->assertHasErrors("split.{$pema->student_id}");
    $screen->assertSee(__('fees.payment.split_over_outstanding'));
    $screen->set("split.{$pema->student_id}.{$charge->id}", '4000');
    $screen->call('save');
    $screen->assertHasNoErrors();

    // Nu. 4,000 on the charge as typed, the other Nu. 10,000 held in advance.
    expect((int) FeeAllocation::query()->sum('amount'))->toBe(400_000);
});

it('keeps the deposit account chosen for the next payment, and ignores keys the form does not have', function (): void {
    ['pema' => $pema, 'section' => $section] = FeePayments::school();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $other = app(AddBankAccount::class)->handle('Bhutan National Bank');

    $screen = Livewire::test(Record::class);
    // Two bank accounts: none is chosen for the clerk until they pick one.
    $screen->assertSet('depositAccount', '')
        ->call('choose', $pema->student_id)
        ->set('depositAccount', $other->id)
        ->set('bankRef', 'MB-9400')
        ->call('save');
    $screen->assertHasNoErrors();
    $screen->assertSet('depositAccount', $other->id)
        ->call('choose', $karma->student_id)
        ->assertSet('depositAccount', $other->id)
        // A part or a split for a student who is not on the form is the browser's mistake: nothing happens.
        ->set('shares.not-a-uuid', '5')
        ->set('split.not-a-uuid.x', '5')
        ->assertSet('splitEdited', [$karma->student_id => false]);
});

it('offers the deposit accounts of the method only', function (): void {
    FeePayments::school();

    $screen = Livewire::test(Record::class);
    $screen->set('method', PaymentMethod::Mbob->value);
    $screen->assertViewHas('accountOptions', fn (array $options): bool => array_keys($options) === [FeePayments::account('1100')]);
    $screen->set('method', PaymentMethod::Cash->value);
    $screen->assertViewHas('accountOptions', fn (array $options): bool => array_keys($options) === [FeePayments::account('1010')]);
    // A remembered account the browser sends that is not a uuid is no account, not an error.
    $screen->set('depositAccount', 'not-a-uuid');
    $screen->assertHasNoErrors();
});

it('offers to post on today\'s date only for a closed month, and shows today\'s closed month over the form', function (): void {
    ['pema' => $pema] = FeePayments::school();
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());

    $screen = Livewire::test(Record::class);
    $screen->assertDontSeeHtml('wire:model="postOnToday"');
    $screen->call('choose', $pema->student_id);
    $screen->set('receivedOn', '2026-03-12');
    $screen->set('bankRef', 'MB-9200');
    $screen->call('save');
    $screen->assertHasErrors('receivedOn');
    $screen->assertSet('offerPostOnToday', true);
    $screen->assertSeeHtml('wire:model="postOnToday"');
    $screen->set('postOnToday', true);
    $screen->call('save');
    $screen->assertHasNoErrors();
    expect(FeePayment::query()->sole()->entry_date->toDateString())->toBe('2026-11-15');

    // Today's month closed too: the ledger's refusal, over the form (not under a field).
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-04-01')->sole());
    foreach (['2026-05-01', '2026-06-01', '2026-07-01', '2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01'] as $month) {
        Periods::close(FiscalPeriod::query()->where('starts_on', $month)->sole());
    }
    $screen->call('choose', $pema->student_id)
        // Nothing is owed now: the amount is typed (it is held in advance).
        ->set('amount', '100')
        ->set('receivedOn', '2026-03-13')
        ->set('bankRef', 'MB-9201')
        ->call('save')
        ->set('postOnToday', true)
        ->call('save')
        ->assertHasErrors('formError');
    $screen->assertSee(__('ledger.period_closed'));
});

it('says a date with no month in the books is not yet in them, not that it is closed', function (): void {
    ['pema' => $pema] = FeePayments::school();
    // The books run to December 2027; nobody has made 2028 yet.
    Carbon::setTestNow('2028-01-02 10:00:00');

    $screen = Livewire::test(Record::class);
    $screen->call('choose', $pema->student_id);
    $screen->set('bankRef', 'MB-9300');
    $screen->call('save');
    $screen->assertHasErrors('receivedOn');
    $screen->assertSee(__('fees.payment.period_missing'));
    $screen->assertDontSee(__('fees.payment.period_closed'));
    $screen->assertSet('offerPostOnToday', false);
});

it('refuses the screen without fees.payment.record', function (): void {
    ['school' => $school] = FeePayments::school();
    $url = "/s/{$school->slug}/fees/payments/record";
    $users = [];
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        $users[] = ActsInSchool::userWithRole($school, $role);
    }
    ActsInSchool::none();

    foreach ($users as $user) {
        http()->actingAs($user, 'web')->get($url)->assertForbidden();
    }
    $support = ActsInSchool::asSupport($school);
    ActsInSchool::none();
    http()->actingAs($support, 'web')->get($url)->assertForbidden();

    ActsInSchool::signedIn($school, $users[0]);
    Livewire::test(Record::class)->assertForbidden();
});

it('says what the student already holds in advance beside what is owed (review I1)', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $screen = Livewire::test(Record::class)->call('choose', $pema->student_id);
    $screen->assertDontSee('in advance already');

    // March paid, then its allocation released: Nu. 14,000 owed, and Nu. 14,000 held the clerk can apply instead.
    FeePayments::record([[$pema->student_id, 14_000]]);
    app(ReleaseAllocation::class)->handle(FeeAllocation::query()->sole(), 'Paid for the wrong month');

    Livewire::test(Record::class)->call('choose', $pema->student_id)
        ->assertSee('Owed: Nu. 14,000.00')
        ->assertSee('Holds Nu. 14,000.00 in advance already');
});
