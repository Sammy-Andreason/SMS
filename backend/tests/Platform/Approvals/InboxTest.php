<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RequestDepositRelease;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Livewire\Approvals\Adjustments as FeeAdjustmentsPage;
use App\Modules\Fees\Livewire\Approvals\DepositReleases as FeeDepositReleasesPage;
use App\Modules\Fees\Livewire\Approvals\Index as FeeConcessionsPage;
use App\Modules\Fees\Livewire\Approvals\Refunds as FeeRefundsPage;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Leave\Livewire\Requests\Index as LeaveRequestsPage;
use App\Modules\Ledger\Actions\DiscardJournalDraft;
use App\Modules\Ledger\Actions\SubmitBudget;
use App\Modules\Ledger\Actions\SubmitJournalDraft;
use App\Modules\Ledger\Livewire\Approvals\Budgets as BudgetsPage;
use App\Modules\Ledger\Livewire\Approvals\Journals as JournalsPage;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Actions\SwitchPayablesOn;
use App\Modules\Payables\Approvals\BillsQueue;
use App\Modules\Payables\Livewire\Approvals\Bills as BillsPage;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Platform\Approvals\ApprovalQueues;
use App\Platform\Approvals\Contracts\ApprovalQueue;
use App\Platform\Approvals\InboxHomeCard;
use App\Platform\Approvals\Livewire\Inbox;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\Models\SchoolRolePermission;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Modules\ModuleList;
use App\Platform\Money\Money;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use App\Platform\Ui\HomeCards;
use App\Platform\Ui\Navigation;
use App\Platform\Ui\Table\TableView;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\Bills;
use Tests\Support\Budgets;
use Tests\Support\FeeCancellations;
use Tests\Support\FeeConcessions;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\FeePayments;
use Tests\Support\FeeRefunds;
use Tests\Support\ManualJournals;

/*
 * The approvals inbox (plan M5, E5): one page listing, for the signed-in user, every module's queue they may decide with
 * how many wait in it (never their own), a link to the module's own page; the shell's "Approvals (n)" and the home card.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * A school with Fees, Payables and the Ledger on, and one document of each kind waiting, each made by the accountant:
 * a concession, a write-off request, a refund, a release of a security deposit (pilot plan B2.4b), a bill above the
 * limit, a manual journal (approval switched on) and a budget. A
 * principal and a user who is both accountant and principal; nobody is left signed in.
 *
 * @return array{school: School, accountant: User, principal: User, both: User, karma: Enrolment, line: FeePaymentLine}
 */
function ibSchool(): array
{
    ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'section' => $section, 'line' => $line] = FeeRefunds::school();
    $both = FeeConcessions::userWith($school, Role::Accountant, Role::Principal);
    ActsInSchool::signedIn($school, $principal);
    app(SaveSetting::class)->handle(JournalDraft::NEEDS_APPROVAL_SETTING, true);

    ActsInSchool::signedIn($school, $accountant);
    app(SwitchPayablesOn::class)->handle();
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeDues::generate($karma, '2026-04-01');
    FeeConcessions::propose($karma);
    app(RequestWriteOff::class)->handle(FeeCancellations::chargeFor($karma, '2026-04-01'), Money::ngultrum(1_000), 'The family cannot pay');
    FeeRefunds::request($line, 2_000);
    ibDepositRelease($line->student_id, 'BT-6001');
    Bills::submitted(Bills::supplier(), 20_000, 'INV-1');
    app(SubmitJournalDraft::class)->handle(ManualJournals::stationery('2026-11-10'));
    ibBudget('Budget 2026');
    ActsInSchool::none();

    return ['school' => $school, 'accountant' => $accountant, 'principal' => $principal, 'both' => $both, 'karma' => $karma, 'line' => $line];
}

/** A security deposit of Nu. 12,500 for $studentId, and Nu. 1,000 of it asked back, by whoever is signed in. */
function ibDepositRelease(string $studentId, string $ref): void
{
    app(RecordDeposit::class)->handle(new RecordDepositInput((string) Str::uuid7(), $studentId, Money::ngultrum(12_500), CarbonImmutable::parse('2026-03-12'), PaymentMethod::BankTransfer, FeePayments::account(), $ref));
    app(RequestDepositRelease::class)->handle($studentId, Money::ngultrum(1_000), Money::zero(), Money::zero(), 'The student has left');
}

/** A budget for the books' year with fees for the year, named $name, submitted by whoever is signed in. */
function ibBudget(string $name): void
{
    $year = FiscalYear::query()->orderByDesc('starts_on')->firstOrFail();
    app(SubmitBudget::class)->handle(Budgets::save([Budgets::yearly('4010', 1_200_000)], $year->starts_on->toDateString(), $name));
}

/** The request's own access (ActsInSchool::signedIn binds it). */
function ibAccess(): AccessContext
{
    return AccessContext::current() ?? throw new LogicException('Nobody is signed in.');
}

/**
 * What the inbox counts for $user in $school, by queue key (a fresh read).
 *
 * @return array<string, int>
 */
function ibCounts(School $school, User $user): array
{
    ActsInSchool::signedIn($school, $user);
    app(ApprovalQueues::class)->forget();
    $counts = [];
    foreach (app(ApprovalQueues::class)->for(ibAccess()) as $queue) {
        $counts[$queue->key()] = app(ApprovalQueues::class)->count(ibAccess(), $queue) ?? throw new LogicException("{$queue->key()} failed to count");
    }

    return $counts;
}

/**
 * The rows each module's own approvals page shows $user, by the queue key that counts them.
 *
 * @return array<string, int>
 */
function ibPageRows(School $school, User $user): array
{
    ActsInSchool::signedIn($school, $user);
    $rows = [];
    foreach (['fees.concessions' => FeeConcessionsPage::class, 'fees.adjustments' => FeeAdjustmentsPage::class, 'fees.refunds' => FeeRefundsPage::class, 'fees.deposit_releases' => FeeDepositReleasesPage::class, 'leave.requests' => LeaveRequestsPage::class, 'payables.bills' => BillsPage::class, 'ledger.journals' => JournalsPage::class, 'ledger.budgets' => BudgetsPage::class] as $key => $page) {
        $table = Livewire::test($page)->viewData('table');
        $rows[$key] = $table instanceof TableView ? count($table->rows) : throw new LogicException("{$page} shows no table");
    }

    return $rows;
}

it('the inbox lists only what this user may approve', function (): void {
    ['school' => $school, 'principal' => $principal, 'accountant' => $accountant] = ibSchool();

    // The principal decides every kind: one of each waits, as many as each module's own page shows them. Leave is
    // always on, so its queue is listed with none waiting (Stage 2 part 2 L5).
    expect(ibCounts($school, $principal))->toBe(['fees.concessions' => 1, 'fees.adjustments' => 1, 'fees.refunds' => 1, 'fees.deposit_releases' => 1, 'leave.requests' => 0, 'ledger.journals' => 1, 'ledger.budgets' => 1, 'payables.bills' => 1])
        ->and(ibCounts($school, $principal))->toEqualCanonicalizing(ibPageRows($school, $principal))
        ->and(app(ApprovalQueues::class)->total(ibAccess()))->toBe(7);

    // The page: each queue with its count and a link to the module's own page.
    ActsInSchool::signedIn($school, $principal);
    Livewire::test(Inbox::class)->assertOk()
        ->assertSee(__('approvals.queue.fees.concessions'))->assertSee(__('approvals.queue.payables.bills'))->assertSee(__('approvals.queue.ledger.journals'))->assertSee(__('approvals.queue.ledger.budgets'))
        ->assertSee(route('payables.approvals', ['school' => $school]))->assertSee(route('ledger.approvals.journals', ['school' => $school]))->assertSee(route('ledger.approvals.budgets', ['school' => $school]))
        ->assertSee(route('fees.approvals.refunds', ['school' => $school]));

    // The accountant decides none of them.
    expect(ibCounts($school, $accountant))->toBe([]);

    // Payables off: its queue is gone.
    ActsInSchool::signedIn($school, ActsInSchool::setupAdmin($school));
    inSchool($school, fn () => SchoolModule::query()->where('module_key', 'payables')->update(['enabled_at' => null]));
    app(SchoolModules::class)->forget();
    expect(array_keys(ibCounts($school, $principal)))->not->toContain('payables.bills');
});

it('the inbox never counts the user\'s own request', function (): void {
    ['school' => $school, 'principal' => $principal, 'both' => $both, 'karma' => $karma, 'line' => $line] = ibSchool();

    // The user who is both accountant and principal makes one more of each kind.
    ActsInSchool::signedIn($school, $both);
    FeeConcessions::propose($karma, '0.5', type: 'Staff child');
    app(RequestWriteOff::class)->handle(FeeCancellations::chargeFor($karma, '2026-03-01'), Money::ngultrum(500), 'Hardship');
    FeeRefunds::request($line->refresh(), 1_000);
    ibDepositRelease($karma->student_id, 'BT-6002');
    Bills::submitted(Bills::supplier('Norbu Traders'), 15_000, 'INV-2');
    app(SubmitJournalDraft::class)->handle(ManualJournals::stationery('2026-11-11', 500));
    ibBudget('Budget 2026 by both');

    // The principal sees two of each; the one who made them only the accountant's, as the modules' own pages do.
    expect(array_values(ibCounts($school, $principal)))->toBe([2, 2, 2, 2, 0, 2, 2, 2])
        ->and(ibCounts($school, $both))->toBe(['fees.concessions' => 1, 'fees.adjustments' => 1, 'fees.refunds' => 1, 'fees.deposit_releases' => 1, 'leave.requests' => 0, 'ledger.journals' => 1, 'ledger.budgets' => 1, 'payables.bills' => 1])
        ->and(ibCounts($school, $both))->toEqualCanonicalizing(ibPageRows($school, $both))
        ->and(app(ApprovalQueues::class)->total(ibAccess()))->toBe(7);

    // The shell says so, and the home card lists each queue.
    ActsInSchool::signedIn($school, $both);
    app(ApprovalQueues::class)->forget();
    expect(collect(app(Navigation::class)->for(ibAccess()))->pluck('route')->all())->toContain('approvals.inbox');
    $card = collect(app(HomeCards::class)->for(ibAccess()))->firstWhere('title', __('approvals.home.title'));
    $items = is_array($card) ? $card['items'] : [];
    // Eight queues, the leave requests with none waiting.
    expect($items)->toHaveCount(8)
        ->and(array_sum(array_column($items, 'count')))->toBe(7);
    http()->actingAs($both)->get("/s/{$school->slug}/approvals")->assertOk()->assertSee('Approvals (7)');
});

it('a user with nothing to approve has no inbox', function (): void {
    ['school' => $school, 'accountant' => $accountant] = ibSchool();
    $fresh = School::factory()->create();
    $principal = ActsInSchool::userWithRole($fresh, Role::Principal);
    ActsInSchool::none();
    // A custom role that may approve bills, in that school, where Payables is off.
    $email = 'bill-approver@example.com';
    inSchool($fresh, function () use ($email): void {
        $role = SchoolRole::factory()->create(['name' => 'Bill approver']);
        foreach (['payables.bill.approve', PermissionRegistry::APPROVALS_VIEW] as $permission) {
            SchoolRolePermission::factory()->create(['role_id' => $role->id, 'permission' => $permission, 'granted' => true]);
        }
        $staff = Staff::factory()->create(['email' => $email]);
        StaffRole::factory()->forRole($role)->create(['staff_id' => $staff->id]);
    });
    $billApprover = app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException('Not an email.'));
    ActsInSchool::none();

    // The accountant and a facilitator hold no queue's permission: refused, and no entry, card or count.
    foreach ([$accountant, ActsInSchool::userWithRole($school, Role::Facilitator)] as $user) {
        ActsInSchool::none();
        http()->actingAs($user)->get("/s/{$school->slug}/approvals")->assertForbidden();
        ActsInSchool::signedIn($school, $user);
        app(ApprovalQueues::class)->forget();
        DB::enableQueryLog();
        DB::flushQueryLog();
        expect(app(ApprovalQueues::class)->total(ibAccess()))->toBe(0)
            ->and(DB::getQueryLog())->toBe([]);
        DB::disableQueryLog();
        expect(collect(app(Navigation::class)->for(AccessContext::current() ?? throw new LogicException))->pluck('route')->all())->not->toContain('approvals.inbox');
    }

    // The accountant's home: no inbox card (a card with nothing to list is left out), and the Fees card still there.
    ActsInSchool::signedIn($school, $accountant);
    $titles = array_column(app(HomeCards::class)->for(ibAccess()), 'title');
    expect($titles)->not->toContain(__('approvals.home.title'))->toContain(__('fees.attention.home.title'));

    // A principal of a school where no switchable module is on still decides leave (always on, Stage 2 part 2 L5):
    // the inbox opens with the leave requests, none waiting.
    ActsInSchool::none();
    http()->actingAs($principal)->get("/s/{$fresh->slug}/approvals")->assertOk()->assertSee(__('approvals.queue.leave.requests'));

    // One who may approve bills only, with Payables off: no queue, so the inbox is not found, and nothing is counted.
    ActsInSchool::none();
    http()->actingAs($billApprover)->get("/s/{$fresh->slug}/approvals")->assertNotFound();
    ActsInSchool::signedIn($fresh, $billApprover);
    app(ApprovalQueues::class)->forget();
    app(SchoolModules::class)->row('ledger');
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(app(ApprovalQueues::class)->total(ibAccess()))->toBe(0)
        ->and(collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'count('))->all())->toBe([]);
    DB::disableQueryLog();
    Livewire::test(Inbox::class)->assertNotFound();
});

it('counts once per queue for a request, however often the shell, the card and the page ask', function (): void {
    ['school' => $school, 'principal' => $principal] = ibSchool();
    ActsInSchool::signedIn($school, $principal);
    app(ApprovalQueues::class)->forget();
    app(ApprovalQueues::class)->for(ibAccess());

    DB::enableQueryLog();
    DB::flushQueryLog();
    app(ApprovalQueues::class)->total(ibAccess());
    app(ApprovalQueues::class)->total(ibAccess());
    $counts = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'count('))->count();
    DB::disableQueryLog();

    // Eight queues, the leave requests' included.
    expect($counts)->toBe(8);
});

it('approvals.view is held by every role that may decide a queue, and by no other', function (): void {
    $registry = app(PermissionRegistry::class);
    $permissions = [];
    foreach (app(ModuleList::class)->all as $manifest) {
        foreach ($manifest->approvals as $class) {
            $queue = app($class);
            $permissions[] = $queue instanceof ApprovalQueue ? $queue->permission() : throw new LogicException("{$class} is no ApprovalQueue");
        }
    }
    expect($permissions)->not->toBe([]);

    foreach (Role::cases() as $role) {
        $decides = array_filter($permissions, fn (string $permission): bool => $registry->allows($role, $permission)) !== [];
        expect($registry->allows($role, PermissionRegistry::APPROVALS_VIEW))->toBe($decides, "{$role->value} holds approvals.view: ".($decides ? 'it should' : 'it should not'));
    }
});

it('never counts another school\'s documents, nor a rejected or a discarded one', function (): void {
    ['school' => $school, 'principal' => $principal, 'accountant' => $accountant] = ibSchool();
    $before = ibCounts($school, $principal);

    // Another school's accountant asks for a bill above the limit there.
    ActsInSchool::none();
    [$other] = Bills::books();
    Bills::submitted(Bills::supplier(), 25_000, 'OTHER-1');

    // Here: a bill rejected by the principal, and a journal the accountant discarded.
    ActsInSchool::signedIn($school, $accountant);
    $rejected = Bills::submitted(Bills::supplier('Norbu Traders'), 12_000, 'INV-9');
    $discarded = app(SubmitJournalDraft::class)->handle(ManualJournals::stationery('2026-11-12', 300));
    app(DiscardJournalDraft::class)->handle($discarded, 'Entered twice');
    ActsInSchool::signedIn($school, $principal);
    app(RejectBill::class)->handle($rejected, 'Not ours');

    expect(ibCounts($school, $principal))->toBe($before)
        ->and(ibCounts($school, $principal))->toEqualCanonicalizing(ibPageRows($school, $principal))
        ->and($other->id)->not->toBe($school->id);
});

it('a queue whose count fails is reported and left out, and every page still opens', function (): void {
    ['school' => $school, 'principal' => $principal] = ibSchool();
    Exceptions::fake();
    // The bills queue's table is unreadable, as mid-migration. Faked with a plain RuntimeException: in a test the page
    // runs inside the test's transaction, where a real SQL failure would abort it; in production page loads are not
    // wrapped in one (the school is set per session), so a real failure is caught the same way.
    app()->bind(BillsQueue::class, fn (): ApprovalQueue => new class implements ApprovalQueue
    {
        public function key(): string
        {
            return 'payables.bills';
        }

        public function label(): string
        {
            return 'Supplier bills';
        }

        public function permission(): string
        {
            return 'payables.bill.approve';
        }

        public function count(): int
        {
            throw new RuntimeException('relation "bills" does not exist');
        }

        public function url(): string
        {
            return 'payables.approvals';
        }
    });

    ActsInSchool::signedIn($school, $principal);
    app(ApprovalQueues::class)->forget();
    expect(array_column(app(ApprovalQueues::class)->items(ibAccess()), 'label'))->not->toContain('Supplier bills')->toHaveCount(7)
        ->and(app(ApprovalQueues::class)->total(ibAccess()))->toBe(6)
        ->and(array_map(fn (ApprovalQueue $queue): string => $queue->key(), app(ApprovalQueues::class)->for(ibAccess())))->not->toContain('payables.bills');
    Exceptions::assertReported(RuntimeException::class);

    ActsInSchool::none();
    http()->actingAs($principal)->get("/s/{$school->slug}")->assertOk()->assertSee('Approvals (6)');
    http()->actingAs($principal)->get("/s/{$school->slug}/approvals")->assertOk()->assertDontSee('Supplier bills');
});

it('a user whose every queue fails to count sees no inbox entry, and the inbox is not found (Phase E review m10)', function (): void {
    ['school' => $school, 'principal' => $principal] = ibSchool();
    Exceptions::fake();
    // Every queue's table is unreadable, as mid-migration; each keeps its key, permission and page.
    foreach (app(ModuleList::class)->all as $manifest) {
        foreach ($manifest->approvals as $class) {
            $real = app($class);
            if (! $real instanceof ApprovalQueue) {
                throw new LogicException("{$class} is no ApprovalQueue");
            }
            app()->bind($class, fn (): ApprovalQueue => new class($real) implements ApprovalQueue
            {
                public function __construct(private ApprovalQueue $real) {}

                public function key(): string
                {
                    return $this->real->key();
                }

                public function label(): string
                {
                    return $this->real->label();
                }

                public function permission(): string
                {
                    return $this->real->permission();
                }

                public function count(): int
                {
                    throw new RuntimeException('relation does not exist');
                }

                public function url(): string
                {
                    return $this->real->url();
                }
            });
        }
    }

    ActsInSchool::signedIn($school, $principal);
    app(ApprovalQueues::class)->forget();
    expect(collect(app(Navigation::class)->for(ibAccess()))->pluck('route')->all())->not->toContain('approvals.inbox');

    ActsInSchool::none();
    http()->actingAs($principal)->get("/s/{$school->slug}/approvals")->assertNotFound();
});

it('counts only for the request\'s own access: the card given another viewer lists nothing', function (): void {
    ['school' => $school, 'principal' => $principal, 'both' => $both] = ibSchool();
    $other = ActsInSchool::signedIn($school, $both);
    ActsInSchool::signedIn($school, $principal);
    app(ApprovalQueues::class)->forget();

    expect(app(InboxHomeCard::class)->items($other))->toBe([])
        ->and(app(InboxHomeCard::class)->items(ibAccess()))->toHaveCount(8)
        ->and(app(ApprovalQueues::class)->total($other))->toBe(0);
});
