<?php

declare(strict_types=1);

use App\Modules\People\Models\StaffRole;
use App\Platform\Approvals\Approvable;
use App\Platform\Approvals\ApprovalGuard;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Approvals\ApprovalRule;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\FixtureVoucher;
use Tests\Support\ActsInSchool;
use Tests\Support\Approvals;
use Tests\Support\Fixtures;

/** A user signed in to $school holding each of $roles there, bound the real way (one staff record, its roles). */
function approverWith(School $school, Role ...$roles): User
{
    ActsInSchool::none();
    $email = 'a'.Str::lower(Str::random(12)).'@example.com';
    $user = ActsInSchool::userWithRole($school, $roles[0], $email);
    $staff = ActsInSchool::staffOf($school, $email);
    inSchool($school, function () use ($staff, $roles): void {
        foreach (array_slice($roles, 1) as $role) {
            StaffRole::factory()->create(['staff_id' => $staff->id, 'role' => $role]);
        }
    });
    ActsInSchool::signedIn($school, $user);

    return $user;
}

/** A voucher of $ngultrum submitted by $maker, in the current school. */
function voucherBy(User $maker, int $ngultrum = 20_000): FixtureVoucher
{
    return FixtureVoucher::factory()->create(['amount' => Money::ngultrum($ngultrum), 'submitted_by_user_id' => $maker->id]);
}

beforeEach(function (): void {
    Fixtures::enableApprovals();
});

it('the maker cannot approve their own', function (): void {
    $school = School::factory()->create();
    $principal = approverWith($school, Role::Principal);
    $voucher = voucherBy($principal);

    expect(Approvals::refusal($voucher))->toBe(ApprovalRefused::MAKER);

    // A second principal may decide the same voucher: the refusal was the maker's, not the permission's.
    approverWith($school, Role::Principal);
    expect(Approvals::refusal($voucher))->toBeNull();
});

it('the maker cannot approve their own even holding both roles', function (): void {
    $school = School::factory()->create();
    // D34: a person who is both accountant and principal makes the request; a second approver must exist.
    $both = approverWith($school, Role::Accountant, Role::Principal);
    $voucher = voucherBy($both);

    expect(Approvals::refusal($voucher))->toBe(ApprovalRefused::MAKER);

    approverWith($school, Role::Principal);
    expect(Approvals::refusal($voucher))->toBeNull();
});

it('approval needs the permission', function (): void {
    $school = School::factory()->create();
    $accountant = approverWith($school, Role::Accountant);
    $voucher = voucherBy($accountant);

    // Every staff role but the principal lacks voucher.approve.
    approverWith($school, Role::Accountant, Role::SchoolAdmin, Role::Facilitator, Role::Librarian);
    expect(Approvals::refusal($voucher))->toBe(ApprovalRefused::PERMISSION);

    // Support holds no approve permission either.
    ActsInSchool::asSupport($school);
    expect(Approvals::refusal($voucher))->toBe(ApprovalRefused::PERMISSION);

    // A principal may decide it ...
    $principal = approverWith($school, Role::Principal);
    expect(Approvals::refusal($voucher))->toBeNull();

    // ... but not through an access resolved for somebody else than the signed-in user ...
    Auth::guard('web')->setUser(User::factory()->create());
    expect(Approvals::refusal($voucher))->toBe(ApprovalRefused::PERMISSION);

    // ... nor with no access bound (a job, the console): refused, never assumed.
    Auth::guard('web')->setUser($principal);
    expect(Approvals::refusal($voucher))->toBeNull();
    app()->forgetInstance(AccessContext::class);
    expect(Approvals::refusal($voucher))->toBe(ApprovalRefused::PERMISSION);
});

it('refuses a document nobody has submitted', function (): void {
    $school = School::factory()->create();
    approverWith($school, Role::Principal);
    $voucher = FixtureVoucher::factory()->create(['amount' => Money::ngultrum(20_000)]);

    expect(Approvals::refusal($voucher))->toBe(ApprovalRefused::NOT_SUBMITTED);
});

it('the threshold decides who may approve', function (): void {
    $school = School::factory()->create();
    $accountant = approverWith($school, Role::Accountant);
    $limit = Money::ngultrum(10_000); // the voucher limit's default
    $atLimit = voucherBy($accountant, 10_000);
    $above = FixtureVoucher::factory()->create(['amount' => $limit->plus(Money::chhetrum(1)), 'submitted_by_user_id' => $accountant->id]);
    $guard = app(ApprovalGuard::class);

    // At or below the limit no approval is needed: the submit Action approves it under the submitter's name.
    // Above it, the document waits for someone holding the permission.
    expect($guard->needsApproval($atLimit, []))->toBeFalse()
        ->and($guard->needsApproval($above, []))->toBeTrue();

    approverWith($school, Role::Principal);
    expect(Approvals::refusal($above))->toBeNull();

    // The limit is the school's setting, read as it is now.
    inSchool($school, fn () => SchoolSetting::query()->create(['key' => Fixtures::VOUCHER_LIMIT, 'value' => 500_000]));
    expect($guard->needsApproval($atLimit, []))->toBeTrue();
});

it('a submitted voucher is still decidable after the limit rises', function (): void {
    $school = School::factory()->create();
    $accountant = approverWith($school, Role::Accountant);
    $voucher = voucherBy($accountant, 20_000); // above the Nu. 10,000 limit, so it waits

    // The school raises the limit above the waiting voucher. The threshold is read at submit only: the voucher
    // is still the principal's to approve or reject, never stuck.
    inSchool($school, fn () => SchoolSetting::query()->create(['key' => Fixtures::VOUCHER_LIMIT, 'value' => Money::ngultrum(50_000)->chhetrum]));
    expect(app(ApprovalGuard::class)->needsApproval($voucher, []))->toBeFalse();

    approverWith($school, Role::Principal);
    expect(Approvals::refusal($voucher))->toBeNull();
});

it('needs approval always when the rule has no threshold, and lets a rule allow its maker', function (): void {
    $school = School::factory()->create();
    $principal = approverWith($school, Role::Principal);
    $document = fn (ApprovalRule $rule): Approvable => new readonly class($rule, $principal->id) implements Approvable
    {
        public function __construct(private ApprovalRule $rule, private string $maker) {}

        public function approvalRule(): ApprovalRule
        {
            return $this->rule;
        }

        public function makerUserId(): string
        {
            return $this->maker;
        }

        public function approvalAmount(): ?Money
        {
            return null;
        }
    };
    $guard = app(ApprovalGuard::class);

    $always = $document(new ApprovalRule(Fixtures::VOUCHER_APPROVE));
    expect($guard->needsApproval($always, []))->toBeTrue()
        ->and(fn () => $guard->assertMayDecide($always))->toThrow(ApprovalRefused::class, ApprovalRefused::MAKER);

    $guard->assertMayDecide($document(new ApprovalRule(Fixtures::VOUCHER_APPROVE, makerMayApprove: true)));

    // A threshold rule whose document has no amount is a programming mistake, never "no approval needed".
    expect(fn () => $guard->needsApproval($document(new ApprovalRule(Fixtures::VOUCHER_APPROVE, Fixtures::VOUCHER_LIMIT)), []))
        ->toThrow(LogicException::class);
});
