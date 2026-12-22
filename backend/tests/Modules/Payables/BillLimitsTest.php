<?php

declare(strict_types=1);

use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\HighApprovers;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Http\FieldError;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Livewire\MoneySettings;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;

/*
 * Saving the two limits (pilot plan B1.2; spec 3.1, 3.3; R49): Payables' setting guard keeps payables.bill.principal_limit
 * above payables.bill.approval_limit, refuses it while nobody live may approve above it, and lets only a holder of
 * payables.bill.approve_high raise or clear it. Every save goes through SaveSetting, as the Money settings page's does.
 */

const BL_APPROVAL = Bill::APPROVAL_LIMIT_SETTING;

const BL_PRINCIPAL = Bill::PRINCIPAL_LIMIT_SETTING;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** Books and Payables for a new school, the approval limit at its default Nu. 10,000 and no principal's limit. */
function blBooks(): School
{
    [$school] = Bills::books();
    ActsInSchool::none();

    return $school;
}

/** $key stored as Nu. $ngultrum in $school by nobody signed in (as a seed would), so no maker last changed it. */
function blStore(School $school, string $key, int $ngultrum): void
{
    app(CurrentSchool::class)->run($school, fn () => SchoolSetting::query()->updateOrCreate(['key' => $key], ['value' => Money::ngultrum($ngultrum)->chhetrum]));
    app(Settings::class)->forget();
}

/**
 * A live director of $school: a staff member whose role of the school's own ("Director") holds payables.bill.approve_high
 * and payables.report.view, and $extra.
 *
 * @param  list<string>  $extra
 */
function blDirector(School $school, array $extra = []): User
{
    return ActsInSchool::userWithCustomRole($school, [PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW, ...$extra]);
}

/**
 * SaveSetting::many($values) as $user signed in to $school: null when it saved, else the refusal's [field, message key].
 *
 * @param  array<string, mixed>  $values
 * @return array{0: string, 1: string}|null
 */
function blSave(School $school, User $user, array $values): ?array
{
    ActsInSchool::signedIn($school, $user);
    try {
        app(SaveSetting::class)->many($values);

        return null;
    } catch (FieldError $e) {
        return [$e->field, $e->messageKey];
    } finally {
        app(Settings::class)->forget();
    }
}

/** The stored principal's limit of $school, in chhetrum, or null while not set. */
function blPrincipalLimit(School $school): ?int
{
    return app(CurrentSchool::class)->run($school, fn (): ?int => app(Settings::class)->fresh(BL_PRINCIPAL)->moneyOrNull(BL_PRINCIPAL)?->chhetrum);
}

const BL_NOT_ABOVE = [BL_PRINCIPAL, 'payables.bill.principal_limit.not_above_approval_limit'];

const BL_NOT_BELOW = [BL_APPROVAL, 'payables.bill.approval_limit.not_below_principal_limit'];

const BL_NO_HIGH = [BL_PRINCIPAL, 'payables.bill.principal_limit.no_high_approver'];

const BL_RAISE = [BL_PRINCIPAL, 'payables.bill.principal_limit.raise_needs_high_approver'];

it('refuses a principal\'s limit of Nu. 10,000 against an approval limit of Nu. 10,000, and takes Nu. 10,000.01', function (): void {
    $school = blBooks();
    blDirector($school);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    expect(blSave($school, $principal, [BL_PRINCIPAL => 10_000_00]))->toBe(BL_NOT_ABOVE)
        ->and(blPrincipalLimit($school))->toBeNull()
        ->and(blSave($school, $principal, [BL_PRINCIPAL => 9_000_00]))->toBe(BL_NOT_ABOVE)
        ->and(blSave($school, $principal, [BL_PRINCIPAL => 10_000_01]))->toBeNull()
        ->and(blPrincipalLimit($school))->toBe(10_000_01);
});

it('refuses raising the approval limit to Nu. 50,000 while the principal\'s limit is Nu. 50,000', function (): void {
    $school = blBooks();
    blStore($school, BL_PRINCIPAL, 50_000);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    expect(blSave($school, $principal, [BL_APPROVAL => 50_000_00]))->toBe(BL_NOT_BELOW)
        ->and(blSave($school, $principal, [BL_APPROVAL => 60_000_00]))->toBe(BL_NOT_BELOW)
        ->and(app(CurrentSchool::class)->run($school, fn (): int => app(Settings::class)->fresh(BL_APPROVAL)->money(BL_APPROVAL)->chhetrum))->toBe(10_000_00)
        // Below it, taken; and moving the approval limit needs no live director (only setting the principal's does).
        ->and(blSave($school, $principal, [BL_APPROVAL => 49_999_99]))->toBeNull();
});

it('takes both limits changed together when the new pair is in order, and refuses the pair when it is not', function (): void {
    $school = blBooks();
    blStore($school, BL_PRINCIPAL, 50_000);
    $director = blDirector($school, [PermissionRegistry::SETTINGS_MONEY]);

    // The approval limit above the old principal's limit, but below the new one: in order as the pair will be stored.
    expect(blSave($school, $director, [BL_APPROVAL => 60_000_00, BL_PRINCIPAL => 1_00_000_00]))->toBeNull()
        ->and(blPrincipalLimit($school))->toBe(1_00_000_00);

    // Out of order as it would be stored: refused on the principal's limit, and neither is saved.
    expect(blSave($school, $director, [BL_APPROVAL => 80_000_00, BL_PRINCIPAL => 70_000_00]))->toBe(BL_NOT_ABOVE)
        ->and(blPrincipalLimit($school))->toBe(1_00_000_00)
        ->and(app(CurrentSchool::class)->run($school, fn (): int => app(Settings::class)->fresh(BL_APPROVAL)->money(BL_APPROVAL)->chhetrum))->toBe(60_000_00);

    // Cleared together with any approval limit: nothing left to be above.
    expect(blSave($school, $director, [BL_APPROVAL => 2_00_000_00, BL_PRINCIPAL => null]))->toBeNull()
        ->and(blPrincipalLimit($school))->toBeNull();
});

it('refuses setting the principal\'s limit while no staff member who is not archived holds payables.bill.approve_high', function (): void {
    $school = blBooks();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    expect(app(CurrentSchool::class)->run($school, fn (): bool => app(HighApprovers::class)->exist()))->toBeFalse()
        ->and(blSave($school, $principal, [BL_PRINCIPAL => 50_000_00]))->toBe(BL_NO_HIGH)
        ->and(blPrincipalLimit($school))->toBeNull()
        ->and(app(CurrentSchool::class)->run($school, fn () => SchoolSetting::query()->where('key', BL_PRINCIPAL)->exists()))->toBeFalse();
});

it('takes Nu. 50,000 once a Director role holds the permission and one live staff member holds the role', function (): void {
    $school = blBooks();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    blDirector($school);

    expect(app(CurrentSchool::class)->run($school, fn (): bool => app(HighApprovers::class)->exist()))->toBeTrue()
        ->and(blSave($school, $principal, [BL_PRINCIPAL => 50_000_00]))->toBeNull()
        ->and(blPrincipalLimit($school))->toBe(50_000_00)
        // Recorded under the principal's name: B1.1's wait rule reads it (SubmitBill::waits).
        ->and(app(CurrentSchool::class)->run($school, fn (): ?string => app(Settings::class)->lastChangedBy(BL_PRINCIPAL)))->toBe($principal->id);
});

it('does not count an archived director, nor a role that holds the permission but nobody holds', function (): void {
    $school = blBooks();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    app(CurrentSchool::class)->run($school, function (): void {
        // A Director role held only by a staff member who is archived.
        $director = SchoolRole::factory()->create(['name' => 'Director']);
        SchoolRolePermission::query()->create(['role_id' => $director->id, 'permission' => PayablesPermission::BILL_APPROVE_HIGH, 'granted' => true]);
        $gone = Staff::factory()->create(['archived_at' => now()]);
        StaffRole::factory()->forRole($director)->create(['staff_id' => $gone->id]);

        // A role that holds the permission but nobody holds.
        $empty = SchoolRole::factory()->create(['name' => 'Board']);
        SchoolRolePermission::query()->create(['role_id' => $empty->id, 'permission' => PayablesPermission::BILL_APPROVE_HIGH, 'granted' => true]);

        // A live staff member whose role was offered the permission but does not hold it (not granted).
        $declined = SchoolRole::factory()->create(['name' => 'Trustee']);
        SchoolRolePermission::query()->create(['role_id' => $declined->id, 'permission' => PayablesPermission::BILL_APPROVE_HIGH, 'granted' => false]);
        StaffRole::factory()->forRole($declined)->create(['staff_id' => Staff::factory()->create()->id]);
    });

    expect(app(CurrentSchool::class)->run($school, fn (): bool => app(HighApprovers::class)->exist()))->toBeFalse()
        ->and(blSave($school, $principal, [BL_PRINCIPAL => 50_000_00]))->toBe(BL_NO_HIGH);
});

it('refuses the principal raising the principal\'s limit from Nu. 50,000 to Nu. 1,00,000, and clearing it', function (): void {
    $school = blBooks();
    blStore($school, BL_PRINCIPAL, 50_000);
    blDirector($school);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    expect(blSave($school, $principal, [BL_PRINCIPAL => 1_00_000_00]))->toBe(BL_RAISE)
        ->and(blSave($school, $principal, [BL_PRINCIPAL => 50_000_01]))->toBe(BL_RAISE)
        ->and(blSave($school, $principal, [BL_PRINCIPAL => null]))->toBe(BL_RAISE)
        ->and(blPrincipalLimit($school))->toBe(50_000_00);

    // Nor from the Money settings page: the refusal shows under the field.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(MoneySettings::class)
        ->assertSet('values.payables_bill_principal_limit', '50,000')
        ->set('values.payables_bill_principal_limit', '')
        ->call('save')
        ->assertHasErrors(['values.payables_bill_principal_limit' => __(BL_RAISE[1])]);
    expect(blPrincipalLimit($school))->toBe(50_000_00);
});

it('lets a director who holds approve_high and settings.money.manage raise it and clear it, and then bills above Nu. 10,000 go to the principal again', function (): void {
    $school = blBooks();
    blStore($school, BL_PRINCIPAL, 50_000);
    $director = blDirector($school, [PermissionRegistry::SETTINGS_MONEY]);

    expect(blSave($school, $director, [BL_PRINCIPAL => 1_00_000_00]))->toBeNull()
        ->and(blPrincipalLimit($school))->toBe(1_00_000_00)
        ->and(blSave($school, $director, [BL_PRINCIPAL => null]))->toBeNull()
        ->and(blPrincipalLimit($school))->toBeNull();

    // One tier again: a bill of Nu. 64,800 waits for the principal.
    ActsInSchool::accountant($school);
    $bill = Bills::submitted(Bills::supplier(), 64_800);
    expect([$bill->status, $bill->approval_tier])->toBe([BillStatus::Submitted, BillApprovalTier::Standard]);
});

it('lets the principal lower it from Nu. 50,000 to Nu. 30,000, and set it for the first time while a live director exists', function (): void {
    $school = blBooks();
    blDirector($school);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    expect(blSave($school, $principal, [BL_PRINCIPAL => 50_000_00]))->toBeNull()
        ->and(blPrincipalLimit($school))->toBe(50_000_00)
        ->and(blSave($school, $principal, [BL_PRINCIPAL => 30_000_00]))->toBeNull()
        ->and(blPrincipalLimit($school))->toBe(30_000_00);
});

it('still refuses the principal after he lowers it and tries to raise it back', function (): void {
    $school = blBooks();
    blStore($school, BL_PRINCIPAL, 50_000);
    blDirector($school);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    expect(blSave($school, $principal, [BL_PRINCIPAL => 30_000_00]))->toBeNull()
        ->and(blSave($school, $principal, [BL_PRINCIPAL => 50_000_00]))->toBe(BL_RAISE)
        ->and(blPrincipalLimit($school))->toBe(30_000_00);
});

it('does not record a last changer, nor write a row, when the page is saved with the principal\'s limit left blank and never set', function (): void {
    $school = blBooks();
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $row = fn (): bool => app(CurrentSchool::class)->run($school, fn (): bool => SchoolSetting::query()->where('key', BL_PRINCIPAL)->exists());
    $changer = fn (): ?string => app(CurrentSchool::class)->run($school, fn (): ?string => app(Settings::class)->lastChangedBy(BL_PRINCIPAL));

    // Straight through SaveSetting: null for a setting with no row is no change (no director exists, and none is asked).
    expect(blSave($school, $principal, [BL_PRINCIPAL => null, 'payables.petty_cash.float' => 12_000_00]))->toBeNull()
        ->and($row())->toBeFalse()
        ->and($changer())->toBeNull();

    // And from the page, the field left blank.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(MoneySettings::class)
        ->assertSet('values.payables_bill_principal_limit', '')
        ->set('values.payables_petty_cash_float', '13,000')
        ->call('save')
        ->assertHasNoErrors();
    expect($row())->toBeFalse()
        ->and($changer())->toBeNull()
        ->and(app(CurrentSchool::class)->run($school, fn (): int => app(Settings::class)->fresh('payables.petty_cash.float')->money('payables.petty_cash.float')->chhetrum))->toBe(13_000_00);
});

it('refuses every one of these to a user without settings.money.manage', function (): void {
    $school = blBooks();
    blStore($school, BL_PRINCIPAL, 50_000);
    // A director who may approve above the limit, but not save money settings; and the accountant.
    $director = blDirector($school);
    $accountant = ActsInSchool::userWithRole($school, Role::Accountant);

    foreach ([$director, $accountant] as $user) {
        foreach ([[BL_PRINCIPAL => 1_00_000_00], [BL_PRINCIPAL => 30_000_00], [BL_PRINCIPAL => null], [BL_APPROVAL => 20_000_00]] as $values) {
            expect(fn () => blSave($school, $user, $values))->toThrow(AuthorizationException::class);
        }
    }

    expect(blPrincipalLimit($school))->toBe(50_000_00);

    // A school with none set: setting it for the first time is refused too.
    $other = blBooks();
    $plain = blDirector($other);
    expect(fn () => blSave($other, $plain, [BL_PRINCIPAL => 50_000_00]))->toThrow(AuthorizationException::class)
        ->and(blPrincipalLimit($other))->toBeNull();
});

it('refuses the principal lowering it from Nu. 50,000 to Nu. 30,000 while no live director exists, and takes clearing it only from one who may raise it (final review A, m3; R18 as built)', function (): void {
    $school = blBooks();
    blStore($school, BL_PRINCIPAL, 50_000);
    $principal = ActsInSchool::userWithRole($school, Role::Principal);

    // Nobody live may approve a bill above a lower limit either, so lowering is refused as setting it is.
    expect(blSave($school, $principal, [BL_PRINCIPAL => 30_000_00]))->toBe(BL_NO_HIGH)
        ->and(blPrincipalLimit($school))->toBe(50_000_00);
});
