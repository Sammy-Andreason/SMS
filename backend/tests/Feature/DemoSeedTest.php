<?php

declare(strict_types=1);

use App\Modules\Banking\Actions\RunMatcher;
use App\Modules\Banking\Jobs\MatchBankLinesJob;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Ledger\FeesSubledgerChecks;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SubledgerCheck;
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
use App\Platform\Authorization\Role;
use App\Platform\Database\DefinerFunctions;
use App\Platform\Database\SchemaInspector;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Money\Money;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\Models\School;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
 * In the current school (the pilot): receivable and advance per student in the books equal what Fees says, and
 * both of Fees' subledger checks find nothing.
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

    expect($receivable)->not->toBe([])->toBe($outstanding)
        ->and($advance)->toBe($held)
        ->and(array_map(fn (SubledgerCheck $check): array => $check->run(), app(FeesSubledgerChecks::class)->checks()))->toBe([[], []]);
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
                ->and(Student::query()->count())->toBe(20)
                ->and(Enrolment::query()->where('academic_year_id', $year->id)->where('status', EnrolmentStatus::Active)->count())->toBe(20)
                ->and(Guardian::query()->count())->toBe(18)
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
        // The owner's defaults, binding (carry 1): Nu. 14,000 a month, 84,000 a half-year, 168,000 a year, no plan discount.
        $prices = FeeCharge::query()->where('source', 'schedule')->get()
            ->map(fn (FeeCharge $charge): array => [$charge->months, $charge->amount->format()])->unique()->sortBy(0)->values()->all();

        expect($prices)->toBe([[1, 'Nu. 14,000.00'], [6, 'Nu. 84,000.00'], [12, 'Nu. 168,000.00']])
            ->and($plans['half_yearly'] ?? 0)->toBe(3)
            ->and($plans['annual'] ?? 0)->toBe(2)
            ->and(FeeConcession::query()->whereNotNull('decided_at')->count())->toBe(1)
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
            ->toBe([['Phuntsho', 'Nu. 14,000.00', 'mbob', true], ['Sonam', 'Nu. 14,000.00', 'mpay', true]])
            ->and(FeePaymentClaim::query()->whereNot('status', ClaimStatus::Waiting)->count())->toBe(0);
        demoTies();
    });
    // The second school keeps books but not fees: nothing of Fees there to tie.
    expect(inSchool($second, fn (): int => FeeCharge::query()->count()))->toBe(0);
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

it('the seeded demo: two usable schools, the pilot\'s money side tied and nothing sent, definers and RLS, seeded once, isolation', function (): void {
    // One seed for every check that only reads it (Phase G review M-2). The queue is faked before it, so "nothing
    // sent" sees every job the seed queued; the isolation block signs a user in, so it runs last.
    Queue::fake();
    [$pilot, $second] = DemoSeed::run();

    demoUsableSchools($pilot, $second);
    demoMoneySide($pilot, $second);
    demoDefinersAndRls();
    demoSeedsOnce();
    demoIsolation($pilot, $second);
});

it('seeds a tied pilot on another day of the year: in January, and on the first day of the year (review M4)', function (string $today): void {
    Carbon::setTestNow($today);
    [$pilot] = DemoSeed::run();

    expect(Artisan::call('ledger:verify', ['--school' => DemoSeeder::PILOT]))->toBe(0, Artisan::output());
    inSchool($pilot, function (): void {
        expect(FeeCharge::query()->where('source', 'schedule')->count())->toBeGreaterThan(0);
        demoTies();
    });
})->with(['January' => '2027-01-15 10:00:00', 'the first of March' => '2027-03-01 10:00:00']);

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
