<?php

declare(strict_types=1);

use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Livewire\Bills\Show as BillShow;
use App\Modules\Payables\Livewire\Payments\Index as PaymentIndex;
use App\Modules\Payables\Livewire\Payments\Pay;
use App\Modules\Payables\Livewire\Payments\Show as PaymentShow;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Ui\SourceLinks;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;

/*
 * The payment screens (design 7.2; plan E3): Pay bills (pick a supplier, its bills with what each owes and when it is
 * due, a tick and an amount each, the method, the account, the reference, tax deducted and the date; Save and print),
 * the payments list, and one payment's page (its voucher, Void). Paying and the list are the accountant's
 * (payables.bill.pay); a payment's page is read by whoever sees the payables books, so the principal voids there after
 * the day (D20); never a facilitator's (Review Focus 10). A supplier's bank account number is never shown whole.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('shows the payment screens to the accountant, a payment to whoever reads the books, and none to a facilitator', function (): void {
    [$a] = twoSchools();
    [, $accountant] = Bills::books($a);
    $druk = Bills::supplier();
    $payment = Bills::pay($druk, [Bills::submitted($druk, 4_500, 'INV-1')->id => 4_500]);
    ActsInSchool::none();

    $paths = ['payables/pay', 'payables/payments', "payables/payments/{$payment->id}"];
    foreach ($paths as $path) {
        http()->actingAs($accountant)->get("/s/{$a->slug}/{$path}")->assertOk();
    }
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        foreach ($paths as $path) {
            $response = http()->actingAs($user)->get("/s/{$a->slug}/{$path}");
            $path === "payables/payments/{$payment->id}" && $role !== Role::Facilitator ? $response->assertOk() : $response->assertForbidden();
        }
    }
});

it('pays two bills with tax deducted from the pay screen, and opens the payment', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = app(SaveSupplier::class)->handle(null, ['name' => 'Druk Stationers', 'payment_terms_days' => 0, 'bank_name' => 'Bank of Bhutan', 'bank_account_no' => '200123456789']);
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $ink = Bills::submitted($druk, 3_000, 'INV-2');
    $tashi = Bills::supplier('Tashi Hardware');
    Bills::submitted($tashi, 2_000, 'T-1');

    $pay = Livewire::test(Pay::class)->set('supplier', $druk->id)
        // Its bills, each with what it owes and when it is due; never the whole account number.
        ->assertSee('INV-1')->assertSee('INV-2')->assertDontSee('T-1')
        ->assertSee('Nu. 4,500.00')->assertSee('ending 6789')->assertDontSee('200123456789');

    // Ticking a bill fills what it owes; the ink is part paid.
    $pay->set("bills.{$paper->id}.pay", true)->assertSet("bills.{$paper->id}.amount", '4,500')
        ->set("bills.{$ink->id}.pay", true)->set("bills.{$ink->id}.amount", '2,000')
        ->set('method', 'bank_transfer')
        ->set('account', LedgerChart::account('1100')->id)
        ->set('reference', 'FT-555')
        ->set('withheld', '130')
        ->set('paidOn', '2026-11-14');
    $pay->assertViewHas('total', 'Nu. 6,370.00');
    $pay->call('save')->assertHasNoErrors();

    $payment = BillPayment::query()->sole();
    $pay->assertRedirect(route('payables.payments.show', ['school' => $a, 'payment' => $payment]));
    expect($payment->amount->format())->toBe('Nu. 6,370.00')
        ->and($payment->withheld_amount->format())->toBe('Nu. 130.00')
        ->and(BillReads::owedBySupplier())->toEqual([$druk->id => Money::ngultrum(1_000), $tashi->id => Money::ngultrum(2_000)])
        ->and(BillReads::owed([$ink->id]))->toEqual([$ink->id => Money::ngultrum(1_000)]);

    // Its page: the voucher number, both bills, the tax deducted, and the supplier's account ending only.
    Livewire::test(PaymentShow::class, ['payment' => $payment])
        ->assertSee($payment->voucher_no)->assertSee('INV-1')->assertSee('INV-2')->assertSee('Nu. 130.00')
        ->assertSee('ending 6789')->assertDontSee('200123456789')
        ->assertSee(__('payables.payments.void'));

    // The payments list, and the bill's page, name it; the journal links to it.
    Livewire::test(PaymentIndex::class)->assertSee($payment->voucher_no)->assertSee('Druk Stationers');
    Livewire::test(BillShow::class, ['bill' => $paper])->assertSee($payment->voucher_no);
    expect(app(SourceLinks::class)->for('payables.bill_payment', $payment->id)['url'] ?? null)->toBe(route('payables.payments.show', ['school' => $a, 'payment' => $payment]));
});

it('says why a payment is refused, under its field', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');

    $pay = fn () => Livewire::test(Pay::class)->set('supplier', $druk->id)->set("bills.{$paper->id}.pay", true)
        ->set('method', 'bank_transfer')->set('account', LedgerChart::account('1100')->id)->set('reference', 'FT-1');
    $pay()->set("bills.{$paper->id}.amount", '5,000')->call('save')->assertHasErrors(['bills']);
    $pay()->set("bills.{$paper->id}.amount", 'abc')->call('save')->assertHasErrors(["bills.{$paper->id}.amount"]);
    $pay()->set('reference', '')->call('save')->assertHasErrors(['reference']);
    $pay()->set('withheld', '4,500')->call('save')->assertHasErrors(['withheld']);
    $pay()->set('paidOn', '2026-11-16')->call('save')->assertHasErrors(['paidOn']);
    Livewire::test(Pay::class)->call('save')->assertHasErrors(['supplier']);
    expect(BillPayment::query()->count())->toBe(0);

    // The form's id cannot be swapped for another payment's.
    expect(fn () => Livewire::test(Pay::class)->set('formId', 'other'))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('voids a payment from its page, and opens its voucher', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $payment = Bills::pay($druk, [$paper->id => 4_500]);

    $page = Livewire::test(PaymentShow::class, ['payment' => $payment]);
    $page->call('openVoucher')->assertRedirect();
    $page->call('askVoid')->set('reason', 'Sent twice')->call('void')->assertHasNoErrors();
    expect($payment->fresh()?->voided_at)->not->toBeNull()
        ->and(BillReads::owed([$paper->id]))->toEqual([$paper->id => Money::ngultrum(4_500)]);
    Livewire::test(PaymentShow::class, ['payment' => $payment])->assertSee('Sent twice')->assertDontSee(__('payables.payments.void'));

    // The next day the accountant no longer sees Void on another payment; the principal does.
    $again = Bills::pay($druk, [$paper->id => 4_500]);
    Carbon::setTestNow('2026-11-16 09:00:00');
    Livewire::test(PaymentShow::class, ['payment' => $again])->assertDontSee(__('payables.payments.void'));
    Livewire::test(PaymentShow::class, ['payment' => $again])->call('askVoid')->assertForbidden();
    Bills::principal($a);
    Livewire::test(PaymentShow::class, ['payment' => $again])->assertSee(__('payables.payments.void'));
});
