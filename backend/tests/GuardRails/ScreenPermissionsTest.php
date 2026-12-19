<?php

declare(strict_types=1);

use App\Modules\Attendance\Livewire\Finalise as AttendanceFinalise;
use App\Modules\Attendance\Livewire\Reports\Index as AttendanceReports;
use App\Modules\Attendance\Livewire\Reports\Section as AttendanceSectionReport;
use App\Modules\Attendance\Livewire\Review as AttendanceReview;
use App\Modules\Attendance\Livewire\Settings as AttendanceSettings;
use App\Modules\Banking\Livewire\Accounts\Form as BankAccountForm;
use App\Modules\Banking\Livewire\Accounts\Format as BankStatementFormat;
use App\Modules\Banking\Livewire\Adjustments\Form as BankAdjustmentForm;
use App\Modules\Banking\Livewire\Start as BankingStart;
use App\Modules\Banking\Livewire\Statements\Import as BankStatementImport;
use App\Modules\Banking\Livewire\Transfers\Form as TransferForm;
use App\Modules\Fees\FeesPermission;
use App\Modules\Fees\Livewire\Calendar;
use App\Modules\Fees\Livewire\Claims\Index as ClaimsQueue;
use App\Modules\Fees\Livewire\Concessions\End as ConcessionEnd;
use App\Modules\Fees\Livewire\Concessions\Form as ConcessionForm;
use App\Modules\Fees\Livewire\ConcessionTypes\Form as ConcessionTypeForm;
use App\Modules\Fees\Livewire\FeeHeads\Form as FeeHeadForm;
use App\Modules\Fees\Livewire\FeeHeads\Index as FeeHeadIndex;
use App\Modules\Fees\Livewire\OpeningBalances;
use App\Modules\Fees\Livewire\Payments\Record as PaymentRecord;
use App\Modules\Fees\Livewire\Reminders;
use App\Modules\Fees\Livewire\Schedule;
use App\Modules\Fees\Livewire\StartFees;
use App\Modules\Leave\Livewire\Balances\Index as LeaveBalances;
use App\Modules\Leave\Livewire\Balances\Staff as LeaveStaffBalances;
use App\Modules\Leave\Livewire\Requests\Index as LeaveRequestsIndex;
use App\Modules\Leave\Livewire\Requests\Show as LeaveRequestsShow;
use App\Modules\Leave\Livewire\StaffAttendance\Index as StaffAttendance;
use App\Modules\Leave\Livewire\Types\Form as LeaveTypeForm;
use App\Modules\Leave\Livewire\Types\Index as LeaveTypes;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Models\StaffAttendanceDay;
use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Livewire\Accounts\Form as AccountForm;
use App\Modules\Ledger\Livewire\Accounts\Index as AccountIndex;
use App\Modules\Ledger\Livewire\BooksSetup;
use App\Modules\Ledger\Livewire\Budgets\Form as BudgetForm;
use App\Modules\Ledger\Livewire\JournalDrafts\Form as JournalDraftForm;
use App\Modules\Ledger\Livewire\Mappings as AccountMappings;
use App\Modules\Ledger\Livewire\OpeningBalances as LedgerOpeningBalances;
use App\Modules\Ledger\Livewire\OutstandingItems;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Payables\Livewire\Bills\Form as BillForm;
use App\Modules\Payables\Livewire\OpeningBills;
use App\Modules\Payables\Livewire\Payments\Pay as PayForm;
use App\Modules\Payables\Livewire\PettyCash\Count as CashCountForm;
use App\Modules\Payables\Livewire\PettyCash\Voucher as PettyCashVoucherForm;
use App\Modules\Payables\Livewire\Start as PayablesStart;
use App\Modules\Payables\Livewire\Suppliers\Form as SupplierForm;
use App\Modules\People\Livewire\GuardiansWithoutEmail;
use App\Modules\People\Livewire\Staff\BankAccountForm as StaffBankAccountForm;
use App\Modules\People\Livewire\Staff\DocumentForm as StaffDocumentForm;
use App\Modules\People\Livewire\Staff\Form as StaffForm;
use App\Modules\People\Livewire\Staff\Index as StaffIndex;
use App\Modules\People\Livewire\Staff\PositionForm as StaffPositionForm;
use App\Modules\People\Livewire\Staff\Show as StaffShow;
use App\Modules\People\Livewire\Students\ChangeSection as ChangeSectionForm;
use App\Modules\People\Livewire\Students\Create as StudentCreate;
use App\Modules\People\Livewire\Students\Edit as StudentEdit;
use App\Modules\People\Livewire\Students\Enrol as EnrolForm;
use App\Modules\People\Livewire\Students\Index as StudentIndex;
use App\Modules\People\Livewire\Students\MarkLeft as MarkLeftForm;
use App\Modules\People\Livewire\Students\Promote as PromoteForm;
use App\Modules\People\Livewire\Students\Readmit as ReadmitForm;
use App\Modules\People\Models\Staff as StaffRecord;
use App\Modules\People\Models\StaffDocument;
use App\Modules\People\Models\StaffRole;
use App\Modules\School\Livewire\AcademicYears\Form as YearForm;
use App\Modules\School\Livewire\AcademicYears\Index as YearIndex;
use App\Modules\School\Livewire\Calendar\Index as SchoolCalendarIndex;
use App\Modules\School\Livewire\Classes\Form as ClassForm;
use App\Modules\School\Livewire\Classes\Index as ClassIndex;
use App\Modules\School\Livewire\Sections\Form as SectionForm;
use App\Modules\School\Livewire\Sections\Index as SectionIndex;
use App\Modules\School\Livewire\Subjects\ClassSubjects;
use App\Modules\School\Livewire\Subjects\Form as SubjectForm;
use App\Modules\School\Livewire\Subjects\Index as SubjectIndex;
use App\Modules\School\Models\Section as SchoolSection;
use App\Modules\Website\Livewire\Events\Form as EventForm;
use App\Modules\Website\Livewire\Gallery\Album as GalleryAlbum;
use App\Modules\Website\Livewire\Gallery\Index as GalleryIndex;
use App\Modules\Website\Livewire\Pages\Form as PageForm;
use App\Modules\Website\Livewire\People as WebsitePeople;
use App\Modules\Website\Livewire\Posts\Form as PostForm;
use App\Modules\Website\Livewire\Start as WebsiteStart;
use App\Platform\Audit\Models\PlatformAuditEvent;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Owner\Http\EnsurePlatformOwner;
use App\Platform\Settings\Livewire\Modules;
use App\Platform\Settings\Livewire\MoneySettings;
use App\Platform\Settings\Livewire\RoleForm;
use App\Platform\Settings\Livewire\SchoolProfile;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\Table\RowAction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Fixtures\Livewire\FixtureTable;
use Tests\Support\ActsInSchool;
use Tests\Support\Fixtures;
use Tests\Support\KitTables;
use Tests\Support\LivewireWalker;
use Tests\Support\RouteWalker;
use Tests\Support\ScreenPermissions;

/**
 * A list screen's route needs only its view permission, so a row action's permission is the whole write check; and
 * a form's own check (mount and save) is what holds wherever the component is used. Every real screen is walked,
 * so a new row action or form is covered with no edit here.
 */
afterEach(function (): void {
    ActsInSchool::none();
});

/** A user holding $role in $school, made once per role. Leaves no school set. */
function screenUser(School $school, Role $role): User
{
    /** @var array<string, User> $users */
    static $users = [];

    ActsInSchool::none();

    return $users[$school->id.$role->value] ??= ActsInSchool::userWithRole($school, $role);
}

/** A user of $school holding $permission (ScreenPermissions::holderOf), made once per role or permission. */
function screenHolder(School $school, string $permission): User
{
    /** @var array<string, User> $users */
    static $users = [];

    $role = ScreenPermissions::roleWithOrNull($permission);
    if ($role !== null) {
        return screenUser($school, $role);
    }
    ActsInSchool::none();

    return $users[$school->id.$permission] ??= ScreenPermissions::holderOf($school, $permission);
}

/** The number of audit events $school has: every write a screen can make is audited. */
function auditCount(School $school): int
{
    return inSchool($school, fn (): int => count(dbRows('select id from audit_events')));
}

it('refuses every row action of every kit table to a role that may only view the screen', function (): void {
    [$a] = twoSchools();
    // Every switchable module on, so a setup screen's route answers its holder (below) rather than with its 404.
    RouteWalker::switchModulesOn($a);
    $admin = screenUser($a, Role::SchoolAdmin);
    $checked = [];
    $problems = [];
    $declared = [];

    // The school web's tables; the owner area's are walked below, by their own rule.
    foreach (ScreenPermissions::screensOf(KitTables::components(LivewireWalker::components()), owner: false) as $table) {
        $view = ScreenPermissions::routePermission($table);
        ActsInSchool::signedIn($a, $admin);

        foreach (ScreenPermissions::rowActions($table) as $action) {
            $name = class_basename(Str::beforeLast($table, '\\')).'.'.$action->key;
            $needs = $action->requiredPermission();
            $declared[$name] = $needs;

            // A screen whose route needs the action's own permission (Fees setup: fees.setup.manage, the list too)
            // is written to by its holders only, and must be a screen no viewing permission opens: so it is probed
            // with every staff role without the permission, the route refusing them too. A list on a view
            // permission (School setup) keeps its own, narrower write permission, probed with its viewers.
            if ($needs === $view && ! in_array($view, ScreenPermissions::SETUP_SCREEN_PERMISSIONS, true)) {
                $problems[] = "{$name} needs only the permission of its screen's route [{$view}]";

                continue;
            }

            $viewers = $needs === $view ? ScreenPermissions::rolesWithout($needs) : ScreenPermissions::rolesWithout($needs, has: $view);
            if ($viewers === []) {
                $problems[] = "{$name}: no staff role may view the screen without [{$needs}], so its refusal cannot be probed";

                continue;
            }

            // A row that does not exist. The permission is checked before the row is loaded: 403 means the
            // permission refused; the admin's 404 shows the call reaches the row lookup otherwise.
            $rowId = (string) Str::uuid7();

            foreach ($viewers as $role) {
                $viewer = screenUser($a, $role);
                $before = auditCount($a);
                ActsInSchool::signedIn($a, $viewer);
                Livewire::test($table)->call('runRowAction', $action->key, $rowId, 'a reason long enough')->assertForbidden();
                Livewire::test($table)->call('askRowAction', $action->key, $rowId)->assertForbidden();
                ActsInSchool::none();

                if (auditCount($a) !== $before) {
                    $problems[] = "{$name} wrote something for a {$role->value}";
                }
            }

            // A setup screen's route refuses every one of them too (the promise that lets its action share the
            // route's permission), and opens for one who holds it.
            if ($needs === $view) {
                // A screen with no probeable route would pass the walk below by walking nothing.
                if (ScreenPermissions::routesOf($table) === []) {
                    $problems[] = "{$name}: a setup screen with no probeable route, so its refusal is never probed";
                }
                foreach (ScreenPermissions::routesOf($table) as $route) {
                    $path = RouteWalker::pathFor($route, $a);
                    // Each route by its own permission: a screen pinned in MULTI_ROUTE_SCREENS has routes of several.
                    $routeNeeds = (string) RouteWalker::permissionOf($route);
                    foreach (ScreenPermissions::rolesWithout($routeNeeds) as $role) {
                        $status = RouteWalker::callAs(screenUser($a, $role), $route, $path)->getStatusCode();
                        if ($status !== 403) {
                            $problems[] = "{$name}: /{$route->uri()} answered {$status} to a {$role->value}, who lacks [{$routeNeeds}]";
                        }
                    }
                    $status = RouteWalker::callAs(screenHolder($a, $routeNeeds), $route, $path)->getStatusCode();
                    if ($status !== 200) {
                        $problems[] = "{$name}: /{$route->uri()} answered {$status} to its holder";
                    }
                }
                ActsInSchool::none();
            }

            // The positive control as one who holds the permission (the school admin, or the accountant for fees).
            ActsInSchool::signedIn($a, screenUser($a, ScreenPermissions::roleWith($needs)));
            Livewire::test($table)->call('runRowAction', $action->key, $rowId, 'a reason long enough')->assertNotFound();

            $checked[] = $name;
        }
    }

    ksort($declared);

    expect($problems)->toBe([])
        ->and(count($checked))->toBe(count($declared))
        // The permission each action is written under, pinned: the walk above shows a viewer is refused, this shows
        // the permission was not swapped for another one some viewer also holds. A new row action is added here.
        ->and($declared)->toBe([
            'AcademicYears.make_current' => 'school.year.manage',
            'AcademicYears.reopen' => 'school.year.reopen',
            'Approvals.approve' => 'fees.concession.approve',
            // The bills waiting above the approval limit (E2a, D40); the route is payables.bill.approve's too.
            'Approvals.approve_bill' => 'payables.bill.approve',
            // The budgets waiting for the principal (G3); the route is ledger.budget.approve's too.
            'Approvals.approve_budget' => 'ledger.budget.approve',
            // The releases of security deposits waiting for the principal (pilot plan B2.4b); the route is
            // fees.deposit.approve's too.
            'Approvals.approve_deposit_release' => 'fees.deposit.approve',
            // The manual journals waiting for the principal (L3, D42); the route is ledger.control.override's too.
            'Approvals.approve_journal' => 'ledger.control.override',
            'Approvals.approve_refund' => 'fees.refund.approve',
            'Approvals.approve_request' => 'fees.cancellation.approve',
            'Approvals.confirm_opening_bill' => 'payables.bill.approve',
            'Approvals.photo_bill' => 'payables.bill.approve',
            'Approvals.reject' => 'fees.concession.approve',
            'Approvals.reject_bill' => 'payables.bill.approve',
            'Approvals.reject_budget' => 'ledger.budget.approve',
            'Approvals.reject_deposit_release' => 'fees.deposit.approve',
            'Approvals.reject_journal' => 'ledger.control.override',
            'Approvals.reject_refund' => 'fees.refund.approve',
            'Approvals.reject_request' => 'fees.cancellation.approve',
            'Approvals.replace_budget' => 'ledger.budget.approve',
            'Classes.archive' => 'school.class.manage',
            'Classes.restore' => 'school.class.manage',
            'ConcessionTypes.archive' => 'fees.setup.manage',
            'ConcessionTypes.restore' => 'fees.setup.manage',
            'Concessions.end' => 'fees.concession.manage',
            // Events (W7); the route is website.manage's too (N22).
            'Events.delete' => 'website.manage',
            'Events.publish' => 'website.manage',
            'Events.unpublish' => 'website.manage',
            'FeeHeads.archive' => 'fees.setup.manage',
            'FeeHeads.restore' => 'fees.setup.manage',
            // Settings, Roles (named after its directory); the route is school.roles.manage's too.
            'Livewire.delete' => 'school.roles.manage',
            // Messages (W11), the note as the kit's reason; the route is website.manage's too (N22).
            'Messages.mark_handled' => 'website.manage',
            // The Needs attention worklist (C11), a kit table a tab; each route is fees.charge.adjust's too.
            'NeedsAttention.accept' => 'fees.charge.adjust',
            'NeedsAttention.apply' => 'fees.charge.adjust',
            'NeedsAttention.correct' => 'fees.charge.adjust',
            'NeedsAttention.reissue' => 'fees.charge.adjust',
            'NeedsAttention.settle' => 'fees.charge.adjust',
            'NeedsAttention.settle_away' => 'fees.charge.adjust',
            // News & Updates (W6); the route is website.manage's too (N22).
            'Posts.delete' => 'website.manage',
            'Posts.publish' => 'website.manage',
            'Posts.unpublish' => 'website.manage',
            'Refunds.mark_paid' => 'fees.refund.request',
            'Refunds.mark_release_paid' => 'fees.deposit.record',
            'Refunds.void' => 'fees.refund.request',
            'Refunds.void_paid_release' => 'fees.deposit.approve',
            'Refunds.void_release' => 'fees.deposit.record',
            'Refunds.withdraw_release' => 'fees.deposit.record',
            'Sections.void' => 'school.class.manage',
            'Staff.archive' => 'people.staff.manage',
            'Staff.restore' => 'people.staff.manage',
            'Subjects.archive' => 'school.subject.manage',
            'Subjects.restore' => 'school.subject.manage',
            'Suppliers.archive' => 'payables.supplier.manage',
            'Suppliers.restore' => 'payables.supplier.manage',
            // The leave types (Stage 2 part 2 L1); the route is leave.types.manage's too.
            'Types.archive' => 'leave.types.manage',
            'Types.restore' => 'leave.types.manage',
        ]);
});

it('refuses mount and save on every form screen without its permission', function (): void {
    [$a] = twoSchools();
    $checked = [];

    foreach (ScreenPermissions::forms(LivewireWalker::components()) as $form) {
        $permission = ScreenPermissions::routePermission($form);
        // Every role without the permission, as the row-action walk does: a check swapped for a permission some
        // other non-admin role holds is then caught too (N2).
        // Their users are made first: making one writes audit events of its own.
        $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout($permission));
        if ($outsiders === []) {
            throw new LogicException("Every staff role holds [{$permission}].");
        }

        // The route with the fewest parameters (a create page where there is one), with a record for each.
        $routes = ScreenPermissions::routesOf($form);
        usort($routes, fn ($x, $y): int => count($x->parameterNames()) <=> count($y->parameterNames()));
        $parameters = [];
        foreach (RouteWalker::modelParameters($routes[0]) as $name => $class) {
            $parameters[$name] = RouteWalker::makeIn($a, $class);
        }
        // The school admin, or the role that holds the permission when the admin does not (Books setup).
        $mayUser = screenUser($a, ScreenPermissions::roleWith($permission));
        ActsInSchool::none();
        $before = auditCount($a);

        foreach ($outsiders as $outsider) {
            ActsInSchool::signedIn($a, $outsider);
            Livewire::test($form, $parameters)->assertForbidden();

            // Mounted by someone who may, then saved by someone who may not (the access is resolved per request).
            foreach (ScreenPermissions::submits($form) as $submit) {
                ActsInSchool::signedIn($a, $mayUser);
                $mounted = Livewire::test($form, $parameters)->assertOk();
                ActsInSchool::signedIn($a, $outsider);
                $mounted->call($submit)->assertForbidden();
            }
            ActsInSchool::none();
        }

        expect(auditCount($a))->toBe($before);
        $checked[$form] = $permission;
    }

    ksort($checked);

    // Pinned, as the row actions' are: a new form is added here with the permission its Action is written under.
    expect($checked)->toBe([
        // Attendance (B7): Accept and Decline of a held change, Finalise of a month, each from its confirm dialog
        // (SUBMITS); the settings' save.
        AttendanceFinalise::class => 'attendance.month.finalise',
        AttendanceReview::class => 'attendance.review.decide',
        AttendanceSettings::class => 'attendance.settings.manage',
        BankAccountForm::class => 'banking.account.manage',
        BankStatementFormat::class => 'banking.account.manage',
        BankAdjustmentForm::class => 'banking.transfer.create',
        BankingStart::class => 'banking.account.manage',
        BankStatementImport::class => 'banking.statement.import',
        TransferForm::class => 'banking.transfer.create',
        Calendar::class => 'fees.setup.manage',
        // The payment proof queue (F6): Confirm, Reject and the receiving accounts.
        ClaimsQueue::class => 'fees.claim.verify',
        ConcessionTypeForm::class => 'fees.setup.manage',
        ConcessionEnd::class => 'fees.concession.manage',
        ConcessionForm::class => 'fees.concession.manage',
        FeeHeadForm::class => 'fees.setup.manage',
        OpeningBalances::class => 'fees.setup.manage',
        PaymentRecord::class => 'fees.payment.record',
        Reminders::class => 'fees.reminder.schedule',
        Schedule::class => 'fees.setup.manage',
        StartFees::class => 'fees.setup.manage',
        // Approve and Turn down of a leave request, each from its confirm dialog (Stage 2 part 2 L5).
        LeaveRequestsShow::class => 'leave.request.decide',
        // A leave type and its policy (Stage 2 part 2 L1).
        LeaveTypeForm::class => 'leave.types.manage',
        AccountForm::class => 'ledger.setup.manage',
        BooksSetup::class => 'ledger.setup.manage',
        BudgetForm::class => 'ledger.budget.manage',
        JournalDraftForm::class => 'ledger.journal.post',
        AccountMappings::class => 'ledger.setup.manage',
        LedgerOpeningBalances::class => 'ledger.journal.post',
        OutstandingItems::class => 'ledger.journal.post',
        BillForm::class => 'payables.bill.manage',
        OpeningBills::class => 'payables.bill.manage',
        PayForm::class => 'payables.bill.pay',
        CashCountForm::class => 'payables.pettycash.spend',
        PettyCashVoucherForm::class => 'payables.pettycash.spend',
        PayablesStart::class => 'payables.supplier.manage',
        SupplierForm::class => 'payables.supplier.manage',
        // A staff member's bank account (P3): the route also needs people.staff.private, and the screen checks both on
        // every request (StaffBankAccountTest walks a manager without it, which no built-in role is).
        StaffBankAccountForm::class => 'people.staff.manage',
        // A staff member's documents (P4): people.staff.private, and the route and the screen also need people.staff.view
        // (ruling T94), both checked on every request (StaffDocumentsTest walks a role with private and without view).
        StaffDocumentForm::class => 'people.staff.private',
        StaffForm::class => 'people.staff.manage',
        StaffPositionForm::class => 'people.staff.manage',
        ChangeSectionForm::class => 'people.student.manage',
        StudentCreate::class => 'people.student.manage',
        StudentEdit::class => 'people.student.manage',
        EnrolForm::class => 'people.student.manage',
        MarkLeftForm::class => 'people.student.manage',
        PromoteForm::class => 'people.enrolment.promote',
        ReadmitForm::class => 'people.student.readmit',
        YearForm::class => 'school.year.manage',
        // The school calendar (A2): its weekdays, the closure form and a closure's delete.
        SchoolCalendarIndex::class => 'school.calendar.manage',
        ClassForm::class => 'school.class.manage',
        SectionForm::class => 'school.class.manage',
        ClassSubjects::class => 'school.subject.manage',
        SubjectForm::class => 'school.subject.manage',
        EventForm::class => 'website.manage',
        // The gallery (W8): the albums list (add, move, delete) and an album's screen (rename, photo panel).
        GalleryAlbum::class => 'website.manage',
        GalleryIndex::class => 'website.manage',
        // Page text (W9): a page's boxes (save draft, publish, discard, a page photo's Try again).
        PageForm::class => 'website.manage',
        // Our People (W10): groups (add, rename, move) and people (save, move, delete, a photo's Try again).
        WebsitePeople::class => 'website.manage',
        PostForm::class => 'website.manage',
        WebsiteStart::class => 'website.manage',
        MoneySettings::class => 'settings.money.manage',
        RoleForm::class => 'school.roles.manage',
        SchoolProfile::class => 'settings.school.manage',
    ]);
});

it('refuses the leave year start, mount and save, to every role without leave.types.manage', function (): void {
    // The Leave types list is a kit table whose own write, the leave year's start month, is saveYearStart(), not a
    // form's save(): opening the list seeds the starting types (T50), which the form walk would read as a write.
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);

    expect(ScreenPermissions::routePermission(LeaveTypes::class))->toBe('leave.types.manage');

    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('leave.types.manage'));
    expect($outsiders)->not->toBeEmpty();

    // Seeded once by the admin, so what follows writes nothing that is allowed.
    ActsInSchool::signedIn($a, $admin);
    Livewire::test(LeaveTypes::class)->assertOk();
    ActsInSchool::none();
    $before = auditCount($a);

    $route = ScreenPermissions::routesOf(LeaveTypes::class)[0];
    foreach ($outsiders as $outsider) {
        expect(RouteWalker::callAs($outsider, $route, RouteWalker::pathFor($route, $a))->getStatusCode())->toBe(403);

        ActsInSchool::signedIn($a, $admin);
        $mounted = Livewire::test(LeaveTypes::class)->assertOk()->set('yearStartMonth', '7');
        ActsInSchool::signedIn($a, $outsider);
        $mounted->call('saveYearStart')->assertForbidden();
        ActsInSchool::none();
    }

    expect(auditCount($a))->toBe($before);
});

it('refuses the leave balances to every role without leave.balance.view_all, and Grant now and Adjust without their own', function (): void {
    // The two screens are on leave.balance.view_all; their writes need their own permission, checked on every request:
    // Grant now (confirmGrant) leave.types.manage, Adjust (saveAdjustment) leave.balance.adjust.
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);
    expect(ScreenPermissions::routePermission(LeaveBalances::class))->toBe('leave.balance.view_all')
        ->and(ScreenPermissions::routePermission(LeaveStaffBalances::class))->toBe('leave.balance.view_all');

    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('leave.balance.view_all'));
    expect($outsiders)->not->toBeEmpty();
    foreach ([LeaveBalances::class, LeaveStaffBalances::class] as $screen) {
        foreach (ScreenPermissions::routesOf($screen) as $route) {
            $path = RouteWalker::pathFor($route, $a);
            foreach ($outsiders as $outsider) {
                expect(RouteWalker::callAs($outsider, $route, $path)->getStatusCode())->toBe(403);
            }
            expect(RouteWalker::callAs($admin, $route, $path)->getStatusCode())->toBe(200);
        }
    }

    // No built-in role sees the balances without managing the types, so Grant now is probed with a custom role that
    // only sees them.
    $email = 'leave-viewer@example.com';
    $staff = inSchool($a, function () use ($email): StaffRecord {
        $role = SchoolRole::factory()->create(['name' => 'Leave viewer']);
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => 'leave.balance.view_all', 'granted' => true]);
        $staff = StaffRecord::factory()->create(['email' => $email]);
        StaffRole::factory()->forRole($role)->create(['staff_id' => $staff->id]);

        return $staff;
    });
    $viewer = app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException('Not an email.'));
    // Every role that sees the balances but may not adjust them (made first: making a user writes audit events).
    $adjusters = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('leave.balance.adjust', has: 'leave.balance.view_all'));
    expect($adjusters)->not->toBeEmpty();
    $before = auditCount($a);

    ActsInSchool::signedIn($a, $admin);
    $grant = Livewire::test(LeaveBalances::class)->assertOk()->assertSee(__('leave.balances.grant_now'))->call('askGrant');
    ActsInSchool::signedIn($a, $viewer);
    $grant->call('confirmGrant')->assertForbidden();
    Livewire::test(LeaveBalances::class)->assertOk()->assertDontSee(__('leave.balances.grant_now'))->call('askGrant')->assertForbidden();

    // Adjust: those roles, and the custom viewer.
    foreach ([...$adjusters, $viewer] as $user) {
        ActsInSchool::signedIn($a, $admin);
        $form = Livewire::test(LeaveStaffBalances::class, ['staff' => $staff])->assertOk()
            ->set('adjustDays', '2')->set('adjustNote', 'Opening balance');
        ActsInSchool::signedIn($a, $user);
        $form->call('saveAdjustment')->assertForbidden();
        Livewire::test(LeaveStaffBalances::class, ['staff' => $staff])->assertOk()->assertDontSee(__('leave.adjust.title', ['year' => 2026]))
            ->assertDontSee(__('leave.adjust.title', ['year' => 2027]));
    }
    ActsInSchool::none();

    expect(inSchool($a, fn (): int => LeaveYearOpening::query()->count() + LeaveLedgerLine::query()->count()))->toBe(0)
        ->and(auditCount($a))->toBe($before);
});

it('refuses the leave requests, route, mount, the dialogs and the decisions, to every role without leave.request.decide', function (): void {
    // The list and the request are on leave.request.decide (Stage 2 part 2 L5). Opening a dialog (askApprove,
    // askReject) and deciding (confirmApprove, confirmReject) check it again on every request, so a page opened by a
    // decider and acted on after the access changed is refused, and nothing is decided.
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);
    expect(ScreenPermissions::routePermission(LeaveRequestsIndex::class))->toBe('leave.request.decide')
        ->and(ScreenPermissions::routePermission(LeaveRequestsShow::class))->toBe('leave.request.decide');

    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('leave.request.decide'));
    expect($outsiders)->not->toBeEmpty();
    $request = inSchool($a, fn (): LeaveRequest => LeaveRequest::factory()->create());
    ActsInSchool::none();
    $before = auditCount($a);

    foreach ($outsiders as $outsider) {
        ActsInSchool::signedIn($a, $outsider);
        Livewire::test(LeaveRequestsIndex::class)->assertForbidden();
        Livewire::test(LeaveRequestsShow::class, ['request' => $request])->assertForbidden();

        foreach (['askApprove', 'askReject', 'confirmApprove', 'confirmReject'] as $method) {
            ActsInSchool::signedIn($a, $admin);
            $page = Livewire::test(LeaveRequestsShow::class, ['request' => $request])->assertOk();
            if (str_starts_with($method, 'confirm')) {
                $page->call(str_replace('confirm', 'ask', $method))->set('reason', 'A reason given');
            }
            ActsInSchool::signedIn($a, $outsider);
            $page->call($method)->assertForbidden();
        }
        ActsInSchool::none();
    }

    expect(inSchool($a, fn (): string => $request->refresh()->status->value))->toBe('waiting')
        ->and(inSchool($a, fn (): int => LeaveLedgerLine::query()->count()))->toBe(0)
        ->and(auditCount($a))->toBe($before);
});

it('refuses the staff attendance to every role without staff.attendance.view, and marking without staff.attendance.mark', function (): void {
    // The staff board (Stage 2 part 2 D1) is neither a kit table nor a form: its write, mark(), needs its own
    // permission, which the route's view permission does not give, so it is pinned here. Refused on mount without
    // view; mark() is refused, on every request, to every role without mark, both on a page it opened itself (with
    // view) and on one opened by the admin.
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);
    expect(ScreenPermissions::routePermission(StaffAttendance::class))->toBe('staff.attendance.view');

    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('staff.attendance.view'));
    expect($outsiders)->not->toBeEmpty()
        ->and(ScreenPermissions::rolesWithout('staff.attendance.mark', has: 'staff.attendance.view'))->toBe([]);
    // No built-in staff role sees the board without marking (support does, and is walked too), so marking is also
    // probed with a custom role that only sees it.
    $email = 'board-viewer@example.com';
    $staff = inSchool($a, function () use ($email): StaffRecord {
        $role = SchoolRole::factory()->create(['name' => 'Board viewer']);
        SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => 'staff.attendance.view', 'granted' => true]);
        $staff = StaffRecord::factory()->create(['email' => $email]);
        StaffRole::factory()->forRole($role)->create(['staff_id' => $staff->id]);

        return $staff;
    });
    $viewers = [app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException('Not an email.'))];
    ActsInSchool::none();
    $viewers[] = ActsInSchool::asSupport($a);
    ActsInSchool::none();
    $before = auditCount($a);

    foreach ($outsiders as $outsider) {
        ActsInSchool::signedIn($a, $outsider);
        Livewire::test(StaffAttendance::class)->assertForbidden();
        ActsInSchool::none();
    }

    foreach ([...$outsiders, ...$viewers] as $user) {
        ActsInSchool::signedIn($a, $admin);
        $page = Livewire::test(StaffAttendance::class)->assertOk();
        ActsInSchool::signedIn($a, $user);
        $page->call('mark', $staff->id, 'present', 'not_marked')->assertForbidden();
        ActsInSchool::none();
    }

    foreach ($viewers as $viewer) {
        ActsInSchool::signedIn($a, $viewer);
        Livewire::test(StaffAttendance::class)->assertOk()->call('mark', $staff->id, 'absent', 'not_marked')->assertForbidden();
        ActsInSchool::none();
    }

    expect(inSchool($a, fn (): int => StaffAttendanceDay::query()->count()))->toBe(0)
        ->and(auditCount($a))->toBe($before);
});

it('refuses the module switches, mount and switch, to every role without settings.modules.manage', function (): void {
    // The Modules screen is neither a kit table nor a form (its write is switch()), so it is pinned here.
    Fixtures::enableSwitchableModules();
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);

    expect(ScreenPermissions::routePermission(Modules::class))->toBe('settings.modules.manage');

    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('settings.modules.manage'));
    expect($outsiders)->not->toBeEmpty();
    $before = auditCount($a);

    foreach ($outsiders as $outsider) {
        ActsInSchool::signedIn($a, $outsider);
        Livewire::test(Modules::class)->assertForbidden();

        ActsInSchool::signedIn($a, $admin);
        $mounted = Livewire::test(Modules::class)->assertOk();
        ActsInSchool::signedIn($a, $outsider);
        $mounted->call('switch', 'anchor', true)->assertForbidden();
        ActsInSchool::none();
    }

    expect(auditCount($a))->toBe($before)
        ->and(inSchool($a, fn (): bool => app(SchoolModules::class)->isOn('anchor')))->toBeFalse();
});

it('refuses the parents with no email list, route and mount, to every role without people.student.manage', function (): void {
    // A read-only list in its own view (each row links several children), neither a kit table nor a form: pinned here.
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);
    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('people.student.manage'));

    expect(ScreenPermissions::routePermission(GuardiansWithoutEmail::class))->toBe('people.student.manage')
        ->and($outsiders)->not->toBeEmpty();

    foreach ($outsiders as $outsider) {
        ActsInSchool::signedIn($a, $outsider);
        Livewire::test(GuardiansWithoutEmail::class)->assertForbidden();

        // Mounted by the admin, then paged by the outsider (the access is resolved per request).
        ActsInSchool::signedIn($a, $admin);
        $mounted = Livewire::test(GuardiansWithoutEmail::class)->assertOk();
        ActsInSchool::signedIn($a, $outsider);
        $mounted->call('nextPage')->assertForbidden();
        ActsInSchool::none();
    }
});

it('refuses the staff page, route and mount, to every role without people.staff.view', function (): void {
    // A read-only page in its own view (P2), neither a kit table nor a form: pinned here. Refused on mount, and on a
    // later request too (the access is resolved per request).
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);
    $staff = RouteWalker::makeIn($a, StaffRecord::class);
    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('people.staff.view'));

    expect(ScreenPermissions::routePermission(StaffShow::class))->toBe('people.staff.view')
        ->and($outsiders)->not->toBeEmpty();

    foreach ($outsiders as $outsider) {
        ActsInSchool::signedIn($a, $outsider);
        Livewire::test(StaffShow::class, ['staff' => $staff])->assertForbidden();

        ActsInSchool::signedIn($a, $admin);
        $mounted = Livewire::test(StaffShow::class, ['staff' => $staff])->assertOk();
        ActsInSchool::signedIn($a, $outsider);
        $mounted->call('$refresh')->assertForbidden();
        ActsInSchool::none();
    }
});

it('refuses the staff page\'s documents, download and void, to every role without people.staff.private', function (): void {
    // The Documents section of the staff page (P4): its buttons are the page's own methods, not a kit table's row
    // actions, so they are pinned here. Each is refused on a page someone who may opened (the access is per request).
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);
    $staff = RouteWalker::makeIn($a, StaffRecord::class);
    $document = inSchool($a, fn (): StaffDocument => StaffDocument::factory()->create(['staff_id' => $staff->getKey()]));
    // Every role that may open the page but not see private details.
    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('people.staff.private', has: 'people.staff.view'));
    expect($outsiders)->not->toBeEmpty();
    $before = auditCount($a);

    foreach ($outsiders as $outsider) {
        foreach (['download', 'askVoidOf'] as $method) {
            ActsInSchool::signedIn($a, $admin);
            $page = Livewire::test(StaffShow::class, ['staff' => $staff])->assertOk();
            ActsInSchool::signedIn($a, $outsider);
            $page->call($method, $document->id)->assertForbidden();
        }
        ActsInSchool::signedIn($a, $admin);
        $page = Livewire::test(StaffShow::class, ['staff' => $staff])->call('askVoidOf', $document->id)->set('reason', 'Not theirs');
        ActsInSchool::signedIn($a, $outsider);
        $page->call('void')->assertForbidden();
        ActsInSchool::none();
    }

    expect(auditCount($a))->toBe($before)
        ->and(inSchool($a, fn (): mixed => StaffDocument::query()->findOrFail($document->id)->voided_at))->toBeNull();
});

it('refuses the attendance reports, route and mount, to every role without attendance.reports.view_own', function (): void {
    // Read-only screens in their own views (B6), neither kit tables nor forms: pinned here. The section page is
    // refused on mount, and on a later request too (the access is resolved per request).
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);
    $section = RouteWalker::makeIn($a, SchoolSection::class);
    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('attendance.reports.view_own'));

    expect(ScreenPermissions::routePermission(AttendanceReports::class))->toBe('attendance.reports.view_own')
        ->and(ScreenPermissions::routePermission(AttendanceSectionReport::class))->toBe('attendance.reports.view_own')
        ->and($outsiders)->not->toBeEmpty();

    foreach ($outsiders as $outsider) {
        ActsInSchool::signedIn($a, $outsider);
        Livewire::test(AttendanceReports::class)->assertForbidden();
        Livewire::test(AttendanceSectionReport::class, ['section' => $section])->assertForbidden();

        ActsInSchool::signedIn($a, $admin);
        $index = Livewire::test(AttendanceReports::class)->assertOk();
        $report = Livewire::test(AttendanceSectionReport::class, ['section' => $section])->assertOk();
        ActsInSchool::signedIn($a, $outsider);
        $index->set('tab', 'absent')->assertForbidden();
        $report->set('kind', 'day')->assertForbidden();
        ActsInSchool::none();
    }
});

it('refuses the chart of accounts\' archive, restore and add bank, mount and act, to every role without ledger.setup.manage', function (): void {
    // The chart is a tree, not a kit table, and its writes are not save(), so it is pinned here as the Modules screen is.
    [$a] = twoSchools();
    $accountant = screenUser($a, Role::Accountant);
    $outsiders = array_map(fn (Role $role): User => screenUser($a, $role), ScreenPermissions::rolesWithout('ledger.setup.manage'));
    inSchool($a, fn () => app(ApplyChartTemplate::class)->handle());
    [$live, $archived] = inSchool($a, function (): array {
        $archived = LedgerAccount::query()->where('code', '1400')->sole();
        $archived->forceFill(['archived_at' => now()])->save();

        return [LedgerAccount::query()->where('code', '1300')->sole(), $archived];
    });

    expect(ScreenPermissions::routePermission(AccountIndex::class))->toBe('ledger.setup.manage')
        ->and($outsiders)->not->toBeEmpty();
    $before = auditCount($a);

    foreach ($outsiders as $outsider) {
        ActsInSchool::signedIn($a, $outsider);
        Livewire::test(AccountIndex::class)->assertForbidden();

        foreach ([['archive', $live->id], ['restore', $archived->id], ['add_bank', '']] as [$question, $id]) {
            // Mounted by the accountant, then asked by the outsider (the access is resolved per request).
            ActsInSchool::signedIn($a, $accountant);
            $mounted = Livewire::test(AccountIndex::class);
            ActsInSchool::signedIn($a, $outsider);
            $mounted->call('askAbout', $question, $id)->assertForbidden();

            // Opened by the accountant, then confirmed by the outsider.
            ActsInSchool::signedIn($a, $accountant);
            $opened = Livewire::test(AccountIndex::class)->call('askAbout', $question, $id)->set('bankName', 'A bank');
            ActsInSchool::signedIn($a, $outsider);
            $opened->call('confirm')->assertForbidden();
        }
        ActsInSchool::none();
    }

    expect(auditCount($a))->toBe($before)
        ->and(inSchool($a, fn (): array => [
            LedgerAccount::query()->whereKey($live->id)->sole()->archived_at,
            LedgerAccount::query()->whereKey($archived->id)->sole()->archived_at !== null,
            LedgerAccount::query()->where('name', 'A bank')->exists(),
        ]))->toBe([null, true, false]);
});

it('has every row action\'s label and confirm message in lang/en.json', function (): void {
    [$a] = twoSchools();
    ActsInSchool::signedIn($a, screenUser($a, Role::SchoolAdmin));
    $actions = [];

    // Every kit table, school web and owner area, archivePair's keys included (they are built, not literals the
    // translation guard can read).
    foreach (KitTables::components(LivewireWalker::components()) as $table) {
        foreach (ScreenPermissions::rowActions($table) as $action) {
            $actions["{$table}.{$action->key}"] = $action;
        }
    }

    // A floor: the Fees lists' archivePair is among them.
    expect($actions)->toHaveKey(FeeHeadIndex::class.'.archive')
        ->and(ScreenPermissions::untranslatedKeys($actions))->toBe([]);
});

it('reports a row action whose label or confirm message is not in lang/en.json (canary)', function (): void {
    $pair = RowAction::archivePair('fixture.things.manage', 'fixture.missing', fn () => null, fn () => null);

    expect(ScreenPermissions::untranslatedKeys(['Fixture.archive' => $pair[0], 'Fixture.restore' => $pair[1]]))->toBe([
        'Fixture.archive: [fixture.missing.archive]',
        'Fixture.archive: [fixture.missing.archive_confirm]',
        'Fixture.restore: [fixture.missing.restore]',
        'Fixture.restore: [fixture.missing.restore_confirm]',
    ]);
});

it('walks the known list screens (floor)', function (): void {
    expect(KitTables::components(LivewireWalker::components()))
        ->toContain(YearIndex::class, ClassIndex::class, SectionIndex::class, SubjectIndex::class, StaffIndex::class, StudentIndex::class);
});

it('puts every table and form screen on a school route or an owner route, so one of the walks checks it', function (): void {
    expect(ScreenPermissions::unroutedScreens(LivewireWalker::components()))->toBe([]);
});

it('reports a kit table on no route (canary)', function (): void {
    expect(ScreenPermissions::unroutedScreens([FixtureTable::class]))->toBe([FixtureTable::class]);
});

it('refuses every owner screen, its row actions and its save to anyone but the platform owner', function (): void {
    [$a] = twoSchools();
    $admin = screenUser($a, Role::SchoolAdmin);
    ActsInSchool::none();
    $owner = platformOwner();
    $before = PlatformAuditEvent::query()->count();
    $schools = School::query()->count();
    $checked = [];

    foreach (ScreenPermissions::screensOf(LivewireWalker::components(), owner: true) as $screen) {
        // A school admin (staff of a school, not the owner) is refused on mount.
        Auth::guard('web')->setUser($admin);
        Livewire::test($screen)->assertForbidden();

        $actions = in_array($screen, KitTables::components([$screen]), true) ? ScreenPermissions::rowActions($screen) : [];
        foreach ($actions as $action) {
            // Mounted by the owner, then called by someone else (the owner check is made on every request).
            foreach (['runRowAction', 'askRowAction'] as $method) {
                Auth::guard('web')->setUser($owner);
                $mounted = Livewire::test($screen)->assertOk();
                Auth::guard('web')->setUser($admin);
                $mounted->call($method, $action->key, $a->id)->assertForbidden();
            }
            // Positive control: the owner's own call gets past the check to the row lookup (no such school: 404).
            Auth::guard('web')->setUser($owner);
            Livewire::test($screen)->call('runRowAction', $action->key, (string) Str::uuid7())->assertNotFound();
            $checked[class_basename($screen).'.'.$action->key] = $action->requiredPermission();
        }

        if (method_exists($screen, 'save')) {
            Auth::guard('web')->setUser($owner);
            $mounted = Livewire::test($screen)->assertOk();
            Auth::guard('web')->setUser($admin);
            $mounted->call('save')->assertForbidden();
            $checked[class_basename($screen).'.save'] = EnsurePlatformOwner::ABILITY;
        }
    }

    ksort($checked);

    expect(PlatformAuditEvent::query()->count())->toBe($before)
        ->and(School::query()->count())->toBe($schools)
        // Pinned: a new owner screen, action or form is added here.
        ->and($checked)->toBe([
            'CreateSchool.save' => 'platform.owner',
            'Schools.activate' => 'platform.owner',
            'Schools.deactivate' => 'platform.owner',
            'Schools.sms_cap' => 'platform.owner',
            'Schools.website_domain' => 'platform.owner',
        ]);
});

/*
 * The Fees approvals screens are routed under one approve permission each (Laravel's `can:` and the route guard rails
 * read one ability), and a write-off's rows sit on the cancellations' screen. So every role granted one Fees approve
 * permission is granted them all (C6 carry, C10a): a grants change that gave a role, say, write-off approval alone
 * would otherwise leave it an approver with no screen.
 */
it('grants the Fees approve permissions to exactly the same roles', function (): void {
    $registry = app(PermissionRegistry::class);
    expect(FeesPermission::APPROVE)->toBe(['fees.concession.approve', 'fees.cancellation.approve', 'fees.writeoff.approve', 'fees.refund.approve', 'fees.deposit.approve']);

    $grants = [];
    foreach (FeesPermission::APPROVE as $permission) {
        expect($registry->permissions())->toHaveKey($permission);
        $grants[$permission] = array_values(array_map(fn (Role $role): string => $role->value, array_filter(Role::cases(), fn (Role $role): bool => $registry->allows($role, $permission))));
    }

    expect(array_values(array_unique($grants, SORT_REGULAR)))->toHaveCount(1)
        ->and($grants['fees.concession.approve'])->not->toBe([]);
});
