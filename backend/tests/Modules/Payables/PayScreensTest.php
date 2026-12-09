<?php

declare(strict_types=1);

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Payables\Actions\ArchiveSupplier;
use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Actions\StoreVoucher;
use App\Modules\Payables\Actions\VoidBillPayment;
use App\Modules\Payables\Documents\VoucherPdf;
use App\Modules\Payables\Jobs\RenderVoucherJob;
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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\View;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\Periods;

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
    // The voucher opens in a new tab, shown by the browser (live test M6).
    $page->call('openVoucher')->assertDispatched('ui-open-tab', fn (string $name, array $params): bool => is_string($params['url'] ?? null) && str_contains($params['url'], '/files/') && str_contains($params['url'], 'inline=1'));
    $page->assertNoRedirect();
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

it('opens the voucher to print after Save and print, a VOID copy once voided, and stores none for a reader', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $ink = Bills::submitted($druk, 3_000, 'INV-2');

    // Save and print: the payment's page opens its voucher once.
    Livewire::test(Pay::class)->set('supplier', $druk->id)->set("bills.{$paper->id}.pay", true)
        ->set('method', 'bank_transfer')->set('account', LedgerChart::account('1100')->id)->set('reference', 'FT-1')
        ->call('save')->assertHasNoErrors();
    $payment = BillPayment::query()->sole();
    expect(session(PaymentShow::JUST_PAID))->toBe($payment->id);
    Livewire::test(PaymentShow::class, ['payment' => $payment])->assertViewHas('printNow', true);
    session()->forget(PaymentShow::JUST_PAID);
    Livewire::test(PaymentShow::class, ['payment' => $payment])->assertViewHas('printNow', false);

    // The principal opens the stored voucher; the page id cannot be swapped.
    Bills::principal($a);
    Livewire::test(PaymentShow::class, ['payment' => $payment])->call('openVoucher')->assertDispatched('ui-open-tab');
    expect(fn () => Livewire::test(PaymentShow::class, ['payment' => $payment])->set('paymentId', $ink->id))->toThrow(CannotUpdateLockedPropertyException::class);

    // Voided, it opens as a VOID copy, rendered now and never stored.
    app(VoidBillPayment::class)->handle($payment, 'Paid twice');
    Livewire::test(PaymentShow::class, ['payment' => $payment])->call('openVoucher')->assertFileDownloaded($payment->voucher_no.'.pdf');

    // A voucher not stored yet (its render failed) is stored by the accountant or the principal, never by a reader.
    ActsInSchool::signedIn($a, ActsInSchool::accountant($a));
    $disk = config('files.disk');
    Queue::fake();
    config(['filesystems.disks.broken' => ['driver' => 'local', 'root' => '/dev/null/nowhere', 'throw' => false], 'files.disk' => 'broken']);
    $unstored = Bills::pay($druk, [$ink->id => 3_000]);
    config(['files.disk' => $disk]);
    expect($unstored->fresh()?->voucher_file_id)->toBeNull();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    Livewire::test(PaymentShow::class, ['payment' => $unstored])->assertDontSee(__('payables.payments.open_voucher'))->call('openVoucher')->assertNotFound();
    expect($unstored->fresh()?->voucher_file_id)->toBeNull();
    Bills::principal($a);
    Livewire::test(PaymentShow::class, ['payment' => $unstored])->call('openVoucher')->assertDispatched('ui-open-tab');
    expect($unstored->fresh()?->voucher_file_id)->not->toBeNull();
});

it('refuses a bill the pay screen never offered, in words', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    Bills::submitted($druk, 4_500, 'INV-1');

    Livewire::test(Pay::class)->set('supplier', $druk->id)->set('bills.made-up', ['pay' => true, 'amount' => '100'])
        ->set('method', 'bank_transfer')->set('account', LedgerChart::account('1100')->id)->set('reference', 'FT-1')
        ->call('save')->assertHasErrors(['bills']);
    expect(BillPayment::query()->count())->toBe(0);
});

it('after Save and print with the voucher not storable, says it is being prepared and opens it once ready', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $disk = config('files.disk');
    Queue::fake();
    config(['filesystems.disks.broken' => ['driver' => 'local', 'root' => '/dev/null/nowhere', 'throw' => false], 'files.disk' => 'broken']);

    Livewire::test(Pay::class)->set('supplier', $druk->id)->set("bills.{$paper->id}.pay", true)
        ->set('method', 'bank_transfer')->set('account', LedgerChart::account('1100')->id)->set('reference', 'FT-1')
        ->call('save')->assertHasNoErrors();
    $payment = BillPayment::query()->sole();
    expect($payment->voucher_file_id)->toBeNull();

    // The page opens the voucher at once; the disk still fails: no error page, the payment stands, a retry is queued.
    $page = Livewire::test(PaymentShow::class, ['payment' => $payment]);
    $page->assertViewHas('printNow', true);
    $page->call('openVoucher');
    $page->assertOk();
    $page->assertNoRedirect();
    $page->assertSee(__('payables.payments.voucher_preparing'));
    Queue::assertPushed(RenderVoucherJob::class, fn (RenderVoucherJob $job): bool => $job->paymentId === $payment->id);

    // The disk is back: the retry stores it, and Open voucher gives it.
    config(['files.disk' => $disk]);
    (new RenderVoucherJob($payment->id))->handle(app(StoreVoucher::class));
    $page->call('openVoucher')->assertDispatched('ui-open-tab');
    expect($payment->fresh()?->voucher_file_id)->not->toBeNull();
});

it('offers "post on today\'s date instead" after a closed month, and posts on today', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    Carbon::setTestNow('2026-12-10 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    $pay = Livewire::test(Pay::class);
    $pay->set('supplier', $druk->id)->set("bills.{$paper->id}.pay", true)
        ->set('method', 'bank_transfer')->set('account', LedgerChart::account('1100')->id)->set('reference', 'FT-1')->set('paidOn', '2026-11-28');
    $pay->assertDontSee(__('payables.pay.post_on_today'));
    $pay->call('save');
    $pay->assertHasErrors(['paidOn']);
    $pay->assertSet('offerPostOnToday', true);
    $pay->assertSee(__('payables.pay.post_on_today'));
    $pay->set('postOnToday', true);
    $pay->call('save');
    $pay->assertHasNoErrors();

    $payment = BillPayment::query()->sole();
    expect([$payment->paid_on->toDateString(), $payment->entry_date->toDateString()])->toBe(['2026-11-28', '2026-12-10']);
});

it('keeps a payment\'s page from another school, a made-up bill tick from failing, and Void from an archived supplier\'s payment', function (): void {
    [$a, $b] = twoSchools();
    [, $accountant] = Bills::books($a);
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $payment = Bills::pay($druk, [$paper->id => 4_500]);

    // A made-up bill ticked on the pay screen changes nothing and fails nothing.
    Livewire::test(Pay::class)->set('supplier', $druk->id)->set('bills.made-up.pay', true)->assertOk()->assertSet('bills.made-up', null);

    // Archived (paid in full), its payment's page offers no Void.
    app(ArchiveSupplier::class)->handle($druk);
    Livewire::test(PaymentShow::class, ['payment' => $payment])->assertDontSee(__('payables.payments.void'));

    // Another school's accountant: no such payment.
    ActsInSchool::none();
    [, $other] = Bills::books($b);
    ActsInSchool::none();
    http()->actingAs($other)->get("/s/{$b->slug}/payables/payments/{$payment->id}")->assertNotFound();
    http()->actingAs($accountant)->get("/s/{$a->slug}/payables/payments/{$payment->id}")->assertOk();
});

it('drops a bill tick the pay screen never offered, though its key is a real id', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    Bills::submitted($druk, 4_500, 'INV-1');
    // Another supplier's bill: a real id, but not among Druk's owing bills.
    $other = Bills::submitted(Bills::supplier('Tashi Hardware'), 2_000, 'T-1');

    $pay = Livewire::test(Pay::class)->set('supplier', $druk->id)->set("bills.{$other->id}.pay", true);
    $pay->assertOk();
    $pay->assertSet("bills.{$other->id}", null);
    $pay->set('method', 'bank_transfer')->set('account', LedgerChart::account('1100')->id)->set('reference', 'FT-1')->call('save');
    $pay->assertHasErrors(['bills']);
    expect(BillPayment::query()->count())->toBe(0);
});

it('never fails on a hand-made update of the whole bills list, or a plain value under an owing bill (E4 re-review N2)', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    $other = Bills::submitted(Bills::supplier('Tashi Hardware'), 2_000, 'T-1');

    // The whole array at once: another supplier's bill and a broken row are dropped, the owing bill kept.
    $pay = Livewire::test(Pay::class)->set('supplier', $druk->id)
        ->set('bills', [$paper->id => ['pay' => true, 'amount' => '4500'], $other->id => ['pay' => true, 'amount' => '2000'], 'junk' => 'x']);
    $pay->assertOk()->assertSet("bills.{$other->id}", null)->assertSet('bills.junk', null)->assertSet("bills.{$paper->id}.pay", true);

    // A plain value where a row belongs: read as unticked and blank, so nothing is paid and nothing breaks.
    $pay->set("bills.{$paper->id}", 'x')->assertOk()->assertSet("bills.{$paper->id}", ['pay' => false, 'amount' => '']);
    $pay->set('method', 'bank_transfer')->set('account', LedgerChart::account('1100')->id)->set('reference', 'FT-1')->call('save');
    $pay->assertOk()->assertHasErrors(['bills']);
    expect(BillPayment::query()->count())->toBe(0);

    // Ticked again by the screen, it pays.
    $pay->set("bills.{$paper->id}.pay", true)->assertSet("bills.{$paper->id}.amount", '4,500')->call('save')->assertHasNoErrors();
    expect(BillPayment::query()->count())->toBe(1);
});

it('does not say a voucher is being prepared when its payment was voided while it was opened', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    $druk = Bills::supplier();
    $paper = Bills::submitted($druk, 4_500, 'INV-1');
    Queue::fake();
    // Recorded while its voucher could not be stored (the files disk down after the commit).
    $disk = config('files.disk');
    config(['filesystems.disks.broken' => ['driver' => 'local', 'root' => '/dev/null/nowhere', 'throw' => false], 'files.disk' => 'broken']);
    $unstored = Bills::pay($druk, [$paper->id => 4_500]);
    config(['files.disk' => $disk]);
    expect($unstored->fresh()?->voucher_file_id)->toBeNull();
    Queue::fake();

    // While the page renders the voucher to store it, the payment is voided (another tab): the page gives not found.
    $voided = false;
    View::composer(VoucherPdf::VIEW, function () use ($unstored, &$voided): void {
        if (! $voided) {
            $voided = true;
            app(VoidBillPayment::class)->handle($unstored, 'Paid twice');
        }
    });
    Livewire::test(PaymentShow::class, ['payment' => $unstored])->call('openVoucher')->assertNotFound();
    expect($unstored->fresh()?->voided_at)->not->toBeNull()
        ->and($unstored->fresh()?->voucher_file_id)->toBeNull();
    Queue::assertNotPushed(RenderVoucherJob::class);
});
