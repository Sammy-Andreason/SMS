<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Fees\Actions\ApproveConcession;
use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\ProposeConcession;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\SetPlanForMany;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Ledger\Actions\CompleteBooksSetup;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Enrolment;
use App\Modules\School\Actions\MakeYearCurrent;
use App\Modules\School\Actions\SaveAcademicYear;
use App\Modules\School\Actions\SaveClass;
use App\Modules\School\Actions\SaveSection;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\SchoolAccess;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Money\Money;
use App\Platform\Owner\Actions\CreateSchool;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use LogicException;

/**
 * Local development and tests only: the two-school demo (Task 21; what it holds is listed below, and the root README
 * points here). Every row is written through the real Actions (audited, in their lock order, each as a signed-in
 * user: the school admin for People, the accountant and the principal for the money), each school inside its own
 * CurrentSchool::run, so the seeder never switches school inside a transaction. Every person is invented. Sends
 * nothing (no reminder runs, nothing is queued). Does nothing once seeded; refuses a half-finished seed, which it
 * cannot finish (the seed is many transactions, and nothing is ever deleted on `sms`).
 *
 *  - A platform owner (`sms:make-owner`, owner@demo-sms.example).
 *  - "Demo Pilot School" and "Second Demo School" (CreateSchool, as the owner), each with classes ELC, PP and I to VII,
 *    section A of each in the current academic year (March to mid-December), a school admin, three facilitators as
 *    the sections' class facilitators, and twenty students enrolled, each with a guardian (two pairs of siblings
 *    share one). One pilot student may sign in (login_enabled). One guardian's phone is on a child in both schools.
 *  - Demo Pilot School only (the money side, end to end; task 21 carry 1): an accountant and a principal; Books set up
 *    from 1 January (switched over on 1 March, two bank accounts); fees switched on from March; the default fee
 *    calendar; the template's schedule published (tuition Nu. 14,000 a month, no plan discount: Nu. 84,000 a
 *    half-year, Nu. 168,000 a year); three students half-yearly and two annual, the rest monthly; one 25%
 *    scholarship (proposed by the accountant, approved by the principal); one opening arrears and one opening
 *    credit; dues generated to today; payments by mBoB, MPay and cash, one shared by a sibling pair and one that
 *    leaves money in advance. Second Demo School stays People only (fees off).
 *
 *     php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    public const string PILOT = 'demo-pilot-school';

    public const string SECOND = 'second-demo-school';

    public const string OWNER_EMAIL = 'owner@demo-sms.example';

    /** The guardian whose phone is on a child record in both schools (one login, two schools). */
    public const string SHARED_PHONE = '+97577123456';

    /** @var list<string> */
    public const array CLASSES = ['ELC', 'PP', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII'];

    /** The bank reference of the seed's last write: a pilot holding it is a finished seed. */
    public const string LAST_PAYMENT_REF = 'MP-DEMO-2002';

    private const int STUDENTS = 20;

    /** Students (by index) who share their guardian with the next index: two sibling pairs. */
    private const array SIBLING_FIRSTS = [0, 2];

    /** The pilot's students (by index, in admission order) on each plan other than monthly, and given a concession or an opening balance. */
    private const array HALF_YEARLY = [4, 5, 6];

    private const array ANNUAL = [7, 8];

    private const int SCHOLAR = 9;

    private const int OPENING_ARREARS = 10;

    private const int OPENING_CREDIT = 11;

    /** @var list<string> invented names */
    private const array FIRST_NAMES = [
        'Kinley', 'Kinzang', 'Ugyen', 'Yeshi', 'Choki', 'Dechen', 'Jamyang', 'Pelden', 'Rinzin', 'Sangay',
        'Tandin', 'Tshering', 'Wangchuk', 'Zangmo', 'Lhamo', 'Nima', 'Phuntsho', 'Sonam', 'Thinley', 'Yangchen',
    ];

    /** @var list<string> invented names */
    private const array FAMILY_NAMES = ['Demo', 'Example', 'Sample', 'Fictive', 'Madeup'];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new LogicException('DemoSeeder runs only in the local and testing environments.');
        }

        if ($this->seeded()) {
            $this->command?->info('The demo schools exist; nothing to do.');

            return;
        }

        $owner = $this->owner();
        Auth::guard('web')->setUser($owner);
        try {
            $pilot = app(CreateSchool::class)->handle('Demo Pilot School', self::PILOT, 'Asia/Thimphu', 'Deki Example', 'admin@demo-pilot-school.example', null);
            $second = app(CreateSchool::class)->handle('Second Demo School', self::SECOND, 'Asia/Thimphu', 'Karma Example', 'admin@second-demo-school.example', null);
        } finally {
            Auth::guard('web')->forgetUser();
        }

        // Each school's admin, the accountant and the principal, bound to their staff records as a sign-in would
        // (outside any school), so every audit row names who acted.
        $pilotAdmin = self::userFor('admin@demo-pilot-school.example');
        $secondAdmin = self::userFor('admin@second-demo-school.example');
        $pilotYear = app(CurrentSchool::class)->run($pilot, fn (): AcademicYear => $this->as($pilot, $pilotAdmin, fn (): AcademicYear => $this->people($pilot, pilot: true)));
        app(CurrentSchool::class)->run($second, fn (): AcademicYear => $this->as($second, $secondAdmin, fn (): AcademicYear => $this->people($second, pilot: false)));

        $accountant = self::userFor('accounts@demo-pilot-school.example');
        $principal = self::userFor('principal@demo-pilot-school.example');
        app(CurrentSchool::class)->run($pilot, fn () => $this->as($pilot, $accountant, fn () => $this->money($pilot, $pilotYear, $accountant, $principal)));

        $this->command?->info('Demo seeded: sign in at /s/'.self::PILOT.'/login as admin@demo-pilot-school.example or accounts@demo-pilot-school.example (the code is in storage/logs/laravel.log).');
    }

    /**
     * Whether the demo is seeded already: false with neither school; true with both and the pilot holding the seed's
     * last payment. Anything between is a seed that stopped midway, which this seeder cannot finish: refused.
     */
    private function seeded(): bool
    {
        $schools = School::query()->whereIn('slug', [self::PILOT, self::SECOND])->get()->keyBy('slug');
        if ($schools->isEmpty()) {
            return false;
        }
        $pilot = $schools->get(self::PILOT);
        if ($schools->count() === 2 && $pilot !== null
            && app(CurrentSchool::class)->run($pilot, fn (): bool => FeePayment::query()->where('bank_ref', self::LAST_PAYMENT_REF)->exists())) {
            return true;
        }

        throw new LogicException('A demo school exists but its seed did not finish. Seed on a fresh scratch database, or finish the school by hand; this seeder never deletes.');
    }

    /** The demo platform owner, made or found by `sms:make-owner`. */
    private function owner(): User
    {
        if (Artisan::call('sms:make-owner', ['name' => 'Demo Owner', '--email' => self::OWNER_EMAIL]) !== 0) {
            throw new LogicException('sms:make-owner failed: '.Artisan::output());
        }

        return UserIdentifier::query()->where('value', self::OWNER_EMAIL)->firstOrFail()->user()->firstOrFail();
    }

    /** The user who proves $email, bound to its school records as a sign-in binds them. Call outside any school. */
    public static function userFor(string $email): User
    {
        return app(IdentityBinder::class)->onVerified(Identifier::parse($email) ?? throw new LogicException("Not an email: {$email}"));
    }

    /**
     * The current school's year, classes, sections, staff and students. The pilot also gets an accountant and a
     * principal, and its student 0 may sign in; the two schools' admission numbers and phones differ.
     */
    private function people(School $school, bool $pilot): AcademicYear
    {
        $domain = $school->slug.'.example';
        $start = self::yearStart(app(SchoolClock::class)->today());
        $year = app(SaveAcademicYear::class)->handle(['name' => $start->format('Y'), 'starts_on' => $start->toDateString(), 'ends_on' => $start->setDate($start->year, 12, 15)->toDateString()]);
        app(MakeYearCurrent::class)->handle($year);

        $facilitators = [];
        foreach (range(1, 3) as $i) {
            $facilitators[] = app(SaveStaff::class)->handle(['name' => self::FIRST_NAMES[$i + 9].' Facilitator', 'email' => "facilitator{$i}@{$domain}", 'staff_no' => sprintf('F-%03d', $i), 'roles' => ['facilitator']]);
        }
        if ($pilot) {
            app(SaveStaff::class)->handle(['name' => 'Pema Accounts', 'email' => "accounts@{$domain}", 'staff_no' => 'A-001', 'roles' => ['accountant']]);
            app(SaveStaff::class)->handle(['name' => 'Dorji Principal', 'email' => "principal@{$domain}", 'staff_no' => 'P-001', 'roles' => ['principal']]);
        }

        $sections = [];
        foreach (self::CLASSES as $position => $name) {
            $class = app(SaveClass::class)->handle(['name' => $name, 'position' => $position]);
            $sections[] = app(SaveSection::class)->handle(['academic_year_id' => $year->id, 'class_id' => $class->id, 'name' => 'A',
                'class_facilitator_staff_id' => $facilitators[intdiv($position, 3)]->id]);
        }

        $guardian = null;
        foreach (range(0, self::STUDENTS - 1) as $i) {
            $student = app(SaveStudent::class)->handle([
                'first_name' => self::FIRST_NAMES[$i], 'last_name' => self::FAMILY_NAMES[$i % count(self::FAMILY_NAMES)],
                'admission_no' => sprintf('%s-%03d', $pilot ? 'D1' : 'S2', $i + 1),
                'gender' => $i % 2 === 0 ? 'female' : 'male', 'date_of_birth' => $start->subYears(4 + $i % 9 + 1)->toDateString(),
                ...($pilot && $i === 0 ? ['email' => "student1@{$domain}", 'login_enabled' => true] : []),
            ]);
            // A sibling shares the guardian of the one before; the last student's guardian is the one in both schools.
            if (! in_array($i - 1, self::SIBLING_FIRSTS, true)) {
                $guardian = app(SaveGuardian::class)->handle($i === self::STUDENTS - 1
                    ? ['name' => 'Ap Shared Guardian', 'phone' => self::SHARED_PHONE, 'relation' => 'father']
                    : ['name' => 'Parent of '.self::FIRST_NAMES[$i], 'phone' => sprintf('+975%d%06d', $pilot ? 17 : 16, $i + 1), 'relation' => 'mother']);
            }
            app(LinkGuardian::class)->handle($guardian ?? throw new LogicException('no guardian'), $student, true, $guardian->relation === 'father' ? GuardianRole::Father : GuardianRole::Mother);
            app(EnrolStudent::class)->handle($student, $sections[$i % count($sections)], $start);
        }

        return $year;
    }

    /** The first of March of the academic year today falls in (or follows, before March). */
    public static function yearStart(CarbonImmutable $today): CarbonImmutable
    {
        return CarbonImmutable::create($today->month >= 3 ? $today->year : $today->year - 1, 3, 1) ?? throw new LogicException('date');
    }

    /** The pilot's Books and Fees, as its accountant (and its principal for the one approval). */
    private function money(School $school, AcademicYear $year, User $accountant, User $principal): void
    {
        $start = CarbonImmutable::parse($year->starts_on->toDateString());
        $today = app(SchoolClock::class)->today();
        app(CompleteBooksSetup::class)->handle($start->startOfYear(), $start, ['Bank of Bhutan', 'Bhutan National Bank']);
        app(SwitchFeesOn::class)->handle($start);
        app(CreateFeeCalendar::class)->handle($year, null);
        $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with(['lines', 'terms'])->sole();
        $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['amount']], $draft->priceLines());
        app(PublishSchedule::class)->handle($draft, $start, $lines, $draft->rates());

        $enrolments = Enrolment::query()->select('enrolments.*')->join('students', 'students.id', '=', 'enrolments.student_id')->orderBy('students.admission_no')->get()->all();
        $ids = fn (array $indexes): array => array_map(fn (int $i): string => $enrolments[$i]->id, $indexes);
        app(SetPlanForMany::class)->handle($ids(self::HALF_YEARLY), FeePlan::HalfYearly, $start);
        app(SetPlanForMany::class)->handle($ids(self::ANNUAL), FeePlan::Annual, $start);

        // A quarter off tuition for one student, the accountant's proposal and the principal's approval.
        $concession = app(ProposeConcession::class)->handle($enrolments[self::SCHOLAR], FeeConcessionType::query()->where('name', 'Scholarship')->firstOrFail(),
            FeeHead::query()->where('code', 'TUI')->firstOrFail(), ConcessionMethod::Percent, '0.25', null, $start, null, 'Merit scholarship');
        $this->as($school, $principal, fn (): FeeConcession => app(ApproveConcession::class)->handle($concession));
        $this->actAs($school, $accountant);

        // The old books' balances on the switch-over date: one owed, one in credit.
        $arrears = $enrolments[self::OPENING_ARREARS];
        app(RecordOpeningArrears::class)->handle($arrears->student_id, $arrears->id, Money::ngultrum(7_500), $start->subDays(10), 'Unpaid fees from the old books');
        app(RecordOpeningCredit::class)->handle($enrolments[self::OPENING_CREDIT]->student_id, Money::ngultrum(3_000), $enrolments[self::OPENING_CREDIT]->id);

        // One run's reads (heads, prices, calendar, settings) for every enrolment, as the nightly job shares them.
        $context = new DuesContext;
        foreach ($enrolments as $enrolment) {
            app(GenerateDues::class)->handle($enrolment->id, $today, $context);
        }

        $accounts = LedgerAccount::query()->whereIn('name', ['Bank of Bhutan', 'Bhutan National Bank'])->orWhere('code', '1010')->get();
        $bob = $accounts->firstWhere('name', 'Bank of Bhutan')->id ?? throw new LogicException('no Bank of Bhutan account');
        $bnb = $accounts->firstWhere('name', 'Bhutan National Bank')->id ?? throw new LogicException('no Bhutan National Bank account');
        $cash = $accounts->firstWhere('code', '1010')->id ?? throw new LogicException('no cash on hand account');
        $owed = Outstanding::perStudent();
        $pay = fn (PaymentMethod $method, string $account, ?string $ref, array $lines) => app(RecordPayment::class)->handle(new RecordPaymentInput(
            (string) Str::uuid7(), $today, $method, $account, $ref, null, null,
            array_map(fn (array $line): PaymentLineInput => new PaymentLineInput($enrolments[$line[0]]->student_id, $line[1]), $lines),
        ));
        $pay(PaymentMethod::Mbob, $bob, 'MB-DEMO-1001', [[12, Money::ngultrum(28_000)]]);
        $pay(PaymentMethod::Mpay, $bnb, 'MP-DEMO-2001', [[13, Money::ngultrum(42_000)]]);
        $pay(PaymentMethod::Cash, $cash, null, [[14, Money::ngultrum(14_000)]]);
        // One payment for a sibling pair, shared between them.
        [$sibling] = self::SIBLING_FIRSTS;
        $pay(PaymentMethod::Mbob, $bob, 'MB-DEMO-1002', [[$sibling, Money::ngultrum(14_000)], [$sibling + 1, Money::ngultrum(14_000)]]);
        // Everything owed and Nu. 4,000 more: held in advance. Written last: it marks the seed finished (seeded()).
        $pay(PaymentMethod::Mpay, $bnb, self::LAST_PAYMENT_REF, [[15, ($owed[$enrolments[15]->student_id] ?? Money::zero())->plus(Money::ngultrum(4_000))]]);
    }

    /**
     * $work run with $user signed in for the Actions in $school (no session: the console), then nobody signed in.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function as(School $school, User $user, Closure $work): mixed
    {
        $this->actAs($school, $user);
        try {
            return $work();
        } finally {
            app()->forgetInstance(AccessContext::class);
            Auth::guard('web')->forgetUser();
        }
    }

    /** Signs $user in for the Actions, with their access in $school bound. */
    private function actAs(School $school, User $user): void
    {
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, app(SchoolAccess::class)->resolve($user, $school));
    }
}
