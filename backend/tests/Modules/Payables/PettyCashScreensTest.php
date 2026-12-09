<?php

declare(strict_types=1);

use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Payables\Livewire\PettyCash\Count;
use App\Modules\Payables\Livewire\PettyCash\Index;
use App\Modules\Payables\Livewire\PettyCash\Show;
use App\Modules\Payables\Livewire\PettyCash\Voucher;
use App\Modules\Payables\Models\CashCount;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Platform\Authorization\Role;
use App\Platform\Ui\SourceLinks;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\Periods;
use Tests\Support\PettyCash;

/*
 * The petty cash screens (design 7.2 "Petty cash"; plan E4, M6): the float's page (its balance, the float level and
 * what a top-up would be, the vouchers with a running balance, the last count), the voucher form with its receipt, the
 * cash count, and one voucher's page (Void). Recording is the accountant's (payables.pettycash.spend); the float's page
 * and a voucher's page are read by whoever sees the payables books, so the principal voids there after the day (D20);
 * never a facilitator's (Review Focus 10).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('shows the petty cash forms to the accountant, the float and a voucher to whoever reads the books, and none to a facilitator', function (): void {
    [$a] = twoSchools();
    [, $accountant] = Bills::books($a);
    PettyCash::fund(5_000);
    $voucher = PettyCash::spend(850);
    ActsInSchool::none();

    $read = ['payables/petty-cash', "payables/petty-cash/vouchers/{$voucher->id}"];
    $write = ['payables/petty-cash/voucher', 'payables/petty-cash/count'];
    foreach ([...$read, ...$write] as $path) {
        http()->actingAs($accountant)->get("/s/{$a->slug}/{$path}")->assertOk();
    }
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Support, Role::Facilitator] as $role) {
        $user = ActsInSchool::userWithRole($a, $role);
        foreach ([...$read, ...$write] as $path) {
            $response = http()->actingAs($user)->get("/s/{$a->slug}/{$path}");
            in_array($path, $read, true) && $role !== Role::Facilitator ? $response->assertOk() : $response->assertForbidden();
        }
    }
});

it('without banking the screen says a top-up needs banking and offers no link', function (): void {
    Bills::books();
    PettyCash::fund(10_000);
    PettyCash::spend(1_850);

    // The float level is Nu. 10,000 (D41); Nu. 8,150 is left, so a top-up would be Nu. 1,850. Banking is not built: the
    // screen says a top-up is a transfer in Banking and links nowhere.
    Livewire::test(Index::class)
        ->assertViewHas('balance', 'Nu. 8,150.00')
        ->assertViewHas('float', 'Nu. 10,000.00')
        ->assertViewHas('topUp', 'Nu. 1,850.00')
        ->assertViewHas('topUpUrl', null)
        ->assertSee(__('payables.petty_cash.top_up_needs_banking'))
        ->assertDontSee(__('payables.petty_cash.top_up'));

    // At its level (the review's M2) no top-up is due: neither the link nor the note.
    PettyCash::fund(1_850);
    Livewire::test(Index::class)
        ->assertViewHas('topUp', 'Nu. 0.00')
        ->assertViewHas('topUpUrl', null)
        ->assertDontSee(__('payables.petty_cash.top_up_needs_banking'));
});

it('keeps a voucher\'s page from another school, and its receipt and Void from a reader of the books', function (): void {
    [$a, $b] = twoSchools();
    Bills::books($a);
    PettyCash::fund(5_000);
    $voucher = PettyCash::spend(850, receipt: PettyCash::receipt());
    ActsInSchool::none();
    [, $other] = Bills::books($b);
    ActsInSchool::none();

    // Another school's accountant: no such voucher.
    http()->actingAs($other)->get("/s/{$b->slug}/payables/petty-cash/vouchers/{$voucher->id}")->assertNotFound();

    // The school admin reads the page, but cannot open the receipt or ask to void, even by calling the methods.
    foreach ([Role::SchoolAdmin, Role::Support] as $role) {
        ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, $role));
        $page = Livewire::test(Show::class, ['voucher' => $voucher])
            ->assertDontSee(__('payables.petty_cash.open_receipt'))->assertDontSee(__('payables.petty_cash.void'));
        $page->call('openReceipt')->assertForbidden();
        Livewire::test(Show::class, ['voucher' => $voucher])->call('askVoid')->assertForbidden();
    }
    expect($voucher->fresh()?->voided_at)->toBeNull();
});

it('records a voucher with its receipt, shows it with the running balance, and voids it', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    PettyCash::fund(5_000, '2026-11-02');

    $form = Livewire::test(Voucher::class)
        ->assertSet('account', PettyCash::account())
        ->assertSet('spentOn', '2026-11-15')
        ->set('payee', 'Norbu Traders')
        ->set('description', 'Printer paper')
        ->set('expenseAccount', LedgerChart::account('5120')->id)
        ->set('amount', '850')
        ->set('receipt', PettyCash::receipt());
    $form->call('save')->assertHasNoErrors();
    $voucher = PettyCashVoucher::query()->sole();
    $form->assertRedirect(route('payables.petty_cash', ['school' => $a]));
    expect($voucher->receipt_file_id)->not->toBeNull()
        ->and($voucher->amount->format())->toBe('Nu. 850.00');

    // The float's page: the voucher, and the balance after it.
    Livewire::test(Index::class)->assertSee($voucher->voucher_no)->assertSee('Norbu Traders')->assertSee('Nu. 4,150.00');

    // Its page: the receipt, its journal, and Void (the accountant, the same day). The journal links to it.
    $page = Livewire::test(Show::class, ['voucher' => $voucher])->assertSee($voucher->voucher_no)->assertSee('Printer paper')
        ->assertSee(__('payables.petty_cash.open_receipt'))->assertSee(__('payables.petty_cash.void'));
    $page->call('askVoid')->set('reason', 'Bought twice')->call('void')->assertHasNoErrors();
    expect($voucher->fresh()?->voided_at)->not->toBeNull()
        ->and(PettyCash::balance()->format())->toBe('Nu. 5,000.00')
        ->and(app(SourceLinks::class)->for('payables.petty_cash_voucher', $voucher->id)['url'] ?? null)->toBe(route('payables.petty_cash.show', ['school' => $a, 'voucher' => $voucher]));
    Livewire::test(Index::class)->assertSee($voucher->voucher_no)->assertSee('Nu. 5,000.00');
});

it('says why a voucher is refused, under its field, and offers posting on today after a closed month', function (): void {
    Bills::books();
    PettyCash::fund(1_000);
    $form = fn (): Testable => Livewire::test(Voucher::class)->set('payee', 'Norbu Traders')->set('description', 'Printer paper')
        ->set('expenseAccount', LedgerChart::account('5120')->id);

    $form()->set('amount', '2,500')->call('save')->assertHasErrors(['amount']);
    $form()->set('amount', '1,500')->call('save')->assertHasErrors(['amount']);
    $form()->set('amount', 'abc')->call('save')->assertHasErrors(['amount']);
    $form()->set('amount', '100')->set('expenseAccount', LedgerChart::account('4010')->id)->call('save')->assertHasErrors(['expenseAccount']);
    $form()->set('amount', '100')->set('spentOn', '2026-11-20')->call('save')->assertHasErrors(['spentOn']);
    expect(PettyCashVoucher::query()->count())->toBe(0);

    Carbon::setTestNow('2026-12-10 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    $late = $form()->set('amount', '100')->set('spentOn', '2026-11-28')->call('save');
    $late->assertHasErrors(['spentOn']);
    $late->assertSet('offerPostOnToday', true);
    $late->set('postOnToday', true)->call('save');
    $late->assertHasNoErrors();
    expect(PettyCashVoucher::query()->sole()->entry_date->toDateString())->toBe('2026-12-10');
});

it('records a cash count against the ledger, and shows the last count on the float\'s page', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    PettyCash::fund(5_000, '2026-11-02');
    PettyCash::spend(850, '2026-11-10');

    $count = Livewire::test(Count::class)
        ->assertSet('account', PettyCash::account())
        ->assertSet('countedOn', '2026-11-15');
    $count->assertViewHas('ledger', 'Nu. 4,150.00');
    $count->set('counted', '4,100')->set('note', 'Nu. 50 short')->call('save');
    $count->assertHasNoErrors();
    $count->assertRedirect(route('payables.petty_cash', ['school' => $a]));
    $row = CashCount::query()->sole();
    expect($row->counted_amount->format())->toBe('Nu. 4,100.00')
        ->and($row->ledger_amount->format())->toBe('Nu. 4,150.00')
        ->and($row->note)->toBe('Nu. 50 short');
    unset($count);

    Livewire::test(Index::class)->assertSee(__('payables.petty_cash.last_count'))->assertSee('Nu. 4,100.00');
    Livewire::test(Count::class)->set('countedOn', '2026-11-20')->set('counted', '1')->call('save')->assertHasErrors(['countedOn']);
});

it('shows the last count against the books as they were when counted, and says when the books have changed since (live test M15)', function (): void {
    [$a] = twoSchools();
    Bills::books($a);
    PettyCash::fund(5_000, '2026-11-02');
    PettyCash::spend(850, '2026-11-10');
    Livewire::test(Count::class)->set('counted', '4,100')->call('save')->assertHasNoErrors();

    $held = __('payables.petty_cash.last_count_line', ['date' => '15 Nov 2026', 'counted' => 'Nu. 4,100.00', 'ledger' => 'Nu. 4,150.00']);
    Livewire::test(Index::class)->assertSee($held)->assertDontSee(__('payables.petty_cash.last_count_moved'));

    // A top-up the same day moves the books; the count still reads against what they held when it was made.
    PettyCash::fund(350, '2026-11-15');
    Livewire::test(Index::class)->assertSee($held)->assertSee(__('payables.petty_cash.last_count_moved'))
        ->assertDontSee('the books hold Nu. 4,500.00');
});

it('says the school has no petty cash float when no account is one (E4 re-review N5)', function (): void {
    Bills::books();
    LedgerChart::account('1020')->forceFill(['archived_at' => now()])->save();

    Livewire::test(Index::class)->assertOk()->assertSee(__('payables.petty_cash.no_float'))
        ->assertDontSee(__('payables.petty_cash.none_this_month'));
});
