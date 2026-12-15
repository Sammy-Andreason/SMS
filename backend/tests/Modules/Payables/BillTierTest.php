<?php

declare(strict_types=1);

use App\Modules\Ledger\Models\Journal;
use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\ConfirmOpeningBill;
use App\Modules\Payables\Actions\RecordOpeningBill;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Queries\BillApprovals;
use App\Platform\Approvals\ApprovalRefused;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Authorization\RoleRules;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;

/*
 * The tier on a bill (pilot plan B1.1; spec 3.1, 3.2): a bill above payables.bill.principal_limit waits for a holder of
 * payables.bill.approve_high (a director), not the principal. The tier is the bill's amount against the limit when it
 * is submitted, kept on the bill from then on. Limits here: the approval limit Nu. 10,000, the principal's Nu. 50,000,
 * written straight on SchoolSetting by nobody signed in (so no maker is the one who last changed them).
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** $key set to Nu. $ngultrum (null: not set) in the current school, written by nobody signed in unless $by is given. */
function btLimit(string $key, ?int $ngultrum, ?User $by = null): void
{
    $was = Auth::guard('web')->user();
    $by === null ? Auth::guard('web')->forgetUser() : Auth::guard('web')->setUser($by);
    SchoolSetting::query()->updateOrCreate(['key' => $key], ['value' => $ngultrum === null ? null : Money::ngultrum($ngultrum)->chhetrum]);
    $was === null ? Auth::guard('web')->forgetUser() : Auth::guard('web')->setUser($was);
    app(Settings::class)->forget();
}

/**
 * Books and Payables for a new school, the two limits set (Nu. 10,000 and Nu. 50,000 by default), and a supplier; the
 * accountant signed in.
 *
 * @return array{0: School, 1: User, 2: Supplier}
 */
function btBooks(?int $principalLimit = 50_000, int $approvalLimit = 10_000): array
{
    [$school, $accountant] = Bills::books();
    btLimit(Bill::APPROVAL_LIMIT_SETTING, $approvalLimit);
    btLimit(Bill::PRINCIPAL_LIMIT_SETTING, $principalLimit);

    return [$school, $accountant, Bills::supplier()];
}

/**
 * Signs $user in with exactly $granted, as a staff member (a custom role): the guard reads only the request's access.
 *
 * @param  list<string>  $granted
 */
function btSignInWith(School $school, User $user, array $granted): void
{
    app(CurrentSchool::class)->set($school);
    Auth::guard('web')->setUser($user);
    app()->instance(AccessContext::class, new AccessContext($user->id, [], null, [], null, app(PermissionRegistry::class), granted: $granted, staff: true));
}

/** A new director (payables.bill.approve_high, nothing else), signed in. */
function btDirector(School $school): User
{
    $director = User::factory()->create();
    btSignInWith($school, $director, [PayablesPermission::BILL_APPROVE_HIGH]);

    return $director;
}

/** A bill of $chhetrum on stationery, saved and submitted by whoever is signed in. */
function btSubmit(Supplier $supplier, int $chhetrum, ?string $number = null): Bill
{
    $bill = Bills::draft($supplier, [['expense_account_id' => Bills::line('5120', 1)['expense_account_id'], 'description' => 'Printer paper', 'amount' => Money::chhetrum($chhetrum)]], number: $number);

    return app(SubmitBill::class)->handle($bill);
}

it('keeps one tier while payables.bill.principal_limit is not set: a bill of Nu. 64,800 waits for the principal as today', function (): void {
    [$school, , $druk] = btBooks(principalLimit: null);

    $bill = Bills::submitted($druk, 64_800);
    expect([$bill->status, $bill->approval_tier])->toBe([BillStatus::Submitted, BillApprovalTier::Standard])
        ->and(app(Settings::class)->moneyOrNull(Bill::PRINCIPAL_LIMIT_SETTING))->toBeNull();

    Bills::principal($school);
    expect(app(ApproveBill::class)->handle($bill)->status)->toBe(BillStatus::Approved);
});

it('approves a bill of Nu. 10,000 on submit, tier standard', function (): void {
    [, , $druk] = btBooks();

    $bill = Bills::submitted($druk, 10_000);
    expect([$bill->status, $bill->approval_tier])->toBe([BillStatus::Approved, BillApprovalTier::Standard])
        ->and($bill->fresh()?->approval_tier)->toBe(BillApprovalTier::Standard);
});

it('sends a bill of exactly Nu. 50,000 to the principal and one of Nu. 50,000.01 to a holder of payables.bill.approve_high', function (): void {
    [$school, , $druk] = btBooks();

    $at = btSubmit($druk, 50_000_00, 'INV-1');
    $above = btSubmit($druk, 50_000_01, 'INV-2');
    expect([$at->status, $at->approval_tier])->toBe([BillStatus::Submitted, BillApprovalTier::Standard])
        ->and([$above->status, $above->approval_tier])->toBe([BillStatus::Submitted, BillApprovalTier::High])
        ->and($at->fresh()?->approval_tier)->toBe(BillApprovalTier::Standard)
        ->and($above->fresh()?->approval_tier)->toBe(BillApprovalTier::High)
        ->and($above->approvalRule()->permission)->toBe(PayablesPermission::BILL_APPROVE_HIGH)
        ->and($at->approvalRule()->permission)->toBe(PayablesPermission::BILL_APPROVE);

    Bills::principal($school);
    expect(app(ApproveBill::class)->handle($at)->status)->toBe(BillStatus::Approved);
    btDirector($school);
    expect(app(ApproveBill::class)->handle($above)->status)->toBe(BillStatus::Approved);
});

it('refuses the principal approving or rejecting a high bill, and lets a director approve it: P11 posts under the director\'s name', function (): void {
    [$school, , $druk] = btBooks();
    $bill = Bills::submitted($druk, 64_800);
    expect($bill->approval_tier)->toBe(BillApprovalTier::High);

    Bills::principal($school);
    expect(refusedWith(fn () => app(ApproveBill::class)->handle($bill)))->toBe('decision|'.ApprovalRefused::PERMISSION)
        ->and(refusedWith(fn () => app(RejectBill::class)->handle($bill, 'Too dear')))->toBe('decision|'.ApprovalRefused::PERMISSION)
        ->and($bill->fresh()?->status)->toBe(BillStatus::Submitted);

    $director = btDirector($school);
    $approved = app(ApproveBill::class)->handle($bill);
    $journal = Journal::query()->where('source_type', 'payables.bill')->where('source_id', $bill->id)->where('source_event', 'approved')->sole();
    expect([$approved->status, $approved->decided_by_user_id])->toBe([BillStatus::Approved, $director->id])
        ->and($journal->posted_by_user_id)->toBe($director->id);
});

it('refuses a director who holds only approve_high deciding a standard bill', function (): void {
    [$school, , $druk] = btBooks();
    $bill = Bills::submitted($druk, 40_000);
    expect($bill->approval_tier)->toBe(BillApprovalTier::Standard);

    btDirector($school);
    expect(refusedWith(fn () => app(ApproveBill::class)->handle($bill)))->toBe('decision|'.ApprovalRefused::PERMISSION)
        ->and(refusedWith(fn () => app(RejectBill::class)->handle($bill, 'No')))->toBe('decision|'.ApprovalRefused::PERMISSION);
});

it('lets either of two directors decide, and refuses the second decision with payables.bill.not_submitted', function (): void {
    [$school, , $druk] = btBooks();
    $approve = Bills::submitted($druk, 64_800, 'INV-1');
    $reject = Bills::submitted($druk, 70_000, 'INV-2');

    $first = btDirector($school);
    app(ApproveBill::class)->handle($approve);
    app(RejectBill::class)->handle($reject, 'Not ordered');

    $second = btDirector($school);
    expect(refusedWith(fn () => app(ApproveBill::class)->handle($approve)))->toBe('decision|payables.bill.not_submitted')
        ->and(refusedWith(fn () => app(RejectBill::class)->handle($approve, 'No')))->toBe('decision|payables.bill.not_submitted')
        ->and(refusedWith(fn () => app(ApproveBill::class)->handle($reject)))->toBe('decision|payables.bill.not_submitted')
        ->and([$approve->fresh()?->decided_by_user_id, $reject->fresh()?->decided_by_user_id])->toBe([$first->id, $first->id])
        ->and($second->id)->not->toBe($first->id);
});

it('never lets a maker decide a high bill, even holding approve_high', function (): void {
    [$school, , $druk] = btBooks();
    $both = User::factory()->create();
    btSignInWith($school, $both, [PayablesPermission::BILL_MANAGE, PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW]);

    $bill = Bills::submitted($druk, 64_800);
    expect([$bill->status, $bill->approval_tier])->toBe([BillStatus::Submitted, BillApprovalTier::High])
        ->and(refusedWith(fn () => app(ApproveBill::class)->handle($bill)))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(refusedWith(fn () => app(RejectBill::class)->handle($bill, 'Mine')))->toBe('decision|'.ApprovalRefused::MAKER)
        ->and(BillApprovals::waitingFor($both->id))->toBe([])
        ->and(BillApprovals::waiting()->count())->toBe(0);
});

it('keeps the tier of a bill already waiting when the principal\'s limit is raised, lowered or cleared', function (): void {
    [$school, , $druk] = btBooks();
    $high = Bills::submitted($druk, 64_800, 'INV-1');
    $standard = Bills::submitted($druk, 40_000, 'INV-2');

    foreach ([1_00_000, 20_000, null] as $limit) {
        btLimit(Bill::PRINCIPAL_LIMIT_SETTING, $limit);
        expect([$high->fresh()?->approval_tier, $standard->fresh()?->approval_tier])->toBe([BillApprovalTier::High, BillApprovalTier::Standard]);
        Bills::principal($school);
        expect(refusedWith(fn () => app(ApproveBill::class)->handle($high)))->toBe('decision|'.ApprovalRefused::PERMISSION);
        btDirector($school);
        expect(refusedWith(fn () => app(ApproveBill::class)->handle($standard)))->toBe('decision|'.ApprovalRefused::PERMISSION);
    }

    // Still decidable, each by its own tier, with the limit cleared.
    expect(app(ApproveBill::class)->handle($high)->status)->toBe(BillStatus::Approved);
    Bills::principal($school);
    expect(app(ApproveBill::class)->handle($standard)->status)->toBe(BillStatus::Approved);
});

it('makes a bill of Nu. 500 wait when one of its makers last changed payables.bill.principal_limit', function (): void {
    [$school, $accountant, $druk] = btBooks();
    btLimit(Bill::PRINCIPAL_LIMIT_SETTING, 60_000, by: $accountant);
    expect(app(Settings::class)->lastChangedBy(Bill::PRINCIPAL_LIMIT_SETTING))->toBe($accountant->id);

    // Who moved a limit changes whether it waits, never which tier decides: by amount it is the principal's.
    $bill = Bills::submitted($druk, 500);
    expect([$bill->status, $bill->approval_tier])->toBe([BillStatus::Submitted, BillApprovalTier::Standard]);

    // Another accountant, who moved nothing, gets the automatic approval.
    ActsInSchool::accountant($school);
    expect(Bills::submitted($druk, 500, 'INV-2')->status)->toBe(BillStatus::Approved);

    Bills::principal($school);
    expect(app(ApproveBill::class)->handle($bill)->status)->toBe(BillStatus::Approved);
});

it('refuses a change of approval_tier on an approved, a rejected and a void bill at the database', function (): void {
    [$school, , $druk] = btBooks();
    $approved = Bills::submitted($druk, 5_000, 'INV-1');
    $rejected = Bills::submitted($druk, 20_000, 'INV-2');
    $void = Bills::submitted($druk, 30_000, 'INV-3');
    $waiting = Bills::submitted($druk, 64_800, 'INV-4');
    app(VoidBill::class)->handle($void, 'Entered twice');
    Bills::principal($school);
    app(RejectBill::class)->handle($rejected, 'Not ordered');

    expect([$approved->status, $rejected->fresh()?->status, $void->fresh()?->status])->toBe([BillStatus::Approved, BillStatus::Rejected, BillStatus::Void]);
    // The freeze of a decided bill holds it (N1); a rejected one is refused first by its own guard of finality.
    foreach ([[$approved, 'bills_freeze'], [$rejected, 'bills_rejected_final'], [$void, 'bills_freeze']] as [$bill, $constraint]) {
        expectViolation(fn () => DB::table('bills')->where('id', $bill->id)->update(['approval_tier' => 'high']), $constraint);
    }
    // A bill waiting keeps what it says too (BillTriggers::submittedHeld), its tier among it.
    expectViolation(fn () => DB::table('bills')->where('id', $waiting->id)->update(['approval_tier' => 'standard']), 'bills_submitted_held');
});

it('voids an approved high bill only for a holder of approve_high who is none of its makers, signed in with a role holding only approve_high and payables.report.view', function (): void {
    [$school, $accountant, $druk] = btBooks();
    $bill = Bills::submitted($druk, 64_800);
    $director = ActsInSchool::userWithCustomRole($school, [PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW]);
    $access = ActsInSchool::signedIn($school, $director);
    expect($access->can(PayablesPermission::BILL_APPROVE))->toBeFalse()
        ->and($access->can(PayablesPermission::BILL_MANAGE))->toBeFalse()
        ->and($access->can(PayablesPermission::BILL_APPROVE_HIGH))->toBeTrue();
    app(ApproveBill::class)->handle($bill);

    // Its maker, even holding approve_high too, may not void it.
    btSignInWith($school, $accountant, [PayablesPermission::BILL_MANAGE, PayablesPermission::BILL_APPROVE_HIGH]);
    expect(app(VoidBill::class)->allows($bill))->toBeFalse()
        ->and(refusedWith(fn () => app(VoidBill::class)->handle($bill, 'Mistake')))->toBe('decision|'.ApprovalRefused::MAKER);

    ActsInSchool::signedIn($school, $director);
    expect(app(VoidBill::class)->allows($bill))->toBeTrue();
    $voided = app(VoidBill::class)->handle($bill, 'Entered by mistake');
    expect([$voided->status, $voided->voided_by_user_id])->toBe([BillStatus::Void, $director->id])
        ->and(Journal::query()->where('source_id', $bill->id)->where('source_event', VoidBill::EVENT)->count())->toBe(1);
});

it('refuses a holder of approve_high alone voiding an approved standard bill, and the principal voiding an approved high one', function (): void {
    [$school, , $druk] = btBooks();
    $standard = Bills::submitted($druk, 5_000, 'INV-1');
    $high = Bills::submitted($druk, 64_800, 'INV-2');
    btDirector($school);
    app(ApproveBill::class)->handle($high);

    expect(app(VoidBill::class)->allows($standard))->toBeFalse()
        ->and(fn () => app(VoidBill::class)->handle($standard, 'Mistake'))->toThrow(AuthorizationException::class);

    Bills::principal($school);
    expect(app(VoidBill::class)->allows($high))->toBeFalse()
        ->and(fn () => app(VoidBill::class)->handle($high, 'Mistake'))->toThrow(AuthorizationException::class)
        ->and([$standard->fresh()?->status, $high->fresh()?->status])->toBe([BillStatus::Approved, BillStatus::Approved])
        // The principal still voids a standard one.
        ->and(app(VoidBill::class)->handle($standard, 'Mistake')->status)->toBe(BillStatus::Void);
});

it('makes a bill above the principal\'s limit wait as high even when approval_limit was written at or above principal_limit straight in the table', function (): void {
    [, , $druk] = btBooks(principalLimit: 50_000, approvalLimit: 1_00_000);

    $high = Bills::submitted($druk, 64_800, 'INV-1');
    $standard = Bills::submitted($druk, 40_000, 'INV-2');
    expect([$high->status, $high->approval_tier])->toBe([BillStatus::Submitted, BillApprovalTier::High])
        ->and([$standard->status, $standard->approval_tier])->toBe([BillStatus::Approved, BillApprovalTier::Standard]);
});

it('marks an opening bill of Nu. 64,800 high and confirmation_required, and only a high approver confirms it, through the door of ConfirmOpeningBill::handle', function (): void {
    [$school, $accountant, $druk] = btBooks();
    $record = fn (int $ngultrum, string $number): Bill => app(RecordOpeningBill::class)->handle($druk->id, $number, CarbonImmutable::parse('2026-10-12'), CarbonImmutable::parse('2026-11-11'), Money::ngultrum($ngultrum), 'Owed in the old books');
    $high = $record(64_800, 'OLD-1');
    $standard = $record(30_000, 'OLD-2');
    $small = $record(5_000, 'OLD-3');
    expect([$high->approval_tier, $high->confirmation_required])->toBe([BillApprovalTier::High, true])
        ->and([$high->fresh()?->approval_tier, $high->fresh()?->confirmation_required])->toBe([BillApprovalTier::High, true])
        ->and([$standard->approval_tier, $standard->confirmation_required])->toBe([BillApprovalTier::Standard, true])
        ->and([$small->approval_tier, $small->confirmation_required])->toBe([BillApprovalTier::Standard, false]);

    // A high opening bill needs a confirmation even when the approval limit sits above it (written straight in the table).
    btLimit(Bill::APPROVAL_LIMIT_SETTING, 1_00_000);
    $raised = $record(70_000, 'OLD-4');
    expect([$raised->approval_tier, $raised->confirmation_required])->toBe([BillApprovalTier::High, true]);
    // And when its recorder last moved the principal's limit, as the approval limit's (M9).
    btLimit(Bill::PRINCIPAL_LIMIT_SETTING, 60_000, by: $accountant);
    expect($record(500, 'OLD-5')->confirmation_required)->toBeTrue();

    Bills::principal($school);
    expect(refusedWith(fn () => app(ConfirmOpeningBill::class)->handle($high)))->toBe('decision|'.ApprovalRefused::PERMISSION)
        ->and($high->fresh()?->confirmed_at)->toBeNull();

    $director = ActsInSchool::userWithCustomRole($school, [PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW]);
    ActsInSchool::signedIn($school, $director);
    expect(refusedWith(fn () => app(ConfirmOpeningBill::class)->handle($standard)))->toBe('decision|'.ApprovalRefused::PERMISSION);
    $confirmed = app(ConfirmOpeningBill::class)->handle($high);
    expect($confirmed->confirmed_by_user_id)->toBe($director->id);

    // Its maker, even holding approve_high, may not.
    btSignInWith($school, $accountant, [PayablesPermission::BILL_MANAGE, PayablesPermission::BILL_APPROVE_HIGH]);
    expect(refusedWith(fn () => app(ConfirmOpeningBill::class)->handle($raised)))->toBe('decision|'.ApprovalRefused::MAKER);
});

it('lists a waiting bill only to those who may decide its tier', function (): void {
    [$school, , $druk] = btBooks();
    $high = Bills::submitted($druk, 64_800, 'INV-1');
    $standard = Bills::submitted($druk, 40_000, 'INV-2');
    $ids = fn (Builder $query): array => $query->orderBy('id')->pluck('id')->all();
    $both = [$high->id, $standard->id];
    sort($both);

    $principal = Bills::principal($school);
    expect(BillApprovals::waiting()->pluck('id')->all())->toBe([$standard->id])
        ->and(BillApprovals::waiting(BillApprovalTier::High)->count())->toBe(0)
        ->and(BillApprovals::waiting(BillApprovalTier::Standard)->pluck('id')->all())->toBe([$standard->id])
        // waitingFor() is whatever they may decide: every tier by default, or those named.
        ->and(BillApprovals::waitingFor($principal->id, [BillApprovalTier::Standard]))->toBe([$standard->id])
        ->and(BillApprovals::waitingFor($principal->id, [BillApprovalTier::High]))->toBe([$high->id])
        ->and(BillApprovals::waitingFor($principal->id, []))->toBe([])
        ->and(Bill::query()->awaitingDecisionBy($principal->id, [])->count())->toBe(0);
    $all = BillApprovals::waitingFor($principal->id);
    sort($all);
    expect($all)->toBe($both);

    btDirector($school);
    expect(BillApprovals::waiting()->pluck('id')->all())->toBe([$high->id])
        ->and(BillApprovals::waiting(BillApprovalTier::Standard)->count())->toBe(0);

    btSignInWith($school, User::factory()->create(), [PayablesPermission::BILL_APPROVE, PayablesPermission::BILL_APPROVE_HIGH]);
    expect($ids(BillApprovals::waiting()))->toBe($both)
        ->and(BillApprovals::waiting(BillApprovalTier::High)->pluck('id')->all())->toBe([$high->id]);

    btSignInWith($school, User::factory()->create(), [PayablesPermission::REPORT_VIEW]);
    expect(BillApprovals::waiting()->count())->toBe(0);
});

it('gives every bill written before the migration the tier standard', function (): void {
    [, , $druk] = btBooks();
    $column = DB::table('information_schema.columns')->where('table_name', 'bills')->where('column_name', 'approval_tier')->first(['is_nullable', 'column_default']);
    expect($column)->not->toBeNull()
        ->and($column?->is_nullable)->toBe('NO')
        ->and(str_starts_with(is_string($column?->column_default) ? $column->column_default : '', "'standard'"))->toBeTrue();

    // A row written without the column (as every row before the migration) reads standard; no other value is taken.
    $draft = Bills::draft($druk);
    expect(DB::table('bills')->where('id', $draft->id)->value('approval_tier'))->toBe('standard')
        ->and($draft->fresh()?->approval_tier)->toBe(BillApprovalTier::Standard)
        ->and((new Bill)->approval_tier)->toBe(BillApprovalTier::Standard)
        ->and((new Bill)->isFillable('approval_tier'))->toBeFalse();
    expectViolation(fn () => DB::table('bills')->where('id', $draft->id)->update(['approval_tier' => 'board']), 'bills_approval_tier_check');
});

it('grants payables.bill.approve_high to no built-in role, and offers it as a tick on the Roles screen', function (): void {
    $registry = app(PermissionRegistry::class);
    expect($registry->permissions())->toHaveKey(PayablesPermission::BILL_APPROVE_HIGH)
        ->and(__('permission.payables.bill.approve_high'))->toBe('Approve bills above the principal\'s limit');
    foreach (Role::cases() as $role) {
        expect($registry->allows($role, PayablesPermission::BILL_APPROVE_HIGH))->toBeFalse("{$role->value} holds approve_high");
    }
    expect(app(RoleRules::class)->offeredKeys(SchoolRole::factory()->make(['name' => 'Director'])))->toContain(PayablesPermission::BILL_APPROVE_HIGH)
        ->and(app(RoleRules::class)->moneyPairs())->toContain(['maker' => PayablesPermission::BILL_MANAGE, 'approver' => PayablesPermission::BILL_APPROVE_HIGH]);

    // The tier's own rule: High exactly when the limit is set and the amount is above it.
    expect(BillApprovalTier::for(Money::chhetrum(50_000_01), Money::ngultrum(50_000)))->toBe(BillApprovalTier::High)
        ->and(BillApprovalTier::for(Money::ngultrum(50_000), Money::ngultrum(50_000)))->toBe(BillApprovalTier::Standard)
        ->and(BillApprovalTier::for(Money::ngultrum(9_00_000), null))->toBe(BillApprovalTier::Standard)
        ->and(BillApprovalTier::High->permission())->toBe('payables.bill.approve_high')
        ->and(BillApprovalTier::Standard->permission())->toBe('payables.bill.approve');
});
