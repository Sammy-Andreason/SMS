<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\PartyRef;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Payables\Actions\ArchiveSupplier;
use App\Modules\Payables\Actions\RestoreSupplier;
use App\Modules\Payables\Actions\SaveSupplier;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\Payables\Livewire\Suppliers\Form as SupplierForm;
use App\Modules\Payables\Livewire\Suppliers\Index as SupplierIndex;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\Queries\SupplierOptions;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Actions\SwitchModule;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\PartyLabels;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\LedgerChart;
use Tests\Support\ManualJournals;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * $school with Books setup complete and Payables switched on by its accountant, who stays signed in.
 *
 * @return array{0: School, 1: User}
 */
function payablesBooks(?School $school = null): array
{
    $school ??= School::factory()->create();
    $accountant = feesBooksOf($school);
    app(SwitchPayablesOn::class)->handle();

    return [$school, $accountant];
}

/** @param  array<string, mixed>  $input */
function supplier(array $input = [], ?Supplier $supplier = null): Supplier
{
    return app(SaveSupplier::class)->handle($supplier, [...($supplier === null ? ['name' => 'Druk Stationers'] : []), ...$input]);
}

it('supplier bank details are encrypted', function (): void {
    [$school] = payablesBooks();

    $druk = supplier(['bank_name' => 'Bank of Bhutan', 'bank_account_no' => '200123456789']);

    $stored = implode('', dbStrings('select bank_account_no from suppliers where id = ?', [$druk->id]));
    expect($stored)->not->toBe('')
        ->and($stored)->not->toContain('200123456789')
        ->and($druk->fresh()?->bank_account_no)->toBe('200123456789');

    // The audit row redacts it, on the way in and on a change (both sides).
    supplier(['bank_account_no' => '200987654321'], $druk);
    $audit = implode("\n", auditTextIn($school, $druk->id));
    expect($audit)->not->toContain('200123456789')
        ->and($audit)->not->toContain('200987654321')
        ->and(substr_count($audit, '[redacted]'))->toBe(3)
        ->and($audit)->toContain('Bank of Bhutan');

    // Beside it, the last four digits for display (plan: account_no_last4), in clear; the audit may show them.
    expect($druk->fresh()?->account_no_last4)->toBe('4321');

    // Left out or blank, the number is kept; only the explicit clear removes it (and its last four).
    supplier(['bank_account_no' => '  ', 'bank_name' => 'BNB'], $druk);
    expect([$druk->fresh()?->bank_account_no, $druk->fresh()?->account_no_last4])->toBe(['200987654321', '4321']);
    supplier(['bank_account_no_clear' => true], $druk);
    expect([$druk->fresh()?->bank_account_no, $druk->fresh()?->account_no_last4])->toBe([null, null])
        ->and(refusedWith(fn () => supplier(['bank_account_no_clear' => 'yes'], $druk)))->toBe('bank_account_no_clear|payables.supplier.clear_invalid');
});

it('an archived supplier is not offered', function (): void {
    payablesBooks();
    $druk = supplier();
    $tashi = supplier(['name' => 'Tashi Hardware']);

    app(ArchiveSupplier::class)->handle($druk, 'Closed down');

    expect(app(SupplierOptions::class)->live())->toBe([$tashi->id => 'Tashi Hardware'])
        ->and(Supplier::query()->live()->pluck('id')->all())->toBe([$tashi->id])
        ->and($druk->fresh()?->archived_at)->not->toBeNull();

    // Archived again from a copy read before the first archive (two clicks at once): the first date stays (review M4).
    $stale = Supplier::query()->whereKey($tashi->id)->sole();
    $first = app(ArchiveSupplier::class)->handle($tashi)->archived_at?->toIso8601String();
    Carbon::setTestNow('2026-11-15 11:00:00');
    app(ArchiveSupplier::class)->handle($stale);
    expect($tashi->fresh()?->archived_at?->toIso8601String())->toBe($first);
    app(RestoreSupplier::class)->handle($tashi);

    app(RestoreSupplier::class)->handle($druk);
    expect(app(SupplierOptions::class)->live())->toBe([$druk->id => 'Druk Stationers', $tashi->id => 'Tashi Hardware']);
});

it('two suppliers cannot share a name', function (): void {
    [$school] = payablesBooks();
    $druk = supplier();

    $tashi = supplier(['name' => 'Tashi Hardware']);

    // Neither a new supplier nor a renamed one takes a name in use (typed with spaces round it too).
    expect(refusedWith(fn () => supplier(['name' => '  Druk Stationers '])))->toBe('name|payables.supplier.name_taken')
        ->and(refusedWith(fn () => supplier(['name' => 'Druk Stationers'], $tashi)))->toBe('name|payables.supplier.name_taken')
        ->and($tashi->fresh()?->name)->toBe('Tashi Hardware')
        ->and(Supplier::query()->count())->toBe(2);
    supplier(['name' => 'Druk Stationers'], $druk);

    // Another school may have its own supplier of that name.
    payablesBooks();
    expect(supplier(['name' => 'Tashi Hardware'])->exists)->toBeTrue()
        ->and(inSchool($school, fn (): int => Supplier::query()->count()))->toBe(2);
});

it('checks what is typed for a supplier', function (): void {
    payablesBooks();
    $stationery = LedgerChart::account('5120')->id;

    expect(refusedWith(fn () => supplier(['name' => ' '])))->toBe('name|payables.supplier.name_required')
        ->and(refusedWith(fn () => supplier(['email' => 'not an email'])))->toBe('email|payables.supplier.email_invalid')
        ->and(refusedWith(fn () => supplier(['phone' => '12345'])))->toBe('phone|payables.supplier.phone_invalid')
        ->and(refusedWith(fn () => supplier(['payment_terms_days' => 366])))->toBe('payment_terms_days|payables.supplier.terms_invalid')
        ->and(refusedWith(fn () => supplier(['payment_terms_days' => -1])))->toBe('payment_terms_days|payables.supplier.terms_invalid')
        ->and(refusedWith(fn () => supplier(['payment_terms_days' => '30'])))->toBe('payment_terms_days|payables.supplier.terms_invalid')
        // The default expense account is a live postable expense account of the school's.
        ->and(refusedWith(fn () => supplier(['default_expense_account_id' => LedgerChart::account('2000')->id])))->toBe('default_expense_account_id|payables.supplier.account_invalid')
        ->and(refusedWith(fn () => supplier(['default_expense_account_id' => LedgerChart::account('5100')->id])))->toBe('default_expense_account_id|payables.supplier.account_invalid')
        ->and(refusedWith(fn () => supplier(['default_expense_account_id' => (string) Str::uuid7()])))->toBe('default_expense_account_id|payables.supplier.account_invalid')
        ->and(Supplier::query()->count())->toBe(0);

    $druk = supplier(['tax_no' => ' TPN-1234 ', 'phone' => '17123456', 'email' => ' Orders@Druk.BT ', 'default_expense_account_id' => $stationery, 'payment_terms_days' => 30]);
    expect([$druk->tax_no, $druk->phone, $druk->email, $druk->default_expense_account_id, $druk->payment_terms_days])
        ->toBe(['TPN-1234', '+97517123456', 'orders@druk.bt', $stationery, 30]);

    // A supplier may have a landline (E1 review M3): stored +975 and its seven digits, as a mobile is.
    foreach (['02-322456' => '+9752322456', '+975 8 271234' => '+9758271234', '2322456' => '+9752322456', '77123456' => '+97577123456'] as $typed => $stored) {
        supplier(['phone' => $typed], $druk);
        expect($druk->fresh()?->phone)->toBe($stored);
    }
    expect(refusedWith(fn () => supplier(['phone' => '01-322456'], $druk)))->toBe('phone|payables.supplier.phone_invalid')
        ->and(refusedWith(fn () => supplier(['phone' => '232245'], $druk)))->toBe('phone|payables.supplier.phone_invalid');

    // Blank clears an optional field.
    supplier(['phone' => '', 'default_expense_account_id' => null], $druk);
    expect([$druk->fresh()?->phone, $druk->fresh()?->default_expense_account_id])->toBe([null, null]);
});

it('only payables.supplier.manage keeps suppliers', function (): void {
    [$school] = payablesBooks();
    $druk = supplier();

    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => supplier(['name' => 'Tashi Hardware']))->toThrow(AuthorizationException::class)
            ->and(fn () => app(ArchiveSupplier::class)->handle($druk))->toThrow(AuthorizationException::class);
    }
});

it('archiving and restoring a supplier each check payables.supplier.manage themselves (final review M-4)', function (): void {
    [$school, $accountant] = payablesBooks();
    $druk = supplier();
    $mason = supplier(['name' => 'Mason Traders']);
    app(ArchiveSupplier::class)->handle($mason);

    foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator] as $role) {
        ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, $role));
        expect(fn () => app(ArchiveSupplier::class)->handle($druk))->toThrow(AuthorizationException::class)
            ->and(fn () => app(RestoreSupplier::class)->handle($mason))->toThrow(AuthorizationException::class);
    }

    ActsInSchool::signedIn($school, $accountant);
    expect($druk->fresh()?->archived_at)->toBeNull()
        ->and($mason->fresh()?->archived_at)->not->toBeNull();
});

it('keeps an account a supplier names from being archived', function (): void {
    payablesBooks();
    $druk = supplier(['default_expense_account_id' => LedgerChart::account('5120')->id]);
    app(ArchiveSupplier::class)->handle($druk);

    // Archived or not, the supplier still names it (restoring brings the default back as it was).
    expect(refusedWith(fn () => app(ArchiveAccount::class)->handle(LedgerChart::account('5120'))))->toBe('account|ledger.account.in_use');
    app(ArchiveAccount::class)->handle(LedgerChart::account('5130'));
    expect(LedgerChart::account('5130')->archived_at)->not->toBeNull();
});

it('names suppliers on accounts payable, and a manual journal line takes only one the school has', function (): void {
    [$school, $accountant] = payablesBooks();
    $druk = supplier();
    $line = fn (string $id): array => ManualJournals::line('2000', Side::Credit, 1_000, new PartyRef(PartyKind::Supplier, $id));
    $draft = fn (string $id) => ManualJournals::draft([ManualJournals::line('5120', Side::Debit, 1_000), $line($id)], '2026-11-10', 'Owed to the supplier before the switch-over');

    expect(app(PartyLabels::class)->for('supplier', [$druk->id]))->toBe([$druk->id => 'Druk Stationers'])
        ->and($draft($druk->id)->exists)->toBeTrue()
        // A made-up id, a student's kind of id, and another school's supplier are not suppliers here.
        ->and(refusedWith(fn () => $draft((string) Str::uuid7())))->toBe('lines|ledger.manual.party_unknown')
        ->and(refusedWith(fn () => $draft('not-a-uuid')))->toBe('lines|ledger.manual.party_unknown');

    payablesBooks();
    $theirs = supplier(['name' => 'Their Supplier']);
    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => $draft($theirs->id)))->toBe('lines|ledger.manual.party_unknown');

    // An archived supplier is still named (its old lines keep their name), and still known.
    app(ArchiveSupplier::class)->handle($druk);
    expect(app(PartyLabels::class)->for('supplier', [$druk->id]))->toBe([$druk->id => 'Druk Stationers']);

    // With Payables switched off, no module names suppliers: the line is refused like any unknown party.
    ActsInSchool::setupAdmin($school);
    app(SwitchModule::class)->handle('payables', false);
    ActsInSchool::signedIn($school, $accountant);
    expect(refusedWith(fn () => $draft($druk->id)))->toBe('lines|ledger.manual.party_unknown');
});

it('lists, adds and edits suppliers on their screens', function (): void {
    [$school, $accountant] = payablesBooks();
    $druk = supplier(['phone' => '17123456']);
    $slug = $school->slug;
    ActsInSchool::none();

    foreach (['payables/suppliers', 'payables/suppliers/new', "payables/suppliers/{$druk->id}/edit"] as $page) {
        http()->actingAs($accountant)->get("/s/{$slug}/{$page}")->assertOk();
        foreach ([Role::Principal, Role::SchoolAdmin, Role::Facilitator, Role::Support] as $role) {
            http()->actingAs(ActsInSchool::userWithRole($school, $role))->get("/s/{$slug}/{$page}")->assertForbidden();
        }
    }

    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(SupplierIndex::class)->assertSee('Druk Stationers')->assertSee('+97517123456');

    $saved = Livewire::test(SupplierForm::class)
        ->set('name', 'Tashi Hardware')
        ->set('defaultExpenseAccount', LedgerChart::account('5120')->id)
        ->set('paymentTermsDays', '15')
        ->set('bankAccountNo', '200111222333')
        ->call('save');
    $saved->assertHasNoErrors();
    $saved->assertRedirect();
    $tashi = Supplier::query()->where('name', 'Tashi Hardware')->sole();
    expect([$tashi->payment_terms_days, $tashi->bank_account_no, $tashi->account_no_last4])->toBe([15, '200111222333', '2333']);

    // The number never reaches the browser: the field starts blank, the form and the list show only its end.
    $edit = Livewire::test(SupplierForm::class, ['supplier' => $tashi])->assertSet('bankAccountNo', '')->assertSee(__('payables.suppliers.ending', ['last4' => '2333']));
    expect($edit->html())->not->toContain('200111222333')
        ->and(json_encode($edit->instance()->all()))->not->toContain('200111222333');
    Livewire::test(SupplierIndex::class)->assertSee(__('payables.suppliers.ending', ['last4' => '2333']))->assertDontSee('200111222333');

    // Saved with the field blank, the number stays; ticked "remove", it goes.
    Livewire::test(SupplierForm::class, ['supplier' => $tashi])->set('name', 'Tashi Hardware Ltd')->call('save')->assertHasNoErrors();
    expect($tashi->fresh()?->bank_account_no)->toBe('200111222333');
    Livewire::test(SupplierForm::class, ['supplier' => $tashi])->set('clearBankAccountNo', true)->call('save')->assertHasNoErrors();
    expect([$tashi->fresh()?->bank_account_no, $tashi->fresh()?->account_no_last4])->toBe([null, null]);

    Livewire::test(SupplierForm::class, ['supplier' => $tashi])
        ->set('name', 'Druk Stationers')
        ->call('save')
        ->assertHasErrors(['name']);
    Livewire::test(SupplierForm::class, ['supplier' => $tashi])->set('paymentTermsDays', 'soon')->call('save')->assertHasErrors(['paymentTermsDays']);

    // The record id is locked: a tampered one is refused before anything is saved.
    expect(fn () => Livewire::test(SupplierForm::class, ['supplier' => $tashi])->set('recordId', $druk->id))->toThrow(CannotUpdateLockedPropertyException::class);
});

it('says so after a supplier is archived or restored on the list (live test M9)', function (): void {
    payablesBooks();
    $druk = supplier();

    Livewire::test(SupplierIndex::class)->call('runRowAction', 'archive', $druk->id)->assertSee(__('ui.table.archived'))->assertHasNoErrors();
    expect($druk->refresh()->archived_at)->not->toBeNull();
    Livewire::test(SupplierIndex::class)->set('filterValues.status', 'archived')
        ->call('runRowAction', 'restore', $druk->id)->assertSee(__('ui.table.restored'))->assertHasNoErrors();
    expect($druk->refresh()->archived_at)->toBeNull();
});

it('finds suppliers by name for the party picker: live ones of this school, and none while Payables is off (phase L review I1)', function (): void {
    [$school, $accountant] = payablesBooks();
    $druk = supplier();
    $tashi = supplier(['name' => 'Tashi Hardware']);
    $gone = supplier(['name' => 'Druk Old Stationers']);
    app(ArchiveSupplier::class)->handle($gone);
    payablesBooks();
    supplier(['name' => 'Druk Their Stationers']);
    ActsInSchool::signedIn($school, $accountant);

    expect(app(PartyLabels::class)->search('supplier', 'druk', 10))->toBe([$druk->id => 'Druk Stationers'])
        ->and(app(PartyLabels::class)->search('supplier', 'hard', 10))->toBe([$tashi->id => 'Tashi Hardware'])
        ->and(app(PartyLabels::class)->search('student', 'druk', 10))->toBe([]);

    ActsInSchool::setupAdmin($school);
    app(SwitchModule::class)->handle('payables', false);
    ActsInSchool::signedIn($school, $accountant);
    expect(app(PartyLabels::class)->search('supplier', 'druk', 10))->toBe([]);
});

it('saves a new supplier archived as archived, never a server error (review m2)', function (): void {
    payablesBooks();

    $old = supplier(['name' => 'Old Traders', 'archived' => true]);

    expect($old->archived_at)->not->toBeNull()
        ->and(Supplier::query()->whereKey($old->id)->whereNotNull('archived_at')->exists())->toBeTrue();
});

it('keeps at most the last four of an account number and never more than half of it, and refuses Remove with a new number (review m3, m4)', function (): void {
    payablesBooks();
    $last = fn (string $number): ?string => supplier(['name' => 'Supplier '.$number, 'bank_account_no' => $number])->account_no_last4;

    expect($last('200123456789'))->toBe('6789')
        ->and($last('12345678'))->toBe('5678')
        ->and($last('123456'))->toBe('456')
        ->and($last('12345'))->toBe('45')
        ->and($last('1234'))->toBe('34')
        ->and($last('1'))->toBeNull();

    $druk = supplier(['bank_account_no' => '200123456789']);
    expect(refusedWith(fn () => supplier(['bank_account_no_clear' => true, 'bank_account_no' => '200987654321'], $druk)))->toBe('bank_account_no|payables.supplier.clear_with_number')
        ->and($druk->fresh()?->bank_account_no)->toBe('200123456789')
        // Never serialised with the model (m4): the number stays out of any array or JSON made of a supplier.
        ->and(array_key_exists('bank_account_no', $druk->fresh()?->toArray() ?? []))->toBeFalse()
        ->and((string) json_encode($druk->fresh()))->not->toContain('200123456789');
});
