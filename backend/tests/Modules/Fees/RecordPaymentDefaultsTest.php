<?php

declare(strict_types=1);

use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\PaymentMethod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\FeePayments;

/*
 * Record payment opened from a bank line (plan M4, F3b): Banking's Reconcile screen links here with the line's amount,
 * date, reference and the bank's ledger account id in the query. They are starting values only: the clerk chooses the
 * student and saves; nothing is recorded without that Save, and a value the form would not take is ignored.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
    Queue::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('record payment opens with the amount, date and bank reference of the bank line', function (): void {
    ['pema' => $pema] = FeePayments::school();
    $bank = FeePayments::account('1100');

    $screen = Livewire::withQueryParams(['amount' => '20000.00', 'date' => '2026-11-12', 'reference' => 'MB 99112', 'account' => $bank])
        ->test(Record::class)
        ->assertSet('amount', '20000.00')
        ->assertSet('receivedOn', '2026-11-12')
        ->assertSet('bankRef', 'MB 99112')
        ->assertSet('depositAccount', $bank);
    expect(FeePayment::query()->count())->toBe(0);

    // Choosing the student keeps the bank line's amount (she owes Nu. 14,000; the rest is her advance).
    $screen->call('choose', $pema->student_id)
        ->assertSet('amount', '20000.00')
        ->assertSet('receivedOn', '2026-11-12')
        ->assertSet('bankRef', 'MB 99112');
    expect(FeePayment::query()->count())->toBe(0);

    // Saved only by the clerk's own Save; the next form is a clean one.
    $screen->call('save')->assertHasNoErrors();
    $payment = FeePayment::query()->sole();
    expect($payment->amount->format())->toBe('Nu. 20,000.00')
        ->and($payment->received_on->toDateString())->toBe('2026-11-12')
        ->and($payment->bank_ref)->toBe('MB 99112')
        ->and($payment->deposit_account_id)->toBe($bank);
    $screen->assertSet('bankRef', '')->assertSet('receivedOn', '2026-11-15')->assertSet('amount', '');
});

it('starts on a method that pays into the bank when the clerk last took cash', function (): void {
    ['pema' => $pema] = FeePayments::school();
    FeePayments::record([[$pema->student_id, 1_000]], on: '2026-11-14', method: PaymentMethod::Cash, ref: null);

    Livewire::test(Record::class)->assertSet('method', PaymentMethod::Cash->value);
    Livewire::withQueryParams(['account' => FeePayments::account('1100'), 'reference' => 'TT-55'])
        ->test(Record::class)
        ->assertSet('method', PaymentMethod::Mbob->value)
        ->assertSet('depositAccount', FeePayments::account('1100'))
        ->assertSet('bankRef', 'TT-55');
});

it('ignores a default the form would not take', function (): void {
    FeePayments::school();

    foreach ([FeePayments::account('1020'), (string) Str::uuid7(), 'not an id'] as $account) {
        Livewire::withQueryParams(['amount' => 'lots', 'date' => '2026-02-31', 'reference' => str_repeat('X', 300), 'account' => $account])
            ->test(Record::class)
            ->assertSet('amount', '')
            ->assertSet('receivedOn', '2026-11-15')
            ->assertSet('bankRef', '')
            ->assertSet('depositAccount', FeePayments::account('1100'))
            ->assertHasNoErrors();
    }
    Livewire::withQueryParams(['amount' => '-5.00'])->test(Record::class)->assertSet('amount', '');
});
