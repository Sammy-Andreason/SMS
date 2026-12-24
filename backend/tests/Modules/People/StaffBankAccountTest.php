<?php

declare(strict_types=1);

use App\Modules\People\Actions\ChangeStaffBankAccount;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Livewire\Staff\BankAccountForm;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffBankAccount;
use App\Modules\People\StaffBank;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\SchoolRoles;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;

/**
 * A staff member's bank account (P3, T8, T9, T10): one of six Bhutan banks, the number stored encrypted with its last
 * four beside it, dated rows as a position's. people.staff.manage and people.staff.private; refused, as a contact
 * change is, on a record that holds a role beyond the actor's.
 */
afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * @param  list<string>  $roles
 */
function bankStaff(School $school, string $name = 'Karma Wangchuk', array $roles = ['facilitator']): Staff
{
    return inSchool($school, fn (): Staff => app(SaveStaff::class)->handle(['name' => $name, 'email' => Str::lower((string) Str::ulid()).'@example.com', 'roles' => $roles]));
}

/**
 * @param  array<string, mixed>  $input
 */
function changeBank(School $school, Staff $staff, array $input): StaffBankAccount
{
    return inSchool($school, fn (): StaffBankAccount => app(ChangeStaffBankAccount::class)->handle($staff, $input));
}

/**
 * @param  array<string, mixed>  $input
 */
function bankError(School $school, Staff $staff, array $input): ?FieldError
{
    try {
        changeBank($school, $staff, $input);
    } catch (FieldError $e) {
        return $e;
    }

    return null;
}

/** Gives the built-in principal role $permissions on top of its own. */
function grantPrincipal(School $school, string ...$permissions): void
{
    inSchool($school, function () use ($permissions): void {
        $role = app(SchoolRoles::class)->builtIn(Role::Principal);
        foreach ($permissions as $permission) {
            SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => $permission]);
        }
    });
}

it('names the six banks', function (): void {
    // Each bank's label, as the form's select offers them.
    expect(StaffBank::options())->toBe([
        'bob' => 'Bank of Bhutan',
        'bnb' => 'Bhutan National Bank',
        'dpnb' => 'Druk PNB Bank',
        'tbank' => 'T Bank',
        'bdbl' => 'Bhutan Development Bank',
        'dkbank' => 'DK Bank',
    ]);
});

it('stores a bank account number encrypted and shows only its last four digits', function (): void {
    [$a] = twoSchools();
    // 1 March in Thimphu (UTC+6) is still 28 February in UTC until 18:00: the school's date counts.
    Carbon::setTestNow('2027-02-28 20:00:00');
    $staff = bankStaff($a);
    ActsInSchool::setupAdmin($a);

    changeBank($a, $staff, ['bank' => 'bnb', 'account_no' => '200123456789', 'effective_from' => '2026-01-01']);
    changeBank($a, $staff, ['bank' => 'bob', 'account_no' => ' 1012 3456 7890 ', 'effective_from' => '2027-03-01']);
    // Dated ahead: in the history, not yet in force.
    changeBank($a, $staff, ['bank' => 'tbank', 'account_no' => '55443322', 'effective_from' => '2027-09-01']);

    // Never in clear in the row; the last four beside it.
    $row = inSchool($a, fn (): array => dbRow('select account_no_encrypted, account_last4 from staff_bank_accounts where staff_id = ? and effective_from = ?', [$staff->id, '2027-03-01']));
    expect($row['account_no_encrypted'])->toBeString()
        ->and((string) json_encode($row))->not->toContain('101234567890')
        ->and($row['account_last4'])->toBe('7890');

    $current = inSchool($a, fn (): ?StaffBankAccount => $staff->currentBankAccount());
    expect($current?->bank)->toBe(StaffBank::BankOfBhutan)
        ->and($current?->account_no_encrypted)->toBe('101234567890')
        ->and($current?->account_last4)->toBe('7890')
        // Never serialised.
        ->and((string) json_encode($current?->toArray()))->not->toContain('101234567890')
        ->and(array_key_exists('account_no_encrypted', $current?->toArray() ?? []))->toBeFalse();

    // Nor in the audit log.
    $audit = inSchool($a, fn (): string => (string) json_encode(dbRows('select before, after from audit_events where subject_type = ?', ['people.staff_bank_account'])));
    expect($audit)->not->toContain('101234567890')->and($audit)->toContain('[redacted]');

    // The page, for a people.staff.private holder: the bank and the last four, newest first; never the number.
    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    http()->actingAs($admin, 'web')->get("/s/{$a->slug}/staff/{$staff->id}")->assertOk()
        ->assertSee(__('people.staff.bank.title'))
        ->assertSee('Bank of Bhutan')
        ->assertSeeInOrder(['T Bank', '•••• 3322', '1 Sep 2027', 'Bank of Bhutan', '•••• 7890', '1 Mar 2027', 'Bhutan National Bank', '•••• 6789', '1 Jan 2026'])
        ->assertSee('href="'.route('people.staff.bank', ['school' => $a, 'staff' => $staff]).'"', false)
        ->assertDontSee('101234567890')
        ->assertDontSee('200123456789');

    // To anyone else, nothing of it: not the section, not the bank, not the last four.
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    http()->actingAs($principal, 'web')->get("/s/{$a->slug}/staff/{$staff->id}")->assertOk()
        ->assertDontSee(__('people.staff.bank.title'))
        ->assertDontSee('Bank of Bhutan')
        ->assertDontSee('•••• 7890')
        ->assertDontSee(route('people.staff.bank', ['school' => $a, 'staff' => $staff]));

    // The form never holds the number: it starts blank, with the bank in force chosen.
    ActsInSchool::setupAdmin($a);
    Livewire::test(BankAccountForm::class, ['staff' => $staff])
        ->assertSet('accountNo', '')
        ->assertSet('bank', 'bob')
        ->assertDontSee('101234567890')
        ->set('bank', 'dkbank')
        ->set('accountNo', '987654321')
        ->set('effectiveFrom', '2027-04-01')
        ->call('save')
        ->assertRedirect(route('people.staff.show', ['school' => $a, 'staff' => $staff]));
    expect(inSchool($a, fn (): int => StaffBankAccount::query()->where('staff_id', $staff->id)->count()))->toBe(4);
});

it('updates the row when the bank account is changed twice on one date, and audits no change when nothing changed', function (): void {
    [$a] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    $staff = bankStaff($a);
    ActsInSchool::setupAdmin($a);

    $first = changeBank($a, $staff, ['bank' => 'bob', 'account_no' => '101234567890', 'effective_from' => '2027-03-10']);
    $count = fn (): int => inSchool($a, fn (): int => count(dbRows('select id from audit_events where subject_id = ?', [$first->id])));
    $audits = $count();

    // The same again: nothing written.
    changeBank($a, $staff, ['bank' => 'bob', 'account_no' => '1012 3456 7890', 'effective_from' => '2027-03-10']);
    expect($count())->toBe($audits);

    $second = changeBank($a, $staff, ['bank' => 'bdbl', 'account_no' => '30001112', 'effective_from' => '2027-03-10']);
    expect($second->id)->toBe($first->id)
        ->and(inSchool($a, fn (): int => StaffBankAccount::query()->where('staff_id', $staff->id)->count()))->toBe(1)
        ->and(inSchool($a, fn (): ?StaffBankAccount => $staff->currentBankAccount())?->account_last4)->toBe('1112')
        ->and($count())->toBe($audits + 1);
});

it('refuses a bank account change without people.staff.private, and on a record stronger than the actor', function (): void {
    [$a] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    // No role: nothing beyond the principal's own.
    $staff = bankStaff($a, 'Karma Wangchuk', []);
    $admin = bankStaff($a, 'Sonam Choden', ['school_admin']);
    $input = ['bank' => 'bob', 'account_no' => '101234567890', 'effective_from' => '2027-03-10'];

    // A principal with people.staff.manage but not people.staff.private: the Action, the form's mount and its save.
    $principal = ActsInSchool::userWithRole($a, Role::Principal);
    grantPrincipal($a, 'people.staff.manage');
    ActsInSchool::signedIn($a, $principal);
    expect(fn () => changeBank($a, $staff, $input))->toThrow(AuthorizationException::class);
    Livewire::test(BankAccountForm::class, ['staff' => $staff])->assertForbidden();
    http()->actingAs($principal, 'web')->get("/s/{$a->slug}/staff/{$staff->id}/bank")->assertForbidden();

    ActsInSchool::setupAdmin($a);
    $mounted = Livewire::test(BankAccountForm::class, ['staff' => $staff])->assertOk()
        ->set('bank', 'bob')->set('accountNo', '101234567890');
    ActsInSchool::signedIn($a, $principal);
    $mounted->call('save')->assertForbidden();

    // people.staff.private without people.staff.manage: refused too.
    $viewer = ActsInSchool::userWithRole($a, Role::Accountant);
    inSchool($a, function (): void {
        SchoolRolePermission::factory()->create(['role_id' => app(SchoolRoles::class)->builtIn(Role::Accountant)->id, 'permission' => 'people.staff.private']);
    });
    ActsInSchool::signedIn($a, $viewer);
    expect(fn () => changeBank($a, $staff, $input))->toThrow(AuthorizationException::class);

    // No access bound (a job, the console): refused (ruling T67).
    ActsInSchool::none();
    expect(fn () => changeBank($a, $staff, $input))->toThrow(AuthorizationException::class);
    expect(inSchool($a, fn (): int => StaffBankAccount::query()->count()))->toBe(0);

    // With both, the principal changes a facilitator's account, but not a school admin's: stronger than theirs.
    grantPrincipal($a, 'people.staff.private');
    ActsInSchool::signedIn($a, $principal);
    changeBank($a, $staff, $input);
    $error = bankError($a, $admin, $input);
    expect($error?->field)->toBe('roles')
        ->and($error?->messageKey)->toBe('people.staff.role_beyond_own')
        ->and(inSchool($a, fn (): int => StaffBankAccount::query()->where('staff_id', $admin->id)->count()))->toBe(0);

    // The form shows the refusal on the form itself, once, at its top above the fields (P3-m2), as the staff page
    // shows a refusal about the record above the page.
    $refused = Livewire::test(BankAccountForm::class, ['staff' => $admin])
        ->set('bank', 'bob')->set('accountNo', '101234567890')
        ->call('save');
    $refused->assertHasErrors(['formError']);
    $refused->assertSeeInOrder([__('people.staff.role_beyond_own'), __('people.staff.bank.bank')]);
    expect(substr_count($refused->html(), e(__('people.staff.role_beyond_own'))))->toBe(1);

    // The school admin may.
    ActsInSchool::setupAdmin($a);
    changeBank($a, $admin, $input);
    expect(inSchool($a, fn (): int => StaffBankAccount::query()->where('staff_id', $admin->id)->count()))->toBe(1);
});

it('refuses an account number with letters or under six digits', function (): void {
    [$a] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    $staff = bankStaff($a);
    ActsInSchool::setupAdmin($a);

    foreach (['10123A567890', '12345', '', '123456789012345678901', '1012-3456', '١٢٣٤٥٦٧'] as $number) {
        $error = bankError($a, $staff, ['bank' => 'bob', 'account_no' => $number, 'effective_from' => '2027-03-10']);
        expect($error?->field)->toBe('account_no')
            ->and($error?->messageKey)->toBe('people.staff.bank.account_no_invalid');
    }

    $cases = [
        [['bank' => 'abc', 'account_no' => '123456', 'effective_from' => '2027-03-10'], 'bank', 'people.staff.bank.bank_invalid'],
        [['bank' => '', 'account_no' => '123456', 'effective_from' => '2027-03-10'], 'bank', 'people.staff.bank.bank_invalid'],
        [['bank' => 'bob', 'account_no' => '123456', 'effective_from' => ''], 'effective_from', 'people.staff.bank.effective_from_invalid'],
        [['bank' => 'bob', 'account_no' => '123456', 'effective_from' => '2028-03-11'], 'effective_from', 'people.staff.bank.effective_from_too_late'],
    ];
    foreach ($cases as [$input, $field, $key]) {
        $error = bankError($a, $staff, $input);
        expect($error?->field)->toBe($field)->and($error?->messageKey)->toBe($key);
    }
    expect(inSchool($a, fn (): int => StaffBankAccount::query()->count()))->toBe(0);

    // Six and twenty digits are accepted, and today + 366 days.
    changeBank($a, $staff, ['bank' => 'bob', 'account_no' => '123456', 'effective_from' => '2027-03-10']);
    changeBank($a, $staff, ['bank' => 'bob', 'account_no' => '12345678901234567890', 'effective_from' => '2028-03-10']);
    expect(inSchool($a, fn (): int => StaffBankAccount::query()->count()))->toBe(2);

    // The form shows the refusal under the number.
    Livewire::test(BankAccountForm::class, ['staff' => $staff])
        ->set('bank', 'bob')->set('accountNo', 'ABC123')
        ->call('save')
        ->assertHasErrors(['accountNo']);
});

it('keeps each school\'s rows apart', function (): void {
    [$a, $b] = twoSchools();
    Carbon::setTestNow('2027-03-10 04:00:00');
    $inA = bankStaff($a);
    $inB = bankStaff($b, 'Pema Dorji');

    ActsInSchool::setupAdmin($a);
    changeBank($a, $inA, ['bank' => 'bob', 'account_no' => '111111111', 'effective_from' => '2027-03-01']);
    ActsInSchool::setupAdmin($b);
    changeBank($b, $inB, ['bank' => 'bnb', 'account_no' => '222222222', 'effective_from' => '2027-03-01']);

    expect(inSchool($a, fn (): array => StaffBankAccount::query()->pluck('account_last4')->all()))->toBe(['1111'])
        ->and(inSchool($b, fn (): array => StaffBankAccount::query()->pluck('account_last4')->all()))->toBe(['2222']);

    $admin = ActsInSchool::userWithRole($a, Role::SchoolAdmin);
    http()->actingAs($admin, 'web')->get("/s/{$a->slug}/staff/{$inB->id}/bank")->assertNotFound();
    http()->actingAs($admin, 'web')->get("/s/{$a->slug}/staff/{$inA->id}/bank")->assertOk();
});
