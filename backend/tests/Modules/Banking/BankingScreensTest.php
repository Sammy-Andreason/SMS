<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\SaveBankAccount;
use App\Modules\Banking\Actions\VoidBankAdjustment;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Livewire\Accounts\Form as AccountForm;
use App\Modules\Banking\Livewire\Accounts\Index as AccountIndex;
use App\Modules\Banking\Livewire\Adjustments\Form as AdjustmentForm;
use App\Modules\Banking\Livewire\Adjustments\Index as AdjustmentIndex;
use App\Modules\Banking\Livewire\Start;
use App\Modules\Banking\Livewire\Transfers\Form as TransferForm;
use App\Modules\Banking\Livewire\Transfers\Index as TransferIndex;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Payables\Livewire\PettyCash\Index as PettyCashIndex;
use App\Platform\Authorization\Role;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Ui\SourceLinks;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\Bills;
use Tests\Support\LedgerChart;
use Tests\Support\Periods;
use Tests\Support\PettyCash;

/*
 * The Banking screens (design 7.2 "Bank accounts", "Transfers and bank adjustments"; plan F1): the start page that
 * switches Banking on, the bank accounts' details, the transfer and adjustment forms and their lists with Void. The
 * forms and the details are the accountant's; the lists are read by whoever sees the books, so the principal voids
 * there after the day (D20); never a facilitator's (Review Focus 10). The petty cash float's Top up opens the transfer
 * form with the float and the amount filled.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('the start page opens while banking is off', function (): void {
    [$a] = twoSchools();
    [, $accountant] = Bills::books($a);
    $slug = $a->slug;
    ActsInSchool::none();

    // Only the start page answers while Banking is off (it has no module:banking).
    http()->actingAs($accountant)->get("/s/{$slug}/banking/start")->assertOk()->assertSee(__('banking.start.switch_on'));
    http()->actingAs($accountant)->get("/s/{$slug}/banking/transfers")->assertNotFound();
    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
        http()->actingAs(ActsInSchool::userWithRole($a, $role))->get("/s/{$slug}/banking/start")->assertForbidden();
    }

    ActsInSchool::signedIn($a, $accountant);
    $started = Livewire::test(Start::class)->call('save');
    $started->assertHasNoErrors();
    $started->assertRedirect();
    expect(app(SchoolModules::class)->isOn('banking'))->toBeTrue()
        ->and(BankAccount::query()->count())->toBe(1);
    Livewire::test(Start::class)->assertSee(__('banking.start.on'))->assertSee(route('banking.transfers.create', ['school' => $a]));

    // Switched off by the school admin, it stays off for the accountant (R2).
    ActsInSchool::setupAdmin($a);
    app(SwitchModule::class)->handle('banking', false);
    ActsInSchool::signedIn($a, $accountant);
    Livewire::test(Start::class)->assertSee(__('banking.start.off_hint'));
});

it('a school without books set up is told to finish them first', function (): void {
    [$a] = twoSchools();
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Accountant));

    Livewire::test(Start::class)->assertSee(__('banking.start.books_first'))->call('save')->assertHasErrors();
    expect(app(SchoolModules::class)->isOn('banking'))->toBeFalse();
});

it('shows the forms and the details to the accountant, the lists to whoever reads the books, and none to a facilitator', function (): void {
    [$a] = twoSchools();
    [, $accountant] = Banking::books($a);
    $bank = BankAccount::query()->sole();
    ActsInSchool::none();

    $read = ['banking/transfers', 'banking/adjustments', 'banking/reconcile', "banking/reconcile/{$bank->id}", 'banking/reports', 'banking/reports?report=banking.reconciliation_statement', 'banking/reports?report=banking.unmatched_items'];
    $write = ['banking/accounts', "banking/accounts/{$bank->id}/edit", 'banking/transfers/new', 'banking/adjustments/new'];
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

it('never sends a bank account number to the browser', function (): void {
    [$a, $b] = twoSchools();
    [, $accountant] = Banking::books($a);
    $bank = BankAccount::query()->sole();
    app(SaveBankAccount::class)->handle($bank, ['bank_name' => 'Bank of Bhutan', 'account_no' => '200012345678']);
    ActsInSchool::none();

    foreach (['banking/accounts', "banking/accounts/{$bank->id}/edit"] as $path) {
        http()->actingAs($accountant)->get("/s/{$a->slug}/{$path}")->assertOk()->assertDontSee('200012345678')->assertSee('5678');
    }

    ActsInSchool::signedIn($a, $accountant);
    $form = Livewire::test(AccountForm::class, ['account' => $bank])
        ->assertSet('accountNo', '')
        ->assertSet('accountNoLast4', '5678')
        ->assertDontSee('200012345678')
        ->set('branch', 'Thimphu')
        ->call('save')
        ->assertHasNoErrors();
    expect($bank->fresh()?->account_no)->toBe('200012345678')
        ->and($bank->fresh()?->branch)->toBe('Thimphu');

    Livewire::test(AccountForm::class, ['account' => $bank])->set('accountNo', '9999 0000 11')->call('save')->assertHasNoErrors();
    expect($bank->fresh()?->account_no_last4)->toBe('0 11');
    Livewire::test(AccountForm::class, ['account' => $bank])->set('clearAccountNo', true)->call('save')->assertHasNoErrors();
    expect($bank->fresh()?->account_no)->toBeNull();

    // Another school's accountant: no such bank account.
    ActsInSchool::none();
    [, $other] = Banking::books($b);
    ActsInSchool::none();
    http()->actingAs($other)->get("/s/{$b->slug}/banking/accounts/{$bank->id}/edit")->assertNotFound();
});

it('the accounts screen lists the banks with their endings and links the chart to add one', function (): void {
    [$a] = Banking::books();

    Livewire::test(AccountIndex::class)
        ->assertSee('Bank of Bhutan')
        ->assertSee(route('ledger.accounts', ['school' => $a]));
});

it('records a transfer from its form, then once only, and offers post on today after a closed month', function (): void {
    [$a] = Banking::books();
    // The cash the two transfers bank is in the box first (the cash guard).
    Banking::cashIn(Money::ngultrum(40_005), CarbonImmutable::parse('2026-11-15'));

    $form = Livewire::test(TransferForm::class)
        ->set('from', LedgerChart::account('1010')->id)
        ->set('to', LedgerChart::account('1100')->id)
        ->set('amount', '40,000')
        ->set('reference', 'DEP 42')
        ->set('description', 'Cash banked')
        ->call('save');
    $form->assertHasNoErrors();
    $form->assertRedirect(route('banking.transfers', ['school' => $a]));
    $form->call('save');
    expect(MoneyTransfer::query()->sole()->amount->format())->toBe('Nu. 40,000.00');

    Livewire::test(TransferForm::class)
        ->set('from', LedgerChart::account('1100')->id)->set('to', LedgerChart::account('1100')->id)->set('amount', '5')->set('description', 'x')
        ->call('save')->assertHasErrors(['to']);

    Carbon::setTestNow('2026-12-02 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());
    $late = Livewire::test(TransferForm::class)
        ->set('from', LedgerChart::account('1010')->id)->set('to', LedgerChart::account('1100')->id)->set('amount', '5')->set('description', 'Late')
        ->set('date', '2026-11-30')
        ->call('save');
    $late->assertHasErrors(['date']);
    $late->assertSet('offerPostOnToday', true)->set('postOnToday', true)->call('save')->assertHasNoErrors();
    expect(MoneyTransfer::query()->where('description', 'Late')->sole()->entry_date->toDateString())->toBe('2026-12-02');
});

it('with banking on, petty cash offers Top up, which opens the transfer form with the float and the amount filled', function (): void {
    [$a] = Banking::books();
    PettyCash::fund(10_000);
    PettyCash::spend(1_850);

    $index = Livewire::test(PettyCashIndex::class)->assertViewHas('topUp', 'Nu. 1,850.00')->assertSee(__('payables.petty_cash.top_up'));
    $url = $index->viewData('topUpUrl');
    expect($url)->toBeString();
    $url = is_string($url) ? $url : '';
    expect(str_starts_with($url, route('banking.transfers.create', ['school' => $a]).'?'))->toBeTrue();

    // Through the real URL: the form opens with the float to receive and the amount, the bank to pay from.
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $form = Livewire::withQueryParams($query)->test(TransferForm::class)
        ->assertSet('to', PettyCash::account())
        ->assertSet('amount', '1,850');
    $form->set('from', LedgerChart::account('1100')->id)->set('description', 'Petty cash top-up')->call('save')->assertHasNoErrors();
    expect(PettyCash::balance()->format())->toBe('Nu. 10,000.00');

    // A reader of the books with Banking on who may not record transfers is told who does, with no link.
    PettyCash::spend(500);
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::Principal));
    Livewire::test(PettyCashIndex::class)
        ->assertViewHas('topUpUrl', null)
        ->assertSee(__('payables.petty_cash.top_up_ask'))
        ->assertDontSee(__('payables.petty_cash.top_up_needs_banking'));
});

it('voids a transfer from its list, for whoever may void it now, with a reason', function (): void {
    [$a] = Banking::books();
    $transfer = Banking::transfer('1010', '1100', 1_000);

    $list = Livewire::test(TransferIndex::class)->assertSee('Nu. 1,000.00')->assertSee(__('banking.transfers.void'));
    // The dialog opens about a row; the browser cannot open it about nothing.
    $list->call('askVoid')->assertForbidden();
    $voiding = Livewire::test(TransferIndex::class)->call('askVoidOf', $transfer->id)->assertSet('asking', 'void')->call('void');
    $voiding->assertHasErrors(['reason']);
    $voiding->set('reason', 'Wrong account')->call('void')->assertHasNoErrors();
    expect($transfer->fresh()?->voided_at)->not->toBeNull();

    // The day after, the accountant is offered no Void; the principal is.
    $other = Banking::transfer('1010', '1100', 700);
    Carbon::setTestNow('2026-11-16 10:00:00');
    $list = Livewire::test(TransferIndex::class);
    $list->assertViewHas('rowActions', []);
    $list->call('askVoidOf', $other->id)->assertForbidden();
    Bills::principal($a);
    Livewire::test(TransferIndex::class)->call('askVoidOf', $other->id)->set('reason', 'Bank reversed it')->call('void')->assertHasNoErrors();
    expect($other->fresh()?->voided_at)->not->toBeNull();

    // The school admin reads the list and voids nothing.
    ActsInSchool::signedIn($a, ActsInSchool::userWithRole($a, Role::SchoolAdmin));
    $list = Livewire::test(TransferIndex::class);
    $list->assertViewHas('rowActions', []);
    $list->call('askVoidOf', $other->id)->assertForbidden();
});

it('records and voids a bank adjustment from its screens', function (): void {
    [$a] = Banking::books();

    $saved = Livewire::test(AdjustmentForm::class)
        ->set('bank', LedgerChart::account('1100')->id)
        ->set('direction', 'money_out')
        ->set('amount', '150')
        ->set('description', 'Service charge')
        ->call('save');
    $saved->assertHasNoErrors();
    $saved->assertRedirect(route('banking.adjustments', ['school' => $a]));
    $adjustment = BankAdjustment::query()->sole();
    expect($adjustment->direction)->toBe(AdjustmentDirection::MoneyOut)
        ->and($adjustment->counter_account_id)->toBe(LedgerChart::account('5460')->id);

    Livewire::test(AdjustmentIndex::class)->assertSee('Nu. 150.00')
        ->call('askVoidOf', $adjustment->id)->set('reason', 'Refunded')->call('void')->assertHasNoErrors();
    expect($adjustment->fresh()?->voided_at)->not->toBeNull();
});

it('links a transfer\'s and an adjustment\'s journal to its list, filtered to it', function (): void {
    [$a] = Banking::books();
    $transfer = Banking::transfer('1010', '1100', 1_000);
    $other = Banking::transfer('1010', '1100', 2_222);
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyIn, 1_200);

    $link = app(SourceLinks::class)->for('banking.transfer', $transfer->id);
    expect($link['url'] ?? null)->toBe(route('banking.transfers', ['school' => $a, 'transfer' => $transfer->id]))
        ->and(app(SourceLinks::class)->for('banking.adjustment', $adjustment->id)['url'] ?? null)->toBe(route('banking.adjustments', ['school' => $a, 'adjustment' => $adjustment->id]))
        ->and(app(SourceLinks::class)->for('banking.transfer', 'not-a-uuid'))->toBeNull();

    Livewire::withQueryParams(['transfer' => $transfer->id])->test(TransferIndex::class)
        ->assertSee('Nu. 1,000.00')->assertDontSee('Nu. 2,222.00');
    expect($other->amount->format())->toBe('Nu. 2,222.00');
});

it('refuses a tampered locked id on every Banking screen', function (): void {
    Banking::books();
    $bank = BankAccount::query()->sole();
    $transfer = Banking::transfer('1010', '1100', 1_000);

    expect(fn () => Livewire::test(TransferForm::class)->set('formId', (string) Str::uuid7()))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => Livewire::test(AdjustmentForm::class)->set('formId', (string) Str::uuid7()))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => Livewire::test(AccountForm::class, ['account' => $bank])->set('recordId', (string) Str::uuid7()))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => Livewire::test(AccountForm::class, ['account' => $bank])->set('accountNoLast4', '0000'))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => Livewire::test(TransferIndex::class)->set('askingAbout', $transfer->id))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => Livewire::test(AdjustmentIndex::class)->set('asking', 'void'))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('renders Void as a button for the row, asks with the amount and date, and shows a refusal above the list', function (): void {
    Banking::books();
    $topUp = Banking::transfer('1100', '1020', 1_000, description: 'Petty cash top-up');
    PettyCash::spend(300);

    $list = Livewire::test(TransferIndex::class);
    $list->assertSeeHtml('wire:click="askVoidOf(\''.$topUp->id.'\')"');
    $list->call('askVoidOf', $topUp->id)->assertSee(__('banking.transfers.void_confirm', ['amount' => 'Nu. 1,000.00', 'date' => '15 Nov 2026']));
    $list->set('reason', 'Wrong amount')->call('void');
    $list->assertHasErrors(['formError']);
    $list->assertSet('asking', '')->assertSee(__('banking.transfer.void.float_overdrawn', ['available' => 'Nu. 700.00']));
    expect($topUp->fresh()?->voided_at)->toBeNull();
});

it('fills the transfer form from every default its link may carry', function (): void {
    Banking::books();

    Livewire::withQueryParams([
        'from' => LedgerChart::account('1010')->id, 'to' => LedgerChart::account('1100')->id,
        'amount' => '2,500', 'date' => '2026-11-12', 'reference' => 'DEP 7',
    ])->test(TransferForm::class)
        ->assertSet('from', LedgerChart::account('1010')->id)
        ->assertSet('to', LedgerChart::account('1100')->id)
        ->assertSet('amount', '2,500')
        ->assertSet('date', '2026-11-12')
        ->assertSet('reference', 'DEP 7');

    // With no date in the link the form opens on today.
    Livewire::withQueryParams([])->test(TransferForm::class)->assertSet('date', '2026-11-15');
});

it('lets the accountant void an adjustment on its day and only the principal after, and never a reader', function (): void {
    [$school] = Banking::books();
    $adjustment = Banking::adjustment(AdjustmentDirection::MoneyOut, 150);
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);
    $admin = ActsInSchool::userWithRole($school, Role::SchoolAdmin);

    // A dialog opened by the accountant and confirmed by the school admin is refused (resolved per request).
    ActsInSchool::signedIn($school, $accountant);
    $opened = Livewire::test(AdjustmentIndex::class)->call('askVoidOf', $adjustment->id)->set('reason', 'Refunded');
    ActsInSchool::signedIn($school, $admin);
    $opened->call('void')->assertForbidden();
    expect($adjustment->fresh()?->voided_at)->toBeNull();

    foreach ([Role::SchoolAdmin, Role::Support] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => Banking::adjustment(AdjustmentDirection::MoneyIn, 10))->toThrow(AuthorizationException::class)
            ->and(fn () => app(VoidBankAdjustment::class)->handle($adjustment, 'No'))->toThrow(AuthorizationException::class);
    }

    Carbon::setTestNow('2026-11-16 10:00:00');
    ActsInSchool::signedIn($school, $accountant);
    expect(app(VoidBankAdjustment::class)->allows($adjustment))->toBeFalse()
        ->and(fn () => app(VoidBankAdjustment::class)->handle($adjustment, 'Late'))->toThrow(AuthorizationException::class);
    Bills::principal($school);
    app(VoidBankAdjustment::class)->handle($adjustment, 'Refunded');
    expect($adjustment->fresh()?->voided_at)->not->toBeNull();
});

it('offers post on today on the adjustment form after a closed month, and forgets it when the date changes', function (): void {
    Banking::books();
    Carbon::setTestNow('2026-12-02 10:00:00');
    Periods::close(FiscalPeriod::query()->where('starts_on', '2026-11-01')->sole());

    $form = Livewire::test(AdjustmentForm::class)->set('amount', '150')->set('description', 'Service charge')->set('date', '2026-11-30')->call('save');
    $form->assertHasErrors(['date']);
    $form->assertSet('offerPostOnToday', true)->set('postOnToday', true)->set('date', '2026-11-29')
        ->assertSet('postOnToday', false)->assertSet('offerPostOnToday', false);
    $form->call('save');
    $form->assertHasErrors(['date']);
    $form->set('postOnToday', true)->call('save')->assertHasNoErrors();
    expect(BankAdjustment::query()->sole()->entry_date->toDateString())->toBe('2026-12-02');

    // The transfer form forgets it the same way.
    $transfer = Livewire::test(TransferForm::class)->set('from', LedgerChart::account('1010')->id)->set('to', LedgerChart::account('1100')->id)
        ->set('amount', '5')->set('description', 'Late')->set('date', '2026-11-30')->call('save');
    $transfer->assertSet('offerPostOnToday', true)->set('postOnToday', true)->set('date', '2026-12-01')->assertSet('postOnToday', false);
});

it('pages the transfers list twenty-five at a time, newest first', function (): void {
    Banking::books();
    foreach (range(1, 26) as $n) {
        Banking::transfer('1010', '1100', $n, '2026-11-'.str_pad((string) min($n, 15), 2, '0', STR_PAD_LEFT));
    }

    $list = Livewire::test(TransferIndex::class);
    $list->assertViewHas('more', true)->assertViewHas('rows', fn (array $rows): bool => count($rows) === 25);
    $list->call('nextPage')->assertViewHas('more', false)->assertViewHas('rows', fn (array $rows): bool => count($rows) === 1 && is_array($rows[0]) && $rows[0]['amount'] instanceof Money && $rows[0]['amount']->format() === 'Nu. 1.00');
});
