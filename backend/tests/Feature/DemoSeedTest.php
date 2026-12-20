<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Jobs\MatchBankLinesJob;
use App\Modules\Fees\Actions\SaveReminderSettings;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Ledger\FeesCloseChecks;
use App\Modules\Fees\Ledger\FeesSubledgerChecks;
use App\Modules\Fees\Livewire\Payments\Record;
use App\Modules\Fees\Livewire\Reminders;
use App\Modules\Fees\Livewire\StudentFees;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\Queries\PlanDiscountOffers;
use App\Modules\Fees\RefundStatus;
use App\Modules\Fees\Reports\FeeReports;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Fees\Support\DiscountRate;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\Fees\Support\ReminderSettings;
use App\Modules\Fees\Support\ReminderText;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SubledgerCheck;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\PayablesPermission;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffRole;
use App\Modules\People\Models\Student;
use App\Modules\School\AcademicYearStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Modules\School\Models\Section;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\Models\SchoolRole;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Database\DefinerFunctions;
use App\Platform\Database\SchemaInspector;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Money\Money;
use App\Platform\Reporting\ReportRegistry;
use App\Platform\Settings\SchoolModules;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\ActsInSchool;
use Tests\Support\DemoSeed;
use Tests\Support\ModelWalker;

/*
 * The two-school demo seed (Task 21): two usable schools written through the Actions, the pilot's money side tied
 * to its books, and the isolation guard rails holding on what it wrote.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-18 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/**
 * @param  array<string, Money>  $money
 * @return array<string, string>
 */
function demoFormatted(array $money): array
{
    return array_map(fn (Money $amount): string => $amount->format(), $money);
}

/**
 * In the current school (the pilot): receivable, advance and security deposits per student in the books equal what
 * Fees says, and each of Fees' subledger checks finds nothing ("ties receivable, advance and deposits per student to
 * the books at nothing in the seeded pilot", pilot plan B2.6).
 */
function demoTies(): void
{
    $books = fn (string $key): array => demoFormatted(app(PartyBalances::class)->balances($key, PartyKind::Student));
    $receivable = $books(ChargeIssued::RECEIVABLE);
    $advance = $books(PaymentRecorded::ADVANCE);
    $outstanding = demoFormatted(Outstanding::perStudent());
    $held = demoFormatted(Outstanding::advancePerStudent(RefundStatus::booked()));
    ksort($receivable);
    ksort($advance);
    ksort($outstanding);
    ksort($held);

    // The security deposits too (pilot plan B2.6): what each student's deposit holds in the books is what Fees says.
    $deposits = $books(DepositReceived::HELD);
    $depositsHeld = demoFormatted(DepositsHeld::perStudent());
    ksort($deposits);
    ksort($depositsHeld);

    expect($receivable)->not->toBe([])->toBe($outstanding)
        ->and($advance)->toBe($held)
        ->and($deposits)->not->toBe([])->toBe($depositsHeld)
        ->and(array_map(fn (SubledgerCheck $check): array => $check->run(), app(FeesSubledgerChecks::class)->checks()))->toBe([[], [], []]);
}

/** How many staff of the current school hold $role. */
function demoStaffWith(Role $role): int
{
    return StaffRole::query()->where('role', $role)->count();
}

/** Two usable schools, nobody left signed in, every audit row naming who acted. */
function demoUsableSchools(School $pilot, School $second): void
{
    // The seeder signs everyone out again: nobody is left signed in, and no school access is left bound.
    expect(Auth::guard('web')->user())->toBeNull()
        ->and(app()->bound(AccessContext::class))->toBeFalse();

    expect([$pilot->name, $second->name])->toBe(['Demo Pilot School', 'Second Demo School'])
        ->and(User::query()->where('is_platform_owner', true)->whereIn('id', UserIdentifier::query()->where('value', DemoSeeder::OWNER_EMAIL)->select('user_id'))->exists())->toBeTrue();

    foreach ([$pilot, $second] as $school) {
        inSchool($school, function () use ($school, $pilot): void {
            $year = AcademicYear::query()->where('status', AcademicYearStatus::Current)->sole();
            $sections = Section::query()->where('academic_year_id', $year->id)->get();
            // Siblings: guardians linked to two children.
            $siblingGuardians = Guardian::query()->withCount('students')->get()->filter(fn (Guardian $guardian): bool => $guardian->students_count === 2)->count();
            $facilitatorIds = Staff::query()->whereIn('id', StaffRole::query()->where('role', Role::Facilitator)->select('staff_id'))->pluck('id')->all();

            expect(SchoolClass::query()->orderBy('position')->pluck('name')->all())->toBe(DemoSeeder::CLASSES)
                ->and($sections->pluck('name')->unique()->all())->toBe(['A'])
                ->and($sections)->toHaveCount(9)
                // Each section's class facilitator is one of the three facilitators, and each facilitates some.
                ->and($sections->pluck('class_facilitator_staff_id')->unique()->sort()->values()->all())->toEqualCanonicalizing($facilitatorIds)
                ->and(demoStaffWith(Role::SchoolAdmin))->toBe(1)
                ->and(demoStaffWith(Role::Facilitator))->toBe(3)
                // The pilot's 21st, who joined mid-year (not-done list, item A), has a guardian of their own.
                ->and(Student::query()->count())->toBe($school->is($pilot) ? 21 : 20)
                // The pilot's leaver (pilot plan F3.2) has left; its returner is back; its joiner is in.
                ->and(Enrolment::query()->where('academic_year_id', $year->id)->where('status', EnrolmentStatus::Active)->count())->toBe(20)
                ->and(Guardian::query()->count())->toBe($school->is($pilot) ? 19 : 18)
                ->and($siblingGuardians)->toBe(2)
                ->and(Student::query()->whereDoesntHave('guardians')->count())->toBe(0)
                // The guardian in both schools: one record here, on one child.
                ->and(Guardian::query()->where('phone', DemoSeeder::SHARED_PHONE)->withCount('students')->sole()->students_count)->toBe(1)
                ->and(Student::query()->where('login_enabled', true)->count())->toBe($school->is($pilot) ? 1 : 0)
                // Both schools keep books (G6): an accountant and a principal each.
                ->and(demoStaffWith(Role::Accountant))->toBe(1)
                ->and(demoStaffWith(Role::Principal))->toBe(1)
                ->and(app(SchoolModules::class)->isOn('fees'))->toBe($school->is($pilot));
        });
    }

    // One login, two schools: the shared guardian's phone finds a guardian in each (Task 17 shows them in the app).
    $guardianUser = app(IdentityBinder::class)->onVerified(Identifier::parse(DemoSeeder::SHARED_PHONE) ?? throw new LogicException('phone'));
    // The seed's rows are written by each school's admin, accountant and principal: every audit row names who acted,
    // but the matcher each statement import queues (G6), which is the system's own run, as the nightly one is.
    foreach ([$pilot, $second] as $school) {
        expect(inSchool($school, fn (): int => AuditEvent::query()->whereNull('actor_user_id')->where('action', '<>', RunMatcher::AUDIT)->count()))->toBe(0, $school->slug);
    }
    foreach ([$pilot, $second] as $school) {
        expect(inSchool($school, fn (): int => DB::table('school_logins')->where('user_id', $guardianUser->id)->where('subject_kind', 'guardian')->count()))->toBe(1, $school->slug);
    }

}

/** Seeded once: a second run finds the schools and adds nothing. */
function demoSeedsOnce(): void
{
    $counts = [School::query()->count(), User::query()->count()];
    DemoSeed::run();
    expect([School::query()->count(), User::query()->count()])->toBe($counts);
}

/**
 * The pilot's money side set up and tied through the Actions, nothing sent (the queue is faked before the seed), and
 * the second school without fees.
 */
function demoMoneySide(School $pilot, School $second): void
{
    // Carry 3: nothing that sends is queued, so no text and no email leaves the seed. Each statement import queues
    // the matcher for its bank (G6), which sends nothing; the seeder runs the matcher itself.
    expect(array_keys(Queue::pushedJobs()))->toBe([MatchBankLinesJob::class]);
    expect(Artisan::call('ledger:verify', ['--school' => DemoSeeder::PILOT]))->toBe(0, Artisan::output());

    inSchool($pilot, function (): void {
        $plans = FeeEnrolmentPlan::query()->get()->countBy(fn (FeeEnrolmentPlan $row): string => $row->plan->value)->all();
        $payments = FeePayment::query()->whereNot('method', PaymentMethod::Opening)->with('lines')->get();
        // The pilot school's fee document for 2026: tuition Nu. 150,000 a year, so Nu. 12,500 a month, 75,000 a
        // half-year and 150,000 a year (the annual plan's charged at full price, its discount to be earned: F2.4).
        $head = fn (string $code): string => FeeHead::query()->where('code', $code)->sole()->id;
        $prices = FeeCharge::query()->where('source', 'schedule')->where('fee_head_id', $head('TUI'))->get()
            ->map(fn (FeeCharge $charge): array => [$charge->months, $charge->amount->format()])->unique()->sortBy(0)->values()->all();

        // What each student was charged once for a head: [how many students, the amounts].
        $once = function (string $code) use ($head): array {
            $charges = FeeCharge::query()->where('fee_head_id', $head($code))->get();

            return [$charges->pluck('student_id')->unique()->count(), $charges->count(), $charges->map(fn (FeeCharge $charge): string => $charge->amount->format())->unique()->values()->all()];
        };
        $students = Student::query()->count();

        // The leaver's March and April, Nu. 25,000; an instalment of three months; the joiner's year from November, four
        // months, Nu. 50,000 (not-done list, item A); a half-year; a year. Nobody pays month by month.
        expect($prices)->toBe([[2, 'Nu. 25,000.00'], [3, 'Nu. 37,500.00'], [4, 'Nu. 50,000.00'], [6, 'Nu. 75,000.00'], [12, 'Nu. 150,000.00']])
            ->and(FeeHead::query()->where('code', 'TUI')->sole()->name)->toBe('School fee')
            ->and(app(Settings::class)->string('fees.default_plan'))->toBe('quarterly')
            ->and($plans['monthly'] ?? 0)->toBe(0)
            // The admission fee of Nu. 2,000, once, on each student's first enrolment; and the additional learning
            // resource fee of Nu. 2,000, once a year, on the head the standard list calls Development.
            ->and($once('ADM'))->toBe([$students, $students, ['Nu. 2,000.00']])
            ->and($once('DEV'))->toBe([$students, $students, ['Nu. 2,000.00']])
            ->and(FeeHead::query()->where('code', 'DEV')->sole()->name)->toBe('Additional learning resource fee')
            ->and($plans['half_yearly'] ?? 0)->toBe(3)
            ->and($plans['annual'] ?? 0)->toBe(5)
            ->and($plans['quarterly'] ?? 0)->toBe(13)
            ->and(FeeConcession::query()->whereNotNull('decided_at')->count())->toBe(3)
            ->and(FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Concession)->count())->toBeGreaterThan(0)
            ->and(FeeCharge::query()->where('source', 'opening')->count())->toBe(1)
            ->and(FeePayment::query()->where('method', PaymentMethod::Opening)->count())->toBe(1)
            ->and($payments->map(fn (FeePayment $payment): string => $payment->method->value)->unique()->sort()->values()->all())->toBe(['cash', 'mbob', 'mpay'])
            // One payment shared by a sibling pair; the dues for months to date charged.
            ->and($payments->filter(fn (FeePayment $payment): bool => $payment->lines->count() === 2)->count())->toBe(1)
            ->and(FeeCharge::query()->where('source', 'schedule')->count())->toBeGreaterThan(20)
            // The overpaid payment's Nu. 4,000 is held in advance; the opening credit was applied to dues as they were made.
            ->and(array_values(demoFormatted(Outstanding::advancePerStudent())))->toBe(['Nu. 4,000.00'])
            ->and(FeeAllocation::query()->where('at_receipt', false)->count())->toBeGreaterThan(0)
            // Two parents' payment proof waiting in the accountant's queue (plan, Phase F end), each sent from the app
            // by the child's guardian, with a screenshot. They post nothing until confirmed.
            ->and(FeePaymentClaim::query()->where('status', ClaimStatus::Waiting)->with('student')->orderBy('journal_key')->get()
                ->map(fn (FeePaymentClaim $claim): array => [$claim->student->first_name, $claim->amount->format(), $claim->method->value, $claim->screenshot()->exists()])->all())
            ->toBe([['Tshering', 'Nu. 12,500.00', 'mbob', true], ['Tandin', 'Nu. 12,500.00', 'mpay', true]])
            // Each proof is for a child who owes at least what it says was paid (pilot browser test, minor 26).
            ->and(FeePaymentClaim::query()->where('status', ClaimStatus::Waiting)->get()
                ->filter(fn (FeePaymentClaim $claim): bool => (Outstanding::perStudent()[$claim->student_id] ?? Money::zero())->compare($claim->amount) < 0)->count())->toBe(0)
            ->and(FeePaymentClaim::query()->whereNot('status', ClaimStatus::Waiting)->count())->toBe(0);
        demoTies();
    });
    // The second school keeps books but not fees: nothing of Fees there to tie.
    expect(inSchool($second, fn (): int => FeeCharge::query()->count()))->toBe(0);
}

/**
 * "Seeds the standard deposit of Nu. 12,500, deposits for some students each with a DEP number, and one release of a
 * leaver approved and paid" (pilot plan B2.6): three received today and the leaver's, each with its DEP- number, two
 * brought from the old books, and the leaver's released, Nu. 10,000 paid back by transfer under an RF- number and
 * Nu. 2,500 kept for damages, which is income of the school.
 */
function demoDeposits(School $pilot): void
{
    inSchool($pilot, function (): void {
        $deposits = FeeDeposit::query()->orderBy('receipt_no')->get();
        $received = $deposits->where('kind', DepositKind::Received);
        $release = FeeDepositRelease::query()->sole();
        $owed = fn (string $code): mixed => dbRow('select coalesce(sum(l.credit_amount - l.debit_amount), 0)::bigint as owed from journal_lines l join ledger_accounts a on a.id = l.account_id where a.code = ?', [$code])['owed'] ?? null;

        expect(app(Settings::class)->moneyOrNull('fees.deposit.amount')?->format())->toBe('Nu. 12,500.00')
            // The deposit is paid back only against no dues (the accountant's answer 10): the family settled first.
            ->and(app(Settings::class)->bool(DepositNumbers::REFUND_NEEDS_NO_DUES_SETTING))->toBeTrue()
            ->and((Outstanding::perStudent()[$release->student_id] ?? Money::zero())->format())->toBe('Nu. 0.00')
            ->and($received->pluck('receipt_no')->values()->all())->toBe(['DEP-2026-000001', 'DEP-2026-000002', 'DEP-2026-000003', 'DEP-2026-000004'])
            ->and($deposits->where('kind', DepositKind::Opening)->count())->toBe(2)
            ->and($deposits->map(fn (FeeDeposit $deposit): string => $deposit->amount->format())->unique()->values()->all())->toBe(['Nu. 12,500.00'])
            ->and($deposits->whereNotNull('voided_at')->count())->toBe(0)
            ->and([$release->status, $release->refund_amount->format(), $release->damages_amount->format(), $release->fees_amount->format()])->toBe([DepositReleaseStatus::Paid, 'Nu. 10,000.00', 'Nu. 2,500.00', 'Nu. 0.00'])
            ->and($release->refund_no)->toStartWith('RF-')
            ->and($release->submitted_by_user_id)->not->toBe($release->decided_by_user_id)
            // Five held in full, the leaver's released in full: Nu. 62,500 in the books, student by student.
            ->and(array_values(demoFormatted(DepositsHeld::perStudent())))->toBe(array_fill(0, 5, 'Nu. 12,500.00'))
            ->and($owed('2400'))->toBe(62_500_00)
            ->and($owed('4295'))->toBe(2_500_00);
    });
}

/**
 * The pilot's four instalments are charged on 3 March, 1 April, 1 July and 1 October 2026 and due on 9 March, 7 April,
 * 7 July and 7 October (the accountant's answer 17 of 21 December 2026), and the second half-yearly instalment on
 * 1 July (pilot plan F1.2): the school's own dates, moved on the calendar before any charge used its rows. The other
 * rows keep the default's dates.
 */
function demoPilotDates(School $pilot): void
{
    inSchool($pilot, function (): void {
        $year = AcademicYear::query()->where('status', AcademicYearStatus::Current)->sole();
        $rows = fn (FeePlan $plan): array => FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', $plan)->orderBy('seq')->get()
            ->map(fn (FeePlanInstalment $row): array => [$row->covers_from->toDateString(), $row->issue_on->toDateString(), $row->due_on->toDateString()])->all();

        expect($rows(FeePlan::Quarterly))->toBe([
            ['2026-03-01', '2026-03-03', '2026-03-09'],
            ['2026-06-01', '2026-04-01', '2026-04-07'],
            ['2026-09-01', '2026-07-01', '2026-07-07'],
            ['2026-12-01', '2026-10-01', '2026-10-07'],
        ])
            ->and($rows(FeePlan::HalfYearly))->toBe([
                ['2026-03-01', '2026-03-01', '2026-03-10'],
                ['2026-09-01', '2026-07-01', '2026-07-10'],
            ])
            ->and($rows(FeePlan::Annual))->toBe([['2026-03-01', '2026-03-01', '2026-03-10']])
            ->and($rows(FeePlan::Monthly)[8])->toBe(['2026-11-01', '2026-11-01', '2026-11-10']);
    });
}

/**
 * "Seeds one quarterly payer charged Nu. 37,500 for each instalment issued so far" (pilot plan F1.2): on 18 November
 * all four quarters are issued, three months each at Nu. 12,500.
 */
function demoQuarterlyPayer(School $pilot): void
{
    inSchool($pilot, function (): void {
        // Thinley, one of the thirteen on the four instalments (the school's default plan).
        $feeEnrolment = FeeEnrolment::query()->whereIn('enrolment_id', Enrolment::query()->whereIn('student_id', Student::query()->where('first_name', 'Thinley')->select('id'))->select('id'))->sole();
        $tuition = FeeCharge::query()->where('enrolment_id', $feeEnrolment->enrolment_id)->where('fee_head_id', FeeHead::query()->where('code', 'TUI')->sole()->id)
            ->orderBy('covers_from')->get()->map(fn (FeeCharge $charge): array => [$charge->covers_from?->toDateString(), $charge->months, $charge->amount->format()])->all();

        expect($tuition)->toBe([
            ['2026-03-01', 3, 'Nu. 37,500.00'],
            ['2026-06-01', 3, 'Nu. 37,500.00'],
            ['2026-09-01', 3, 'Nu. 37,500.00'],
            ['2026-12-01', 3, 'Nu. 37,500.00'],
        ]);

        // Each issued on its own issue day and due at the end of its payment window, as the nightly job would have
        // (pilot browser test, Major 7), never all on the seed day.
        $dates = FeeCharge::query()->where('enrolment_id', $feeEnrolment->enrolment_id)->where('fee_head_id', FeeHead::query()->where('code', 'TUI')->sole()->id)
            ->orderBy('covers_from')->get()->map(fn (FeeCharge $charge): array => [$charge->issued_on->toDateString(), $charge->due_on->toDateString()])->all();
        expect($dates)->toBe([['2026-03-03', '2026-03-09'], ['2026-04-01', '2026-04-07'], ['2026-07-01', '2026-07-07'], ['2026-10-01', '2026-10-07']])
            // And no schedule charge of the pilot's is dated after its row's issue day but the mid-year joiner's three
            // (tuition, admission, learning resource), each issued on the day he joined (not-done list, item A).
            ->and(FeeCharge::query()->join('fee_plan_instalments as i', 'i.id', '=', 'fee_charges.fee_plan_instalment_id')
                ->whereColumn('fee_charges.issued_on', '>', 'i.issue_on')->with('student')->get()
                ->map(fn (FeeCharge $charge): array => [$charge->student->first_name, $charge->issued_on->toDateString()])->unique()->values()->all())->toBe([['Dawa', '2026-11-03']])
            ->and(FeeCharge::query()->join('fee_plan_instalments as i', 'i.id', '=', 'fee_charges.fee_plan_instalment_id')
                ->whereColumn('fee_charges.issued_on', '>', 'i.issue_on')->count())->toBe(3);
    });
}

/**
 * The annual payers' tuition charges (pilot plan F2.4), by first name: [amount, its offer, the offer's last day, its
 * adjustments in force by kind, what is placed on it by the payments' received days, what is owed].
 *
 * @return array<string, array{string, string|null, string|null, array<string, string>, array<string, string>, string}>
 */
function demoAnnualTuition(): array
{
    $tuition = FeeHead::query()->where('code', 'TUI')->sole()->id;
    $annual = FeeEnrolmentPlan::query()->where('plan', FeePlan::Annual)->with('feeEnrolment')->get()->map(fn (FeeEnrolmentPlan $row): string => $row->feeEnrolment->enrolment_id)->all();
    $rows = [];
    foreach (FeeCharge::query()->whereIn('enrolment_id', $annual)->where('fee_head_id', $tuition)->with('student')->get() as $charge) {
        $adjusted = [];
        foreach (Outstanding::inForce()->where('fee_charge_adjustments.fee_charge_id', $charge->id)->get() as $adjustment) {
            $adjusted[$adjustment->kind->value] = $adjustment->amount->format();
        }
        ksort($adjusted);
        $placed = [];
        foreach (Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $charge->id)->with('line.payment')->get() as $allocation) {
            $placed[$allocation->line->payment->received_on->toDateString()] = $allocation->amount->format();
        }
        $rows[$charge->student->first_name] = [$charge->amount->format(), $charge->plan_discount_amount?->format(), $charge->plan_discount_by?->toDateString(), $adjusted, $placed, Outstanding::ofCharge($charge)->format()];
    }
    ksort($rows);

    return $rows;
}

/**
 * "Publishes the pilot's annual plan at 5% with 30 days to pay, and quarterly and half-yearly with no discount"; "seeds
 * a lump-sum payer who paid Nu. 1,42,500 in March and holds the discount of Nu. 7,500"; "seeds a second child with a 5%
 * Sibling concession who paid in March and was charged exactly Nu. 1,35,000 net"; "seeds an annual payer who paid on
 * 1 April and still owes the Nu. 7,500" (pilot plan F2.4). Checked on the file's one seed (Phase G review M-2). Each
 * March payment was entered on its day, so "Plan discounts given" lists two and flags none (R189).
 */
function demoPilotDiscounts(School $pilot): void
{
    inSchool($pilot, function (): void {
        $version = FeeScheduleVersion::query()->where('status', ScheduleStatus::Published)->with('terms')->sole();
        expect(array_map(fn (string $rate): string => DiscountRate::normalise($rate), $version->rates()))->toEqual(['monthly' => '0.000000', 'quarterly' => '0.000000', 'half_yearly' => '0.000000', 'annual' => '0.050000'])
            ->and(array_filter($version->payBy(), fn (?int $days): bool => $days !== null))->toBe(['annual' => 30])
            // One last day for everyone, 31 March (the accountant's answer 4), in place of the days.
            ->and(PlanDiscountLastDay::stored())->toBe('03-31');

        expect(demoAnnualTuition())->toBe([
            // The mid-year joiner (not-done list, item A): joined on 3 November, after the school's last day of
            // 31 March, so charged November to February at full price with no offer; nothing paid yet.
            'Dawa' => ['Nu. 50,000.00', null, null, [], [], 'Nu. 50,000.00'],
            // The lump-sum payer.
            'Pelden' => ['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', ['plan_discount' => 'Nu. 7,500.00'], ['2026-03-20' => 'Nu. 142,500.00'], 'Nu. 0.00'],
            // Paid on 1 April: too late, Nu. 7,500 still owed.
            'Rinzin' => ['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', [], ['2026-04-01' => 'Nu. 142,500.00'], 'Nu. 7,500.00'],
            // A third child (Z1): 10% Sibling on the full fee, Nu. 1,27,500 paid on 20 March, the discount earned.
            'Yangchen' => ['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', ['concession' => 'Nu. 15,000.00', 'plan_discount' => 'Nu. 7,500.00'], ['2026-03-20' => 'Nu. 127,500.00'], 'Nu. 0.00'],
            // The second child: 5% Sibling on the full fee, Nu. 1,35,000 paid on 20 March, the discount earned.
            'Yeshi' => ['Nu. 150,000.00', 'Nu. 7,500.00', '2026-03-31', ['concession' => 'Nu. 7,500.00', 'plan_discount' => 'Nu. 7,500.00'], ['2026-03-20' => 'Nu. 135,000.00'], 'Nu. 0.00'],
        ]);

        $rows = iterator_to_array(app(ReportRegistry::class)->get(FeeReports::PLAN_DISCOUNTS_GIVEN)->rows(['from' => '2026-03-01', 'to' => '2026-03-31']), false);
        expect(array_column($rows, 'name'))->toBe(['Pelden Sample', 'Yangchen Madeup', 'Yeshi Fictive', __('fees.reports.total'), __('fees.reports.plan_discounts_given.late_total')])
            ->and(array_column($rows, 'flag'))->toBe(['', '', ''])
            ->and(array_column($rows, 'entered_on'))->toBe(['20 Mar 2026', '20 Mar 2026', '20 Mar 2026'])
            ->and(array_map(fn (array $row): string => $row['amount'] instanceof Money ? $row['amount']->format() : '', array_slice($rows, 3)))->toBe(['Nu. 22,500.00', 'Nu. 0.00']);
    });
}

/**
 * The accounts the pilot's chart carries beyond the standard one: the expense headings the pilot school's accountant
 * sent on 15 December 2026 (her sections A to D and F) and, as fixed assets, her capital items (section E), as her
 * second answers of that evening left them.
 * Written out here, not read from the seeder, as code => [name, type, parent group's code, postable]. PHP keeps a
 * key of digits as an integer.
 *
 * @return array<int, array{string, string, string|null, bool}>
 */
function demoPilotChart(): array
{
    return [
        // E. Capital expenditure: assets, not expenses.
        '1550' => ['Sports equipment', 'asset', '1500', true],
        '1560' => ['Musical instruments', 'asset', '1500', true],
        '1570' => ['Science lab equipment', 'asset', '1500', true],
        '1580' => ['Safe drinking water station', 'asset', '1500', true],
        '1585' => ['Disaster management equipment', 'asset', '1500', true],
        // A. Personnel cost.
        '5050' => ['Retreat and planning', 'expense', '5000', true],
        // B. Academic expenses.
        '5150' => ['Subscription and professional fees', 'expense', '5100', true],
        '5160' => ['Visa fees and work permit renewal', 'expense', '5100', true],
        '5170' => ['Outdoor education including transport', 'expense', '5100', true],
        '5180' => ['Library collections', 'expense', '5100', true],
        '5190' => ['Trophies and prizes', 'expense', '5100', true],
        // C. Administrative expenses.
        '5435' => ['Transport fuel', 'expense', '5400', true],
        '5470' => ['Public relations and advertising', 'expense', '5400', true],
        '5480' => ['Tea and refreshment', 'expense', '5400', true],
        // D. Co-curricular activities: one account (her second answers); each bill names its event.
        '5700' => ['Co-curricular activities', 'expense', null, true],
        // F. Other expenses.
        '5800' => ['Other expenses', 'expense', null, false],
        '5810' => ['Insurance', 'expense', '5800', true],
        '5820' => ['Strategy planning', 'expense', '5800', true],
        // Her second answers: the loan from YDF carries interest.
        '5830' => ['Loan interest', 'expense', '5800', true],
    ];
}

/**
 * The pilot follows what the pilot school's accountant answered on 15 December 2026
 * (docs/accountant-answers-2026-12-15.md); the second school keeps the system's defaults. Seeded on 18 November 2026.
 */
function demoPilotRules(School $pilot, School $second): void
{
    $banks = fn (): array => LedgerAccount::query()->whereIn('code', ['1100', '1110'])->orderBy('code')->pluck('name')->all();
    $unused = fn (): array => LedgerAccount::query()->whereIn('code', ['4040', '4050', '5210', '5300', '5310', '5320'])->whereNull('archived_at')->orderBy('code')->pluck('code')->all();
    $heads = fn (): array => FeeHead::query()->whereIn('code', ['HOS', 'MES'])->whereNull('archived_at')->orderBy('code')->pluck('code')->all();
    $limit = fn (): string => app(Settings::class)->fresh(Bill::APPROVAL_LIMIT_SETTING)->money(Bill::APPROVAL_LIMIT_SETTING)->format();
    $principalLimit = fn (): ?string => app(Settings::class)->fresh(Bill::PRINCIPAL_LIMIT_SETTING)->moneyOrNull(Bill::PRINCIPAL_LIMIT_SETTING)?->format();
    // The bills each approver decided, in bill date order: what they came to.
    $decidedBy = fn (User $user): array => Bill::query()->where('decided_by_user_id', $user->id)->whereColumn('decided_by_user_id', '<>', 'submitted_by_user_id')
        ->orderBy('bill_date')->get()->map(fn (Bill $bill): string => $bill->total_amount->format())->all();
    $own = demoPilotChart();
    // The live accounts among $codes, as demoPilotChart() writes them.
    $chart = function (array $codes): array {
        $codeOf = LedgerAccount::query()->pluck('code', 'id');

        return LedgerAccount::query()->whereIn('code', $codes)->whereNull('archived_at')->orderBy('code')->get()
            ->mapWithKeys(fn (LedgerAccount $account): array => [$account->code => [$account->name, $account->type->value, $account->parent_id === null ? null : $codeOf[$account->parent_id], $account->is_postable]])->all();
    };
    $names = fn (array $codes): array => LedgerAccount::query()->whereIn('code', $codes)->orderBy('code')->pluck('name', 'code')->all();
    $liveAccounts = fn (): int => LedgerAccount::query()->whereNull('archived_at')->count();
    // What the account of $code owes, in chhetrum: its credits less its debits, over every journal line.
    $owed = fn (string $code): mixed => dbRow('select coalesce(sum(l.credit_amount - l.debit_amount), 0)::bigint as owed from journal_lines l join ledger_accounts a on a.id = l.account_id where a.code = ?', [$code])['owed'] ?? null;

    inSchool($pilot, function () use ($banks, $limit, $principalLimit, $decidedBy, $unused, $heads, $own, $chart, $names, $liveAccounts, $owed): void {
        $school = LedgerAccount::query()->where('code', '1100')->sole();
        $enrichment = LedgerAccount::query()->where('code', '1110')->sole();
        $charge = FeeCharge::query()->where('source', 'ad_hoc')->sole();
        $paid = FeePayment::query()->where('deposit_account_id', $enrichment->id)->get();
        $payouts = BillPayment::query()->where('paid_from_account_id', $enrichment->id)->with('supplier')->get();
        $director = SchoolRole::query()->where('name', 'Director')->sole();
        $directors = Staff::query()->whereIn('id', StaffRole::query()->where('role_id', $director->id)->select('staff_id'))->get();

        // Answer 11: two accounts with one bank, the school's own and the enrichment program's.
        expect($banks())->toBe(['BNB School Account', 'BNB Enrichment Program'])
            // Answer 5 and the owner, 15 December: no hostel and no mess, so their fee heads and expense accounts are
            // archived. The two income accounts stay: an account a fee head points at, archived or not, cannot be.
            ->and($heads())->toBe([])
            ->and($unused())->toBe(['4040', '4050'])
            // Answer 12 and the pilot plan (spec 3.5, B1.3), and her answer 16 of 21 December 2026: no bill is approved
            // at the accountant's own submit (the limit is nothing), the principal approves every bill up to
            // Nu. 50,000, the small ones too, and a director those above it (the Nu. 64,800 book order).
            ->and($limit())->toBe('Nu. 0.00')
            ->and($principalLimit())->toBe('Nu. 50,000.00')
            // Every bill of his, in bill date order (accountant round 2 review, M12): the two small monthly bills from
            // March to November, the three repairs bills, the audit fee, and the small one of the seed day.
            ->and($decidedBy(DemoSeeder::userFor('principal@demo-pilot-school.example')))->toBe([
                'Nu. 6,200.00', 'Nu. 3,400.00', 'Nu. 6,337.00', 'Nu. 3,490.00', 'Nu. 28,500.00', 'Nu. 6,474.00', 'Nu. 3,580.00', 'Nu. 6,611.00', 'Nu. 3,670.00',
                'Nu. 6,748.00', 'Nu. 3,760.00', 'Nu. 28,500.00', 'Nu. 6,885.00', 'Nu. 3,850.00', 'Nu. 36,000.00', 'Nu. 7,022.00', 'Nu. 3,940.00', 'Nu. 7,159.00',
                'Nu. 4,030.00', 'Nu. 28,500.00', 'Nu. 7,296.00', 'Nu. 4,120.00', 'Nu. 910.00',
            ])
            ->and($decidedBy(DemoSeeder::userFor(DemoSeeder::DIRECTOR_EMAIL)))->toBe(['Nu. 64,800.00'])
            // All 24 bills were decided by someone other than their maker: the principal's 23 and the director's one.
            ->and(Bill::query()->whereColumn('decided_by_user_id', '<>', 'submitted_by_user_id')->count())->toBe(24)
            ->and(Bill::query()->count())->toBe(24)
            // A Director role of the school's own (spec 3.3, R50): it may approve above the principal's limit and see
            // the bills, not approve the principal's tier; its approvals inbox is derived. One invented director with
            // an email holds it.
            ->and(array_values(array_intersect($director->grantedKeys(), [PayablesPermission::BILL_APPROVE, PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW, PermissionRegistry::APPROVALS_VIEW])))
            ->toEqualCanonicalizing([PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW, PermissionRegistry::APPROVALS_VIEW])
            ->and($director->built_in)->toBeNull()
            ->and($directors->map(fn (Staff $staff): array => [$staff->email, $staff->archived_at])->all())->toBe([[DemoSeeder::DIRECTOR_EMAIL, null]])
            // Answer 8: a child who joins the enrichment program mid-month pays for the days left in it: 13 of
            // November's 30 days at Nu. 3,000 a month. The money goes to the program's own account, and only that does.
            ->and($charge->amount->format())->toBe('Nu. 1,300.00')
            ->and($charge->description)->toBe('Enrichment program, 18 to 30 November (13 of 30 days)')
            ->and($paid->map(fn (FeePayment $payment): string => $payment->amount->format())->all())->toBe(['Nu. 1,300.00'])
            ->and(FeePayment::query()->where('deposit_account_id', $school->id)->count())->toBeGreaterThan(3)
            // Her later answer: 70% of the enrichment fees collected is paid to the program's facilitator, separately
            // from salary. One bill from an invented outside facilitator, paid from the program's own bank account
            // and charged to Enrichment facilitator payments: 70% of Nu. 1,300.
            ->and($payouts->map(fn (BillPayment $payment): array => [$payment->supplier->name, $payment->amount->format(), $payment->method->value, $payment->paid_on->toDateString()])->all())
            ->toBe([['Enrichment program facilitator (demo)', 'Nu. 910.00', 'bank_transfer', '2026-11-18']])
            ->and($owed('5140'))->toBe(-910_00)
            // Answer 1, her own list of 15 December: her expense headings are accounts under the groups they belong
            // to, two of them new groups; her capital items are fixed assets. Three standard accounts take her wording.
            ->and($chart(array_keys($own)))->toBe($own)
            // Her second answers: the deposits students gave are held to be refunded, the loan is from YDF, and 70% of
            // the enrichment program's fees goes to its facilitators.
            ->and($names(['2400', '2500', '5020', '5110', '5140', '5220']))->toBe(['2400' => 'Security deposits held', '2500' => 'Loan from YDF', '5020' => 'Allowances (travel and DSA)', '5110' => 'Text books', '5140' => 'Enrichment facilitator payments', '5220' => 'Utilities'])
            // The loan is owed from the first day of the books (an invented figure). The security deposits are kept
            // student by student, never as a lump figure with no student: the seed's own (demoDeposits()).
            ->and($owed('2400'))->toBe(62_500_00)
            ->and($owed('2500'))->toBe(600_000_00)
            // The standard 65 and the second bank, less the four archived (hostel and mess, and rent: the school pays
            // none), and her 19 (18 accounts, 1 group).
            ->and(count($own))->toBe(19)
            ->and(LedgerAccount::query()->where('code', 'like', '57%')->count())->toBe(1)
            ->and($liveAccounts())->toBe(66 - 4 + 19)
            ->and(LedgerAccount::query()->whereIn('code', array_keys($own))->get()->map(fn (LedgerAccount $account): ?string => $account->cash_flow_activity?->value)->unique()->sort()->values()->all())->toBe(['investing', 'operating'])
            ->and(LedgerAccount::query()->where('type', 'asset')->whereIn('code', array_keys($own))->where('cash_flow_activity', '<>', 'investing')->count())->toBe(0)
            ->and(LedgerAccount::query()->where('type', 'expense')->whereIn('code', array_keys($own))->where('cash_flow_activity', '<>', 'operating')->count())->toBe(0);
    });
    inSchool($second, function () use ($banks, $limit, $principalLimit, $unused, $own, $names, $liveAccounts, $owed): void {
        expect($banks())->toBe(['Bank of Bhutan', 'Bhutan National Bank'])
            ->and($unused())->toBe(['4040', '4050', '5210', '5300', '5310', '5320'])
            ->and($limit())->toBe('Nu. 10,000.00')
            // One tier, as every school has until it sets the principal's limit; no role of its own.
            ->and($principalLimit())->toBeNull()
            ->and(SchoolRole::query()->whereNull('built_in')->count())->toBe(0)
            // None of the pilot's own accounts, by code or by name, and the standard names unchanged.
            ->and(LedgerAccount::query()->whereIn('code', array_keys($own))->orWhereIn('name', array_column($own, 0))->count())->toBe(0)
            ->and($names(['2400', '2500', '5020', '5110', '5140', '5220']))->toBe(['2400' => 'Security deposits held', '2500' => 'Loans', '5020' => 'Allowances', '5110' => 'Books and learning materials', '5140' => 'Enrichment program costs', '5220' => 'Electricity and water'])
            ->and($owed('2400'))->toBe(0)
            ->and($owed('2500'))->toBe(0)
            ->and($liveAccounts())->toBe(66);
    });
}

/**
 * The pilot's 21st student (not-done list, item A): Dawa Demo joins class I on 3 November, a fortnight before the seed
 * day, on the yearly plan. His charges are issued that day and due ten days later, on 13 November, so on 18 November
 * they are overdue. He joined after the school's last day for the yearly plan's discount, 31 March, so his year carries
 * no offer (the accountant's answer 3 of 21 December 2026: paying in full later in the year earns nothing): none on his
 * fees tab, the payment form, the defaulters list, the ageing by class or the reminders preview.
 */
function demoJoinerOffer(School $pilot): void
{
    $accountant = DemoSeeder::userFor('accounts@demo-pilot-school.example');
    ActsInSchool::signedIn($pilot, $accountant);
    try {
        $joiner = Student::query()->where('first_name', 'Dawa')->sole();
        $enrolment = Enrolment::query()->where('student_id', $joiner->id)->sole();
        $charges = FeeCharge::query()->where('student_id', $joiner->id)->with('head')->orderBy('amount')->get()
            ->map(fn (FeeCharge $charge): array => [$charge->head->code, $charge->amount->format(), $charge->issued_on->toDateString(), $charge->due_on->toDateString(), $charge->plan_discount_by?->toDateString()])->all();
        expect([$joiner->admission_no, $enrolment->joined_on->toDateString(), $enrolment->status])->toBe(['D1-021', '2026-11-03', EnrolmentStatus::Active])
            ->and($charges)->toBe([['ADM', 'Nu. 2,000.00', '2026-11-03', '2026-11-13', null], ['DEV', 'Nu. 2,000.00', '2026-11-03', '2026-11-13', null], ['TUI', 'Nu. 50,000.00', '2026-11-03', '2026-11-13', null]])
            ->and(PlanDiscountOffers::byStudent([$joiner->id], CarbonImmutable::parse('2026-11-18')))->toBe([]);

        // The fees tab: the charge in full, and nothing to earn.
        Livewire::test(StudentFees::class, ['student' => $joiner])->assertSee('Nu. 50,000.00')->assertDontSee('less if paid by')->assertDontSee('to get the 5% discount');
        // The payment form: owed in full, with no hint.
        $rows = Livewire::withQueryParams(['student' => $joiner->id])->test(Record::class)->viewData('students');
        expect(is_array($rows) ? array_map(fn (mixed $row): array => is_array($row) ? [$row['owed'] ?? null, $row['owedHint'] ?? null] : [], $rows) : null)
            ->toBe([['Nu. 54,000.00', null]]);
        // The defaulters list and the ageing by class (class I).
        $defaulters = array_values(array_filter([...app(ReportRegistry::class)->get(FeeReports::DEFAULTERS)->rows([])], fn (array $row): bool => $row['name'] === 'Dawa Demo'));
        $ageing = array_values(array_filter([...app(ReportRegistry::class)->get(FeeReports::OUTSTANDING_BY_CLASS)->rows([])], fn (array $row): bool => $row['name'] === 'I'));
        expect(array_map(fn (array $row): array => [$row['overdue'] instanceof Money ? $row['overdue']->format() : null, $row['days'], $row['discount_offer']], $defaulters))
            ->toBe([['Nu. 54,000.00', 5, null]])
            ->and(array_column($ageing, 'discount_offer'))->toBe([null]);

        // The reminders preview, once switched on: he is due his first reminder (three days after 13 November), with no offer.
        app(SaveReminderSettings::class)->handle(true, '3, 10, 20', 30, '10:00', ReminderText::DEFAULT, ReminderSettings::CHANNEL_APP);
        Livewire::test(Reminders::class)->assertSee('Dawa Demo')->assertSee('Nu. 54,000.00')->assertDontSee('less if paid by');
        app(SaveReminderSettings::class)->handle(false, '3, 10, 20', 30, '10:00', ReminderText::DEFAULT, ReminderSettings::CHANNEL_APP);
    } finally {
        ActsInSchool::none();
    }
}

/** Exactly the five definer functions, and sms_app cannot bypass RLS. */
function demoDefinersAndRls(): void
{
    $names = dbStrings("select proname::text from pg_proc p join pg_namespace n on n.oid = p.pronamespace where n.nspname = 'public' and prosecdef and proname not like 'fixture\\_%'");
    $allowed = DefinerFunctions::ALLOWED;
    sort($names);
    sort($allowed);
    $role = DB::table('pg_roles')->where('rolname', 'sms_app');

    expect($names)->toBe($allowed)->toHaveCount(5)
        ->and($role->value('rolbypassrls'))->toBeFalse()
        ->and($role->value('rolsuper'))->toBeFalse()
        ->and(DB::connection()->getConfig('username'))->toBe('sms_app')
        // Forced RLS on every tenant table the seed wrote, and none owned by sms_app.
        ->and(DB::scalar("select count(*) from pg_tables where schemaname = 'public' and tableowner = 'sms_app'"))->toBe(0)
        ->and(DB::scalar("select count(*) from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and c.relkind = 'r' and c.relrowsecurity and not c.relforcerowsecurity"))->toBe(0);
    // With no school set, sms_app sees no tenant row at all.
    expect(DB::table('students')->count())->toBe(0);
}

/** The schema, model-isolation and route-isolation suites pass on the seeded data (signs the pilot's admin in: last). */
function demoIsolation(School $pilot, School $second): void
{
    expect(SchemaInspector::violations())->toBe([]);

    // Every tenant model's table, read raw: in each school, only that school's rows; the other school's are never seen.
    $seenInPilot = 0;
    foreach (ModelWalker::tenantModels() as $class) {
        /** @var Model $model */
        $model = new $class;
        $table = $model->getTable();
        foreach ([[$pilot, $second], [$second, $pilot]] as [$here, $there]) {
            // One read per school and table: all it sees, its own, and the other school's.
            ['all_rows' => $all, 'own' => $own, 'other' => $other] = inSchool($here, fn (): array => dbRow(
                "select count(*) as all_rows, count(*) filter (where school_id = ?) as own, count(*) filter (where school_id = ?) as other from \"{$table}\"", [$here->id, $there->id]));
            expect([$all, $other])->toBe([$own, 0], "{$table} in {$here->slug}");
            $seenInPilot += $here->is($pilot) && is_int($own) ? $own : 0;
        }
    }
    expect($seenInPilot)->toBeGreaterThan(100);

    // The pilot's admin, signed in, is refused the second school's screens (403) and reaches their own.
    $admin = DemoSeeder::userFor('admin@demo-pilot-school.example');
    http()->actingAs($admin)->get('/s/'.DemoSeeder::PILOT)->assertOk();
    http()->actingAs($admin)->get('/s/'.DemoSeeder::SECOND)->assertForbidden();
}

/** The pilot's director signs in to the approvals inbox, where the bills above the principal's limit wait (signs in: last). */
function demoDirectorInbox(School $pilot): void
{
    $director = DemoSeeder::userFor(DemoSeeder::DIRECTOR_EMAIL);
    http()->actingAs($director)->get('/s/'.DemoSeeder::PILOT.'/approvals')->assertOk()->assertSee("Bills above the principal's limit");
    http()->actingAs($director)->get('/s/'.DemoSeeder::PILOT.'/payables/approvals/high')->assertOk();
    http()->actingAs($director)->get('/s/'.DemoSeeder::PILOT.'/payables/approvals')->assertForbidden();
}

it('the seeded demo: two usable schools, the pilot\'s money side tied and nothing sent, its fee dates, quarterly payer and plan discounts, definers and RLS, seeded once, isolation', function (): void {
    // One seed for every check that only reads it (Phase G review M-2). The queue is faked before it, so "nothing
    // sent" sees every job the seed queued; the isolation block signs a user in, so it runs last.
    Queue::fake();
    [$pilot, $second] = DemoSeed::run();

    demoUsableSchools($pilot, $second);
    demoMoneySide($pilot, $second);
    demoDeposits($pilot);
    demoPilotDates($pilot);
    demoQuarterlyPayer($pilot);
    demoPilotDiscounts($pilot);
    demoJoinerOffer($pilot);
    demoPilotRules($pilot, $second);
    demoDefinersAndRls();
    demoSeedsOnce();
    demoIsolation($pilot, $second);
    demoDirectorInbox($pilot);
});

it('leaves the pilot on the rule that a leaver pays up to the month they leave in, and its seeded leaver and returner are charged by it', function (): void {
    [$pilot, $second] = DemoSeed::run();

    expect(Artisan::call('ledger:verify', ['--school' => DemoSeeder::PILOT]))->toBe(0, Artisan::output())
        ->and(inSchool($second, fn (): string => app(Settings::class)->string(LeaverChargedThrough::SETTING)))->toBe('month');
    inSchool($pilot, function (): void {
        $tuition = FeeHead::query()->where('code', 'TUI')->sole()->id;
        $enrolmentOf = fn (string $first): Enrolment => Enrolment::query()->whereIn('student_id', Student::query()->where('first_name', $first)->select('id'))->sole();
        $months = fn (Enrolment $enrolment): array => FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('fee_head_id', $tuition)->orderBy('covers_from')->get()
            ->map(fn (FeeCharge $charge): array => [(string) $charge->covers_from?->toDateString(), (string) $charge->covers_to?->toDateString(), $charge->amount->format()])->all();
        $owed = fn (Enrolment $enrolment): array => FeeCharge::query()->where('enrolment_id', $enrolment->id)->where('fee_head_id', $tuition)->orderBy('covers_from')->get()
            ->map(fn (FeeCharge $charge): string => Outstanding::ofCharge($charge)->format())->all();
        $leaver = $enrolmentOf('Wangchuk');
        $returner = $enrolmentOf('Lhamo');

        // The leaver, on the four instalments, left on 14 April: billed March and April, Nu. 25,000, never after, and
        // nothing to settle (the accountant's answer 7 of 21 December 2026).
        expect(app(Settings::class)->string(LeaverChargedThrough::SETTING))->toBe('month')
            ->and([$leaver->status, $leaver->left_on?->toDateString()])->toBe([EnrolmentStatus::Left, '2026-04-14'])
            ->and(LeaverCharges::chargedThrough($leaver)?->toDateString())->toBe('2026-04-14')
            ->and($months($leaver))->toBe([['2026-03-01', '2026-04-30', 'Nu. 25,000.00']])
            ->and($owed($leaver))->toBe(['Nu. 0.00'])
            ->and(NeedsAttention::leavers())->toBe([]);

        // The returner left the same day and came back on 5 October, never settled: May to September, the months
        // away, are cancelled (marked as months away, the day she left kept): May of the first instalment, the whole
        // second, September of the third.
        $marks = FeeChargeAdjustment::query()->where('kind', AdjustmentKind::Cancellation)
            ->join('fee_charges', 'fee_charges.id', '=', 'fee_charge_adjustments.fee_charge_id')->where('fee_charges.enrolment_id', $returner->id)
            ->orderBy('fee_charges.covers_from')->select('fee_charge_adjustments.*')->get()
            ->map(fn (FeeChargeAdjustment $mark): array => [$mark->amount->format(), $mark->leaving_from?->toDateString(), $mark->leaving_to?->toDateString(), $mark->left_on?->toDateString()])->all();
        expect($returner->status)->toBe(EnrolmentStatus::Active)
            ->and(count($months($returner)))->toBe(4)
            // What she still owes of each instalment (accountant round 2 review, M12): April of the first, nothing of
            // the second (all months away), October and November of the third (September owes nothing), all the fourth.
            ->and($owed($returner))->toBe(['Nu. 12,500.00', 'Nu. 0.00', 'Nu. 25,000.00', 'Nu. 37,500.00'])
            ->and($marks)->toBe([
                ['Nu. 12,500.00', '2026-05-01', '2026-05-01', '2026-04-14'],
                ['Nu. 37,500.00', '2026-06-01', '2026-08-01', '2026-04-14'],
                ['Nu. 12,500.00', '2026-09-01', '2026-09-01', '2026-04-14'],
            ])
            ->and(NeedsAttention::away())->toBe([])
            ->and(NeedsAttention::readmitted())->toBe([]);

        // Every check that blocks a month's close passes for March to October (March to September are closed).
        $blocking = [];
        foreach (range(3, 10) as $month) {
            foreach (app(FeesCloseChecks::class)->forMonth(CarbonImmutable::create(2026, $month, 1) ?? throw new LogicException('month')) as $check) {
                if ($check->blocks && ! $check->passed) {
                    $blocking[] = $month.' '.$check->name;
                }
            }
        }
        expect($blocking)->toBe([]);
        demoTies();
    });
});

it('seeds a tied pilot on another day of the year: in January, and on the first day of the year (review M4)', function (string $today, array $offers): void {
    Carbon::setTestNow($today);
    [$pilot] = DemoSeed::run();

    expect(Artisan::call('ledger:verify', ['--school' => DemoSeeder::PILOT]))->toBe(0, Artisan::output());
    inSchool($pilot, function () use ($offers): void {
        expect(FeeCharge::query()->where('source', 'schedule')->count())->toBeGreaterThan(0)
            // The pay-in-time offer is live only up to the school's last day, 31 March (accountant round 2 review, M7):
            // a demo seeded in March shows it on the yearly payer who has not paid yet; one seeded later shows none.
            ->and(array_values(PlanDiscountOffers::byStudent(array_values(Student::query()->get()->map(fn (Student $student): string => $student->id)->all()), app(SchoolClock::class)->today())))->toBe($offers);
        demoTies();
    });
})->with([
    'January' => ['2027-01-15 10:00:00', []],
    'the first of March' => ['2027-03-01 10:00:00', ['Nu. 7,500.00 less if paid by 31 Mar 2027']],
]);

it('refuses a seed that stopped midway, and writes nothing more (review M4)', function (): void {
    // As if a run stopped after CreateSchool: one demo school and no payment.
    School::factory()->create(['slug' => DemoSeeder::SECOND]);
    $schools = School::query()->count();

    expect(fn () => app(DemoSeeder::class)->run())->toThrow(LogicException::class, 'A demo school exists but its seed did not finish.')
        ->and(School::query()->count())->toBe($schools);
});

it('refuses to run outside the local and testing environments, and writes nothing', function (): void {
    $schools = School::query()->count();
    app()->instance('env', 'production');
    try {
        expect(fn () => app(DemoSeeder::class)->run())->toThrow(LogicException::class, 'DemoSeeder runs only in the local and testing environments.');
    } finally {
        app()->instance('env', 'testing');
    }

    expect(School::query()->count())->toBe($schools)
        ->and(app()->environment())->toBe('testing');
});

it('seeds the pilot\'s leaver on any day from 14 April, and the returner only once back on 5 October (final review C, m53)', function (): void {
    Carbon::setTestNow('2026-07-20 10:00:00');
    [$pilot] = DemoSeed::run();

    expect(Artisan::call('ledger:verify', ['--school' => DemoSeeder::PILOT]))->toBe(0, Artisan::output());
    inSchool($pilot, function (): void {
        $enrolmentOf = fn (string $first): Enrolment => Enrolment::query()->whereIn('student_id', Student::query()->where('first_name', $first)->select('id'))->sole();
        $leaver = $enrolmentOf('Wangchuk');

        // In July the leaver has left and is charged through April, the month they left in; the returner has not left yet.
        expect([$leaver->status, $leaver->left_on?->toDateString()])->toBe([EnrolmentStatus::Left, '2026-04-14'])
            ->and(LeaverCharges::chargedThrough($leaver)?->toDateString())->toBe('2026-04-14')
            ->and($enrolmentOf('Lhamo')->left_on)->toBeNull();
        demoTies();
    });
});
