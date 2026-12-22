<?php

declare(strict_types=1);

use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\RecordOpeningBill;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\Approvals\HighBillsQueue;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Documents\VoucherPdf;
use App\Modules\Payables\Livewire\Approvals\Bills as BillApprovalsScreen;
use App\Modules\Payables\Livewire\Bills\Index as BillsIndex;
use App\Modules\Payables\Livewire\Bills\Show as BillShow;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\PayablesPermission;
use App\Modules\People\Actions\ArchiveStaff;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Models\Staff;
use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Authorization\Actions\SaveSchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Table\TableView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;

/*
 * Where the tier shows (pilot plan B1.3; spec 3.4): the director's own approvals queue and page, "Bills above the
 * principal's limit", the principal's queue narrowed to the bills of his tier, the bill's status on the list and its
 * page, the row actions and the bill page for a director, and the warning on the bills list when a bill waits above
 * the principal's limit and nobody live may approve it. Limits: the approval limit Nu. 10,000 and the principal's
 * Nu. 50,000, written straight on SchoolSetting by nobody signed in.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** $key set to Nu. $ngultrum in the current school, by nobody signed in. */
function hbLimit(string $key, int $ngultrum): void
{
    $was = Auth::guard('web')->user();
    Auth::guard('web')->forgetUser();
    SchoolSetting::query()->updateOrCreate(['key' => $key], ['value' => Money::ngultrum($ngultrum)->chhetrum]);
    $was === null ? Auth::guard('web')->forgetUser() : Auth::guard('web')->setUser($was);
    app(Settings::class)->forget();
}

/**
 * Books and Payables for a new school, the limits Nu. 10,000 and Nu. 50,000, and a supplier; the accountant signed in.
 *
 * @return array{0: School, 1: User, 2: Supplier}
 */
function hbBooks(): array
{
    [$school, $accountant] = Bills::books();
    hbLimit(Bill::APPROVAL_LIMIT_SETTING, 10_000);
    hbLimit(Bill::PRINCIPAL_LIMIT_SETTING, 50_000);

    return [$school, $accountant, Bills::supplier()];
}

/**
 * A staff member of $school with a role of the school's own, made as the school admin makes one on the Roles and Staff
 * screens (SaveSchoolRole, so the derived approvals.view and every staff role's keys are stored too, and SaveStaff);
 * their login, as a sign-in binds it. Nobody is left signed in.
 *
 * @param  list<string>  $ticks
 */
function hbStaffWithRole(School $school, array $ticks, string $role = 'Director', string $name = 'Ugyen Director'): User
{
    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
    $saved = app(SaveSchoolRole::class)->handle(['name' => $role, 'permissions' => $ticks]);
    $email = strtolower(str_replace(' ', '.', $name)).'@example.com';
    app(SaveStaff::class)->handle(['name' => $name, 'email' => $email, 'roles' => [$saved->id]]);
    ActsInSchool::none();

    return app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException('email'));
}

/** A director whose role holds payables.bill.approve_high and payables.report.view. */
function hbDirector(School $school): User
{
    return hbStaffWithRole($school, [PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW]);
}

/** A bill of Nu. $ngultrum, saved and submitted by the accountant. */
function hbSubmit(School $school, User $accountant, Supplier $supplier, int $ngultrum, string $number, string $description): Bill
{
    ActsInSchool::signedIn($school, $accountant);
    $bill = Bills::draft($supplier, [Bills::line('5120', $ngultrum)], number: $number, description: $description);

    return app(SubmitBill::class)->handle($bill);
}

/**
 * The inbox's Payables queues for $user, by key, with what each counts (a fresh read).
 *
 * @return array<string, int>
 */
function hbCounts(School $school, User $user): array
{
    $access = ActsInSchool::signedIn($school, $user);
    app(ApprovalQueues::class)->forget();
    $counts = [];
    foreach (app(ApprovalQueues::class)->for($access) as $queue) {
        if (str_starts_with($queue->key(), 'payables.')) {
            $counts[$queue->key()] = app(ApprovalQueues::class)->count($access, $queue) ?? throw new LogicException("{$queue->key()} failed");
        }
    }

    return $counts;
}

/**
 * The ids of the rows the approvals page of $tier shows whoever is signed in.
 *
 * @return list<string>
 */
function hbRows(BillApprovalTier $tier): array
{
    $table = Livewire::test(BillApprovalsScreen::class, ['tier' => $tier->value])->viewData('table');

    return $table instanceof TableView ? array_map(fn ($bill): string => $bill instanceof Bill ? $bill->id : throw new LogicException('not a bill'), $table->rows) : throw new LogicException('no table');
}

it('gives a custom Director role holding only payables.bill.approve_high the approvals inbox, with the one queue "Bills above the principal\'s limit"', function (): void {
    [$school] = hbBooks();
    $director = hbStaffWithRole($school, [PayablesPermission::BILL_APPROVE_HIGH]);

    $access = ActsInSchool::signedIn($school, $director);
    app(ApprovalQueues::class)->forget();
    $items = app(ApprovalQueues::class)->items($access);

    expect($access->can(PermissionRegistry::APPROVALS_VIEW))->toBeTrue()
        ->and(array_column($items, 'label'))->toBe(["Bills above the principal's limit"])
        ->and(__('approvals.queue.payables.bills_high'))->toBe("Bills above the principal's limit")
        ->and($items[0]['url'])->toBe(route('payables.approvals.high', ['school' => $school]));

    http()->actingAs($director)->get('/s/'.$school->slug.'/approvals')->assertOk()->assertSee("Bills above the principal's limit");
});

it('counts a high bill in the director\'s queue and never in the principal\'s, and a standard bill the other way round', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    hbSubmit($school, $accountant, $druk, 64_800, 'INV-1', 'Library books');
    hbSubmit($school, $accountant, $druk, 40_000, 'INV-2', 'Roof repairs');
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $director = hbDirector($school);
    // One who may decide both tiers sees each bill once, each in its own queue.
    $both = hbStaffWithRole($school, [PayablesPermission::BILL_APPROVE, PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW], 'Both tiers', 'Kinley Both');

    expect(hbCounts($school, $principal))->toBe(['payables.bills' => 1])
        ->and(hbCounts($school, $director))->toBe(['payables.bills_high' => 1])
        ->and(hbCounts($school, $both))->toBe(['payables.bills' => 1, 'payables.bills_high' => 1])
        ->and(app(ApprovalQueues::class)->total(ActsInSchool::signedIn($school, $both)))->toBe(2)
        ->and(app(HighBillsQueue::class)->count())->toBe(1);
});

it('shows the principal a high bill as "Waiting for a director", with no approve or reject button', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    $high = hbSubmit($school, $accountant, $druk, 64_800, 'INV-1', 'Library books');
    $standard = hbSubmit($school, $accountant, $druk, 40_000, 'INV-2', 'Roof repairs');

    // The accountant's bills list: each waiting bill by whom it waits for.
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(BillsIndex::class)->assertSee('Waiting for a director')->assertSee(__('payables.bill.status.submitted'));

    Bills::principal($school);
    Livewire::test(BillShow::class, ['bill' => $high])->assertOk()
        ->assertSee('Waiting for a director')
        ->assertDontSee(__('payables.bill.state.submitted'))
        ->assertDontSee(__('payables.approvals.approve'))
        ->assertDontSee(__('payables.approvals.reject'))
        ->assertDontSee(__('payables.approvals.confirm'));
    Livewire::test(BillShow::class, ['bill' => $standard])->assertSee(__('payables.bill.state.submitted'))->assertDontSee('Waiting for a director');

    // His own approvals page lists the standard bill only, and its row actions cannot reach the high one.
    expect(hbRows(BillApprovalTier::Standard))->toBe([$standard->id]);
    Livewire::test(BillApprovalsScreen::class)->call('runRowAction', 'approve_bill', $high->id)->assertNotFound();
    Livewire::test(BillApprovalsScreen::class)->call('runRowAction', 'reject_bill', $high->id, 'Not for the principal')->assertNotFound();
    expect($high->fresh()?->status)->toBe(BillStatus::Submitted);
});

it('opens /payables/approvals/high only with payables.bill.approve_high, and lists no standard bill there', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    hbSubmit($school, $accountant, $druk, 64_800, 'INV-1', 'Library books');
    hbSubmit($school, $accountant, $druk, 40_000, 'INV-2', 'Roof repairs');
    $principal = ActsInSchool::userWithRole($school, Role::Principal);
    $director = hbDirector($school);
    ActsInSchool::none();

    $high = '/s/'.$school->slug.'/payables/approvals/high';
    http()->actingAs($principal)->get($high)->assertForbidden();
    http()->actingAs($accountant)->get($high)->assertForbidden();
    // The route's default tells the page its tier: the director sees the high bill and not the standard one.
    http()->actingAs($director)->get($high)->assertOk()
        ->assertSee("Bills above the principal's limit")->assertSee('Library books')->assertDontSee('Roof repairs');
    // The principal's page is still his alone, and lists the standard bill only.
    http()->actingAs($director)->get('/s/'.$school->slug.'/payables/approvals')->assertForbidden();
    http()->actingAs($principal)->get('/s/'.$school->slug.'/payables/approvals')->assertOk()->assertSee('Roof repairs')->assertDontSee('Library books');

    // Mounted for a tier the user may not decide, the page lists nothing (its route refuses them first); an unknown
    // tier is not found.
    ActsInSchool::signedIn($school, $principal);
    expect(hbRows(BillApprovalTier::High))->toBe([]);
    Livewire::test(BillApprovalsScreen::class, ['tier' => 'nonsense'])->assertNotFound();
    ActsInSchool::signedIn($school, $director);
    expect(hbRows(BillApprovalTier::Standard))->toBe([]);
});

it('names the director who approved on the bill page, and the payment voucher reads as today', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    $high = hbSubmit($school, $accountant, $druk, 64_800, 'INV-1', 'Library books');
    $director = hbDirector($school);

    ActsInSchool::signedIn($school, $director);
    $approved = app(ApproveBill::class)->handle($high);
    expect($approved->decided_by_user_id)->toBe($director->id);

    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(BillShow::class, ['bill' => $high])->assertSee(__('payables.bill.decided_by'))->assertSee('Ugyen Director');

    // The voucher names who recorded the payment and leaves the approval to be signed, as for every bill.
    $payment = Bills::pay($druk, [$high->id => 64_800]);
    $html = app(PdfRenderer::class)->html(VoucherPdf::VIEW, app(VoucherPdf::class)->contents($payment));
    expect($html)->toContain('INV-1')->toContain('Nu. 64,800.00')->toContain(e($accountant->display_name))
        ->toContain(e(__('payables.voucher.approved_by')));
});

it('lets a director whose role holds approve_high and payables.report.view open the bill page and its photo, and approve, reject and confirm from the high queue\'s row actions', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    $first = hbSubmit($school, $accountant, $druk, 64_800, 'INV-1', 'Library books');
    $second = hbSubmit($school, $accountant, $druk, 70_000, 'INV-2', 'Science kits');
    ActsInSchool::signedIn($school, $accountant);
    $opening = app(RecordOpeningBill::class)->handle($druk->id, 'OLD-1', CarbonImmutable::parse('2026-10-12'), CarbonImmutable::parse('2026-11-11'), Money::ngultrum(80_000), 'Owed in the old books');
    expect([$opening->approval_tier, $opening->confirmation_required])->toBe([BillApprovalTier::High, true]);
    $director = hbDirector($school);

    ActsInSchool::signedIn($school, $director);
    Livewire::test(BillShow::class, ['bill' => $first])->assertOk()->assertSee('Library books')
        ->call('openPhoto')->assertDispatched('ui-open-tab');
    expect(hbRows(BillApprovalTier::High))->toEqualCanonicalizing([$first->id, $second->id, $opening->id]);

    $screen = Livewire::test(BillApprovalsScreen::class, ['tier' => 'high']);
    $screen->call('runRowAction', 'photo_bill', $first->id)->assertDispatched('ui-open-tab');
    $screen->call('runRowAction', 'approve_bill', $first->id)->assertSee(__('ui.table.approved'))->assertHasNoErrors();
    $screen->call('runRowAction', 'reject_bill', $second->id, 'Not ordered by the school')->assertSee(__('ui.table.rejected'))->assertHasNoErrors();
    $screen->call('runRowAction', 'confirm_opening_bill', $opening->id)->assertHasNoErrors();

    expect($first->fresh()?->status)->toBe(BillStatus::Approved)
        ->and($first->fresh()?->decided_by_user_id)->toBe($director->id)
        ->and($second->fresh()?->status)->toBe(BillStatus::Rejected)
        ->and($opening->fresh()?->confirmed_by_user_id)->toBe($director->id);

    // The principal may not act on the high page, even with a row id in hand.
    $third = hbSubmit($school, $accountant, $druk, 90_000, 'INV-3', 'Desks');
    Bills::principal($school);
    foreach (['photo_bill', 'approve_bill', 'reject_bill', 'confirm_opening_bill'] as $key) {
        Livewire::test(BillApprovalsScreen::class, ['tier' => 'high'])->call('runRowAction', $key, $third->id, 'Not for the principal')->assertForbidden();
    }
    expect($third->fresh()?->status)->toBe(BillStatus::Submitted);
});

it('shows a director whose role lacks payables.report.view the queue but refuses the bill page', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    $high = hbSubmit($school, $accountant, $druk, 64_800, 'INV-1', 'Library books');
    $director = hbStaffWithRole($school, [PayablesPermission::BILL_APPROVE_HIGH]);

    ActsInSchool::signedIn($school, $director);
    expect(hbRows(BillApprovalTier::High))->toBe([$high->id]);
    Livewire::test(BillShow::class, ['bill' => $high])->assertForbidden();
    http()->actingAs($director)->get('/s/'.$school->slug.'/payables/bills/'.$high->id)->assertForbidden();
});

it('warns on the bills list when a high bill waits and nobody live can approve it', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    $warning = __('payables.bills.no_high_approver');
    expect($warning)->toBe('A bill is waiting above the principal\'s limit, but nobody can approve it now. Add a staff member with a role that may approve such bills.');

    // Nothing waits above the limit: no warning.
    hbSubmit($school, $accountant, $druk, 40_000, 'INV-1', 'Roof repairs');
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(BillsIndex::class)->assertDontSee($warning);

    // A high bill waits and nobody may approve it.
    hbSubmit($school, $accountant, $druk, 64_800, 'INV-2', 'Library books');
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(BillsIndex::class)->assertSee($warning);

    // A live director: no warning; the director archived: the warning again.
    hbDirector($school);
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(BillsIndex::class)->assertDontSee($warning);

    ActsInSchool::signedIn($school, ActsInSchool::userWithRole($school, Role::SchoolAdmin));
    app(ArchiveStaff::class)->handle(Staff::query()->where('name', 'Ugyen Director')->sole());
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(BillsIndex::class)->assertSee($warning);
});

it('says on a high opening bill\'s page that a director confirms it, and refuses the accountant the high page and its row actions (final review A, m7, m8)', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    ActsInSchool::signedIn($school, $accountant);
    $opening = app(RecordOpeningBill::class)->handle($druk->id, 'OLD-1', CarbonImmutable::parse('2026-10-12'), CarbonImmutable::parse('2026-11-11'), Money::ngultrum(80_000), 'Owed in the old books');
    $small = app(RecordOpeningBill::class)->handle($druk->id, 'OLD-2', CarbonImmutable::parse('2026-10-12'), CarbonImmutable::parse('2026-11-11'), Money::ngultrum(20_000), 'Owed in the old books');
    hbDirector($school);

    Bills::principal($school);
    Livewire::test(BillShow::class, ['bill' => $opening])->assertOk()->assertSee(__('payables.opening.waiting_confirmation_high_hint'))
        ->assertDontSee(__('payables.opening.waiting_confirmation_hint'));
    Livewire::test(BillShow::class, ['bill' => $small])->assertOk()->assertSee(__('payables.opening.waiting_confirmation_hint'))
        ->assertDontSee(__('payables.opening.waiting_confirmation_high_hint'));

    // The accountant: no high page, and no row action reaches the high bill there.
    ActsInSchool::signedIn($school, $accountant);
    http()->actingAs($accountant)->get("/s/{$school->slug}/payables/approvals/high")->assertForbidden();
    foreach (['approve_bill', 'reject_bill', 'confirm_opening_bill'] as $key) {
        Livewire::test(BillApprovalsScreen::class, ['tier' => 'high'])->call('runRowAction', $key, $opening->id, 'Not for the accountant')->assertForbidden();
    }
    expect($opening->fresh()?->confirmed_at)->toBeNull();
});

it('names the tier that decides a bill on its page: sent to a director, and rejected by a director, above the principal\'s limit (pilot browser test, Major 4)', function (): void {
    [$school, $accountant, $druk] = hbBooks();

    // Submitted from its page: the flash names who it went to.
    ActsInSchool::signedIn($school, $accountant);
    $high = Bills::draft($druk, [Bills::line('5120', 55_000)], number: 'INV-H', description: 'Library books');
    $standard = Bills::draft($druk, [Bills::line('5120', 32_000)], number: 'INV-S', description: 'Roof repairs');
    Livewire::test(BillShow::class, ['bill' => $high])->call('submit');
    expect(session('status'))->toBe(__('payables.bills.submitted_high'))
        ->and(__('payables.bills.submitted_high'))->toBe('The bill is sent to a director for approval.');
    Livewire::test(BillShow::class, ['bill' => $standard])->call('submit');
    expect(session('status'))->toBe(__('payables.bills.submitted'));

    // While waiting, the status line names who decides (browser fix review m5).
    session()->forget('status');
    Livewire::test(BillShow::class, ['bill' => $high->refresh()])->assertSee(__('payables.bill.state.submitted_high'))->assertDontSee(__('payables.bill.state.submitted'));
    Livewire::test(BillShow::class, ['bill' => $standard->refresh()])->assertSee(__('payables.bill.state.submitted'));
    expect(__('payables.bill.state.submitted_high'))->toBe("Waiting for a director's approval.");

    // Rejected by the director: "Rejected by a director", never "the principal".
    ActsInSchool::signedIn($school, hbDirector($school));
    app(RejectBill::class)->handle($high->refresh(), 'Not budgeted');
    ActsInSchool::signedIn($school, $accountant);
    session()->forget('status'); // the standard bill's submit flash, above, is not this page's
    Livewire::test(BillShow::class, ['bill' => $high->refresh()])->assertSee(__('payables.bill.state.rejected_high'))
        ->assertDontSee(__('payables.bill.state.rejected'))->assertDontSee('the principal');
    expect(__('payables.bill.state.rejected_high'))->toStartWith('Rejected by a director.');

    // The principal's rejection keeps its words.
    Bills::principal($school);
    app(RejectBill::class)->handle($standard->refresh(), 'Too dear');
    ActsInSchool::signedIn($school, $accountant);
    Livewire::test(BillShow::class, ['bill' => $standard->refresh()])->assertSee(__('payables.bill.state.rejected'));
});

it('tells the menu the new "Approvals (n)" once a director decides a bill, with no reload (browser re-check, minor 2)', function (): void {
    [$school, $accountant, $druk] = hbBooks();
    $first = hbSubmit($school, $accountant, $druk, 64_800, 'INV-1', 'Library books');
    $second = hbSubmit($school, $accountant, $druk, 70_000, 'INV-2', 'Science kits');
    $director = hbDirector($school);

    // The page's menu entry listens for the new count.
    http()->actingAs($director)->get(route('payables.approvals.high', ['school' => $school]))->assertOk()
        ->assertSee('Approvals (2)')->assertSeeHtml('x-on:ui-approvals-count.window');

    ActsInSchool::signedIn($school, $director);
    $screen = Livewire::test(BillApprovalsScreen::class, ['tier' => 'high']);
    $screen->call('runRowAction', 'reject_bill', $first->id, 'Not ordered by the school')->assertSee(__('ui.table.rejected'))
        ->assertHasNoErrors();
    $screen->assertDispatched('ui-approvals-count', label: 'Approvals (1)');
    $screen->call('runRowAction', 'approve_bill', $second->id)->assertSee(__('ui.table.approved'))
        ->assertHasNoErrors();
    $screen->assertDispatched('ui-approvals-count', label: 'Approvals (0)');
});
