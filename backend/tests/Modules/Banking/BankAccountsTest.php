<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\EnsureBankAccounts;
use App\Modules\Banking\Actions\SaveBankAccount;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Livewire\Accounts\Form as AccountForm;
use App\Modules\Banking\Models\BankAccount;
use App\Modules\Ledger\Actions\AddBankAccount;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Banking;
use Tests\Support\LedgerChart;

/*
 * The school's bank accounts' details (design 3.10; plan F1, M12): every bank of the chart (money kind bank) has one
 * details row, made when Banking is switched on and whenever the bank accounts screen opens, named after the account.
 * The account number is encrypted, never shown: its last characters stand in for it, a blank field keeps it, a tick
 * removes it.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

it('every bank made in books setup gets a details row once', function (): void {
    Banking::books();

    $bank = BankAccount::query()->sole();
    expect($bank->ledger_account_id)->toBe(LedgerChart::account('1100')->id)
        ->and($bank->bank_name)->toBe('Bank of Bhutan')
        ->and($bank->parser_key)->toBe('mapped')
        ->and($bank->parser_options)->toBe([])
        ->and($bank->account_no)->toBeNull();

    // Again: nothing new. A bank added to the chart since gets its row.
    app(EnsureBankAccounts::class)->handle();
    expect(BankAccount::query()->count())->toBe(1);
    $added = app(AddBankAccount::class)->handle('Druk PNB savings');
    app(EnsureBankAccounts::class)->handle();
    app(EnsureBankAccounts::class)->handle();
    expect(BankAccount::query()->where('ledger_account_id', $added->id)->sole()->bank_name)->toBe('Druk PNB savings')
        ->and(BankAccount::query()->count())->toBe(2);
});

it('the account number is encrypted', function (): void {
    Banking::books();
    $bank = BankAccount::query()->sole();

    $saved = app(SaveBankAccount::class)->handle($bank, ['bank_name' => 'Bank of Bhutan', 'branch' => 'Thimphu main', 'account_no' => ' 200012345678 ']);

    $stored = DB::table('bank_accounts')->where('id', $bank->id)->value('account_no');
    expect($saved->account_no)->toBe('200012345678')
        ->and($saved->account_no_last4)->toBe('5678')
        ->and($saved->branch)->toBe('Thimphu main')
        ->and(is_string($stored) && ! str_contains($stored, '200012345678'))->toBeTrue()
        ->and(array_key_exists('account_no', $saved->toArray()))->toBeFalse()
        ->and(str_contains((string) json_encode(AuditEvent::query()->where('subject_id', $bank->id)->get()->toArray()), '200012345678'))->toBeFalse();

    // A blank number keeps the one held; a tick removes it; both at once is refused.
    app(SaveBankAccount::class)->handle($saved, ['bank_name' => 'Bank of Bhutan', 'account_no' => '']);
    expect($saved->fresh()?->account_no)->toBe('200012345678')
        ->and(refusedWith(fn () => app(SaveBankAccount::class)->handle($saved, ['account_no' => '1', 'account_no_clear' => true])))->toBe('account_no|banking.account.clear_with_number');
    app(SaveBankAccount::class)->handle($saved, ['account_no_clear' => true]);
    expect($saved->fresh()?->account_no)->toBeNull()
        ->and($saved->fresh()?->account_no_last4)->toBeNull()
        ->and(refusedWith(fn () => app(SaveBankAccount::class)->handle($saved, ['bank_name' => ' '])))->toBe('bank_name|banking.account.bank_name_required');
});

it('is the accountant\'s to change', function (): void {
    [$school] = Banking::books();
    $bank = BankAccount::query()->sole();
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::Principal));

    expect(fn () => app(SaveBankAccount::class)->handle($bank, ['bank_name' => 'Other']))->toThrow(AuthorizationException::class)
        ->and(fn () => app(EnsureBankAccounts::class)->handle())->toThrow(AuthorizationException::class);
});

it('keeps an account a transfer or an adjustment names from being archived, and a bank with details only may go', function (): void {
    Banking::books();
    $spare = app(AddBankAccount::class)->handle('Spare account');
    app(EnsureBankAccounts::class)->handle();
    Banking::transfer('1010', '1100', 10);
    Banking::adjustment(AdjustmentDirection::MoneyOut, 5, '5490');

    foreach (['1010', '1100', '5490'] as $code) {
        expect(refusedWith(fn () => app(ArchiveAccount::class)->handle(LedgerChart::account($code))))->toBe('account|ledger.account.in_use');
    }
    app(ArchiveAccount::class)->handle(LedgerAccount::query()->findOrFail($spare->id));
    expect(LedgerAccount::query()->findOrFail($spare->id)->archived_at)->not->toBeNull();
});

it('a bank added in Books after Banking is on gets its row on first use, without anyone opening the Bank accounts screen', function (): void {
    Banking::books();
    $added = app(AddBankAccount::class)->handle('Druk PNB savings');
    expect(BankAccount::query()->where('ledger_account_id', $added->id)->exists())->toBeFalse();

    // A charge on it is its first use: the details row is made under the adjustment's lock.
    Banking::adjustment(AdjustmentDirection::MoneyOut, 40, bank: $added->code);
    expect(BankAccount::query()->where('ledger_account_id', $added->id)->sole()->bank_name)->toBe('Druk PNB savings');

    // The one way later tasks fetch a bank's row: under lock, made when missing, never for an account that is no bank.
    $other = app(AddBankAccount::class)->handle('BNB current');
    $row = DB::transaction(fn (): BankAccount => app(EnsureBankAccounts::class)->lockOne($other->id));
    expect($row->ledger_account_id)->toBe($other->id)
        ->and(DB::transaction(fn (): BankAccount => app(EnsureBankAccounts::class)->lockOne($other->id))->id)->toBe($row->id)
        ->and(refusedWith(fn () => DB::transaction(fn (): BankAccount => app(EnsureBankAccounts::class)->lockOne(LedgerChart::account('1010')->id))))->toBe('bank_account|banking.account.not_a_bank');
});

it('does not open the details of a bank archived in the chart', function (): void {
    [$school, $accountant] = Banking::books();
    $spare = app(AddBankAccount::class)->handle('Spare account');
    app(EnsureBankAccounts::class)->handle();
    $details = BankAccount::query()->where('ledger_account_id', $spare->id)->sole();
    app(ArchiveAccount::class)->handle(LedgerAccount::query()->findOrFail($spare->id));
    ActsInSchool::none();

    http()->actingAs($accountant)->get("/s/{$school->slug}/banking/accounts/{$details->id}/edit")->assertNotFound();
});

it('refuses the save of a details form opened before its bank was archived in the chart (F1 re-review m3)', function (): void {
    [$school, $accountant] = Banking::books();
    $spare = app(AddBankAccount::class)->handle('Spare account');
    app(EnsureBankAccounts::class)->handle();
    $details = BankAccount::query()->where('ledger_account_id', $spare->id)->sole();
    ActsInSchool::signedIn($school, $accountant);
    $form = Livewire::test(AccountForm::class, ['account' => $details])->set('branch', 'Thimphu');

    app(ArchiveAccount::class)->handle(LedgerAccount::query()->findOrFail($spare->id));
    $form->call('save')->assertNotFound();
    expect($details->refresh()->branch)->toBeNull();
});
