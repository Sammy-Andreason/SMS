<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Actions\ApproveConcession;
use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\ArchiveFeeHead;
use App\Modules\Fees\Actions\CreateFeeCalendar;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\MarkDepositReleasePaid;
use App\Modules\Fees\Actions\ProposeConcession;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RecordOpeningDeposit;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\RequestDepositRelease;
use App\Modules\Fees\Actions\SaveFeeHead;
use App\Modules\Fees\Actions\SaveInstalment;
use App\Modules\Fees\Actions\SendPaymentClaim;
use App\Modules\Fees\Actions\SetPlanForMany;
use App\Modules\Fees\Actions\SettleAwayMonths;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Queries\DuesContext;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Fees\Support\PlanDiscountLastDay;
use App\Modules\Ledger\Actions\ArchiveAccount;
use App\Modules\Ledger\Actions\CompleteBooksSetup;
use App\Modules\Ledger\BudgetStatus;
use App\Modules\Ledger\Models\Budget;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Payables\PayablesPermission;
use App\Modules\People\Actions\EnrolStudent;
use App\Modules\People\Actions\LinkGuardian;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveGuardian;
use App\Modules\People\Actions\SaveStaff;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\GuardianRole;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Actions\MakeYearCurrent;
use App\Modules\School\Actions\SaveAcademicYear;
use App\Modules\School\Actions\SaveClass;
use App\Modules\School\Actions\SaveSection;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Authorization\Actions\SaveSchoolRole;
use App\Platform\Identity\Identifier;
use App\Platform\Identity\IdentityBinder;
use App\Platform\Identity\Models\User;
use App\Platform\Identity\Models\UserIdentifier;
use App\Platform\Money\Money;
use App\Platform\Owner\Actions\CreateSchool;
use App\Platform\Settings\Actions\SaveSetting;
use App\Platform\Settings\SchoolModules;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Closure;
use Database\Seeders\Demo\ActsAs;
use Database\Seeders\Demo\DemoBooks;
use Database\Seeders\Demo\PilotChart;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use LogicException;

/**
 * Local development and tests only: the two-school demo (Task 21; what it holds is listed below, and the root README
 * points here). Every row is written through the real Actions (audited, in their lock order, each as a signed-in
 * user: the school admin for People, the accountant and the principal for the money), each school inside its own
 * CurrentSchool::run, so the seeder never switches school inside a transaction. Every person is invented. Sends
 * nothing (no reminder runs; the only job queued is the bank matcher each statement import asks for, which sends
 * nothing). Does nothing once seeded, or on a demo seeded before its books (with a message); refuses a half-finished
 * seed, which it cannot finish (the seed is many transactions, and nothing is ever deleted on `sms`).
 *
 *  - A platform owner (`sms:make-owner`, owner@demo-sms.example).
 *  - "Demo Pilot School" and "Second Demo School" (CreateSchool, as the owner), each with classes ELC, PP and I to VII,
 *    section A of each in the current academic year (March to mid-December), a school admin, three facilitators as
 *    the sections' class facilitators, and twenty students enrolled, each with a guardian (two pairs of siblings
 *    share one). One pilot student may sign in (login_enabled). One guardian's phone is on a child in both schools.
 *    The pilot has a 21st student, who joined a fortnight before the seed day on the yearly plan: his charges are
 *    overdue, and carry no discount offer, since he joined after the school's last day of 31 March (JOINER).
 *  - Each school also has an accountant and a principal. The pilot also has a "Director" role of its own (approves bills
 *    above the principal's limit and sees the bills; pilot plan B1.3) and one invented director holding it.
 *  - Demo Pilot School only (the fees side, end to end; task 21 carry 1): Books set up
 *    from 1 January (switched over on 1 March, two bank accounts); fees switched on from March; the default fee
 *    calendar; the schedule published at the pilot school's own prices (PILOT_FEES: the school fee, the standard
 *    list's Tuition head renamed "School fee", Nu. 12,500 a month, so Nu. 37,500 an instalment, Nu. 75,000 a half-year
 *    and Nu. 150,000 a year; admission Nu. 2,000 once; the additional learning resource fee Nu. 2,000 a year). The
 *    rules are the pilot accountant's answers of 21 December 2026: nobody pays month by month, so the school's default
 *    plan is the four instalments, charged on 3 March, 1 April, 1 July and 1 October and due on 9 March, 7 April,
 *    7 July and 7 October; the yearly plan is 5% off when paid by 31 March, the one last day for everyone
 *    (`fees.plan_discount.last_day`; half-yearly and the instalments have no discount); a leaver pays up to the
 *    month they leave in (every school's default); a deposit is paid back only when no fees are owed
 *    (`fees.deposit.refund_needs_no_dues`). Three students half-yearly (its second instalment on 1 July, due on the
 *    10th; pilot plan F1.2) and four yearly, the rest on the four instalments, none monthly; one 25% scholarship, a
 *    5% Sibling concession for a second child and a 10% one for a third child, both yearly (each proposed by the
 *    accountant, approved by the principal);
 *    one opening arrears and one opening credit; the yearly payers' year charged on 1 March, the rest of the dues
 *    generated to today, each on its issue day; the year paid in time in March by a lump-sum payer (Nu. 1,42,500, the
 *    discount of Nu. 7,500 earned), by the second child (Nu. 1,35,000) and by the third (Nu. 1,27,500), each entered
 *    on the day received, and late on 1 April by the third yearly payer (Nu. 1,42,500, the Nu. 7,500 still owed); a
 *    leaver who left on 14 April, billed March and April only, and one who left the same day and came back on
 *    5 October, never settled, whose months away (May to September) are settled; payments by mBoB, MPay and cash, one
 *    shared by a sibling pair and one that leaves money in advance; and two parents' payment proof waiting in the
 *    accountant's queue, each sent from the app (SendPaymentClaim) by the child's guardian, signed in, with a
 *    generated screenshot. They post nothing until confirmed. Second Demo School has no fees (Books set up the same
 *    way, fees off).
 *  - Both schools (accounting plan G6, Demo\DemoBooks): Payables and Banking on, the opening figures and journal, a
 *    year of bills, payments, petty cash, transfers, bank charges and interest to today, a statement a month for
 *    each bank built from the books and matched, every month but the latest two reconciled and closed, and the
 *    year's budget approved. Each school's figures and suppliers are its own.
 *
 *     php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    use ActsAs;

    public const string PILOT = 'demo-pilot-school';

    public const string SECOND = 'second-demo-school';

    public const string OWNER_EMAIL = 'owner@demo-sms.example';

    /** The pilot's director (pilot plan B1.3): approves the bills above the principal's limit. */
    public const string DIRECTOR_EMAIL = 'director@demo-pilot-school.example';

    /**
     * The guardian whose phone is on a child record in both schools (one login, two schools). An invented number:
     * all noughts after the prefix the phone rule needs (accountant round 2 review).
     */
    public const string SHARED_PHONE = '+97577000000';

    /** That guardian's email, the same in both schools (every parent has an email). */
    public const string SHARED_EMAIL = 'shared.parent@demo-sms.example';

    /** @var list<string> */
    public const array CLASSES = ['ELC', 'PP', 'I', 'II', 'III', 'IV', 'V', 'VI', 'VII'];

    /** The bank reference of the pilot's last fee payment, written before the books. */
    public const string LAST_PAYMENT_REF = 'MP-DEMO-2002';

    /** The second school's banks, named in Books setup: 1100 and 1110. */
    public const array BANKS = ['Bank of Bhutan', 'Bhutan National Bank'];

    /**
     * The pilot's banks (1100 and 1110), as the pilot school's accountant described them on 15 December 2026: two
     * accounts with one bank, the school's own and the enrichment program's. Names only; no real account number.
     */
    public const array PILOT_BANKS = ['BNB School Account', 'BNB Enrichment Program'];

    /**
     * The pilot's prices in ngultrum, by fee head, from the pilot school's fee document for 2026: tuition (Nu. 150,000
     * a year) a month; the admission fee, once; the additional learning resource fee, once a year.
     */
    public const array PILOT_FEES = ['TUI' => 12_500, 'ADM' => 2_000, 'DEV' => 2_000];

    /** The pilot's name for its once-a-year head (the standard list's Development). */
    public const string LEARNING_RESOURCE_FEE = 'Additional learning resource fee';

    /** The enrichment program's invented monthly fee, in ngultrum; a joiner pays for the days left in the month. */
    public const int ENRICHMENT_MONTHLY = 3_000;

    /** The pilot student (by index) who joins the enrichment program on the seed day. */
    private const int ENRICHMENT_JOINER = 16;

    private const int STUDENTS = 20;

    /** The school's standard security deposit, in ngultrum (pilot plan B2.6). */
    public const int DEPOSIT = 12_500;

    /** The students (by admission order) whose deposit is received today, those whose came from the old books, and the leaver whose is released. */
    private const array DEPOSITS_RECEIVED = [1, 3, 5];

    private const array DEPOSITS_OPENING = [7, 8];

    private const int DEPOSIT_LEAVER = 17;

    /** Students (by index) who share their guardian with the next index: two sibling pairs. */
    private const array SIBLING_FIRSTS = [0, 2];

    /** The pilot's students (by index, in admission order) on each plan other than the school's default (the four instalments), and given a concession or an opening balance. */
    private const array HALF_YEARLY = [4, 5, 6];

    private const array ANNUAL = [3, 7, 8, 19];

    /**
     * The annual payers (pilot plan F2.4): the second child of a sibling pair, with a 5% Sibling concession, who pays
     * the year less both in March; the lump-sum payer, who pays Nu. 1,42,500 in March; and the one who pays it on
     * 1 April, too late for the discount.
     */
    private const int SIBLING_SECOND = 3;

    private const int LUMP_SUM = 7;

    private const int LATE_ANNUAL = 8;

    /**
     * A third child on annual (pilot plan Z1, spec 6.2): a 10% Sibling concession on the full fee, who pays the year less
     * both in March, Nu. 1,27,500. Its guardian is the one shared with the second school, not the sibling pair's (R214).
     */
    private const int SIBLING_THIRD = 19;

    /**
     * The pilot's own issue and due days (the accountant's answer 17 of 21 December 2026), each as [months after the
     * fee year's first, the day charged, the day due]: the four instalments are charged on 3 March, 1 April, 1 July
     * and 1 October and due on 9 March, 7 April, 7 July and 7 October (her payment windows: 3 to 9 March, then the
     * 1st to the 7th); the half-yearly plan's second on 1 July, due on the 10th (pilot plan F1.2). By plan, then seq;
     * a row not listed keeps the default's dates.
     */
    private const array PILOT_DATES = [
        'quarterly' => [1 => [0, 3, 9], 2 => [1, 1, 7], 3 => [4, 1, 7], 4 => [7, 1, 7]],
        'half_yearly' => [2 => [4, 1, 10]],
    ];

    /** The pilot's one last day to earn the yearly plan's discount, as the setting keeps it: 31 March. */
    public const string PILOT_LAST_DAY = '03-31';

    /** The pilot's name for its main fee head (the standard list's Tuition): the school has no "tuition", only the school fee. */
    public const string SCHOOL_FEE = 'School fee';

    private const int SCHOLAR = 9;

    private const int OPENING_ARREARS = 10;

    private const int OPENING_CREDIT = 11;

    /**
     * The pilot's leaver and returner, both on the four instalments, who left on 14 April, under the rule that a leaver
     * pays up to the month they leave in (the accountant's answer 7 of 21 December 2026; every school's default): the
     * leaver is billed March and April and never after; the returner, back on 5 October and never settled, has May to
     * September as the months away, settled.
     */
    private const int LEAVER = 12;

    private const int RETURNER = 14;

    /** Their leaving day and the returner's return, as [months, days] after the fee year's first day: 14 April, 5 October. */
    private const array LEFT_ON = [1, 13];

    private const array BACK_ON = [7, 4];

    /**
     * The pilot's 21st student (by index; not-done list, item A), who joins mid-year on the annual plan JOINER_DAYS_AGO
     * days before the seed day (never after the year's last day, and only from the year's second month): his charges
     * are issued the day he joins and due ten days later, so on the seed day they are overdue. He joined after the
     * school's last day for the yearly plan's discount (31 March), so his year carries no offer: paying in full later
     * in the year earns nothing (the accountant's answer 3). A live offer shows only on a demo seeded in March.
     */
    private const int JOINER = 20;

    private const int JOINER_DAYS_AGO = 15;

    private const string JOINER_NAME = 'Dawa';

    /**
     * The pilot's waiting payment proof: [student index, method, journal number as typed], Nu. 12,500 each (a month's
     * tuition), paid today. Each is for a student on the four instalments who owes more than that (pilot browser test, minor 26).
     */
    private const array CLAIMS = [[11, 'mbob', '7729 0415'], [10, 'mpay', '8831-0522']];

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
        // Each claim's guardian signs in as the app's sign-in binds them (outside any school), then sends the proof.
        $parents = array_map(fn (array $claim): User => self::userFor(sprintf('parent%d@%s.example', $claim[0] + 1, self::PILOT)), self::CLAIMS);
        app(CurrentSchool::class)->run($pilot, fn () => $this->claims($pilot, $parents));

        // A year of books for each school (accounting plan G6): the second school's Books set up first. The second
        // school's budget is the seed's last write (seeded()).
        $switchOver = CarbonImmutable::parse($pilotYear->starts_on->toDateString());
        $secondAccountant = self::userFor('accounts@second-demo-school.example');
        app(CurrentSchool::class)->run($second, fn () => $this->as($second, $secondAccountant, fn () => app(CompleteBooksSetup::class)->handle($switchOver->startOfYear(), $switchOver, self::BANKS)));
        foreach ([$pilot, $second] as $school) {
            $accountant = self::userFor("accounts@{$school->slug}.example");
            $principal = self::userFor("principal@{$school->slug}.example");
            $director = $school->is($pilot) ? self::userFor(self::DIRECTOR_EMAIL) : null;
            app(CurrentSchool::class)->run($school, fn () => (new DemoBooks($school, $accountant, $principal, $switchOver, app(SchoolClock::class)->today(), $director))->seed());
        }

        $this->command?->info('Demo seeded: sign in at /s/'.self::PILOT.'/login as admin@demo-pilot-school.example or accounts@demo-pilot-school.example (the code is in storage/logs/laravel.log).');
    }

    /**
     * Whether the demo is seeded already: false with neither school; true with both and the second school's budget
     * approved (the seed's last write). A demo seeded before its books (the pilot's last payment there, Payables never
     * switched on in either school) is left as it is, with a message: the books cannot be added to it, as its months
     * may hold other work. Anything else is a seed that stopped midway, which this seeder cannot finish: refused.
     */
    private function seeded(): bool
    {
        $schools = School::query()->whereIn('slug', [self::PILOT, self::SECOND])->get()->keyBy('slug');
        if ($schools->isEmpty()) {
            return false;
        }
        $pilot = $schools->get(self::PILOT);
        $second = $schools->get(self::SECOND);
        if ($pilot !== null && $second !== null) {
            if (app(CurrentSchool::class)->run($second, fn (): bool => Budget::query()->where('status', BudgetStatus::Approved)->exists())) {
                return true;
            }
            $paid = app(CurrentSchool::class)->run($pilot, fn (): bool => FeePayment::query()->where('bank_ref', self::LAST_PAYMENT_REF)->exists());
            $payables = fn (School $school): bool => app(CurrentSchool::class)->run($school, fn (): bool => app(SchoolModules::class)->isOn('payables'));
            if ($paid && ! $payables($pilot) && ! $payables($second)) {
                $this->command?->warn('The demo schools were seeded before their books: nothing done. Seed on a fresh scratch database for the books.');

                return true;
            }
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
     * The current school's year, classes, sections, staff and students. Each school gets an accountant and a principal;
     * the pilot also its Director role and director (made before Books, so the principal's limit can be set), and its
     * student 0 may sign in; the two schools' admission numbers and phones differ.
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
        app(SaveStaff::class)->handle(['name' => $pilot ? 'Pema Accounts' : 'Tashi Accounts', 'email' => "accounts@{$domain}", 'staff_no' => 'A-001', 'roles' => ['accountant']]);
        app(SaveStaff::class)->handle(['name' => $pilot ? 'Dorji Principal' : 'Yangzom Principal', 'email' => "principal@{$domain}", 'staff_no' => 'P-001', 'roles' => ['principal']]);
        if ($pilot) {
            // Spec 3.3 (R50): a role of the school's own, not the principal's tier; its approvals inbox is derived.
            $director = app(SaveSchoolRole::class)->handle(['name' => 'Director', 'description' => 'Approves bills above the principal\'s limit.',
                'permissions' => [PayablesPermission::BILL_APPROVE_HIGH, PayablesPermission::REPORT_VIEW]]);
            app(SaveStaff::class)->handle(['name' => 'Ugyen Director', 'email' => self::DIRECTOR_EMAIL, 'staff_no' => 'D-001', 'roles' => [$director->id]]);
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
                    ? ['name' => 'Ap Shared Guardian', 'phone' => self::SHARED_PHONE, 'email' => self::SHARED_EMAIL, 'relation' => 'father']
                    : ['name' => 'Parent of '.self::FIRST_NAMES[$i], 'phone' => sprintf('+975%d%06d', $pilot ? 17 : 16, $i + 1), 'email' => sprintf('parent%d@%s', $i + 1, $domain), 'relation' => 'mother']);
            }
            app(LinkGuardian::class)->handle($guardian ?? throw new LogicException('no guardian'), $student, true, $guardian->relation === 'father' ? GuardianRole::Father : GuardianRole::Mother);
            app(EnrolStudent::class)->handle($student, $sections[$i % count($sections)], $start);
        }
        if ($pilot) {
            $this->leaverAndReturner($start, $sections);
            $this->joiner($start, $sections, $domain);
        }

        return $year;
    }

    /**
     * The day the pilot's mid-year joiner (JOINER) joins: JOINER_DAYS_AGO days before today, but never after the year's
     * last day (15 December); null when that falls in the year's first month or before, when there is no mid-year yet.
     */
    private static function joinerOn(CarbonImmutable $start, CarbonImmutable $today): ?CarbonImmutable
    {
        $on = $today->subDays(self::JOINER_DAYS_AGO)->min($start->setDate($start->year, 12, 15));

        return $on->lessThan($start->addMonth()) ? null : $on;
    }

    /**
     * The pilot's mid-year joiner, as the school admin admits him on the day he joins (joinerOn()): a student with a
     * guardian of his own, enrolled from that day. His plan is set with the annual payers'; his dues are made that day.
     *
     * @param  list<Section>  $sections  by class position
     */
    private function joiner(CarbonImmutable $start, array $sections, string $domain): void
    {
        $on = self::joinerOn($start, app(SchoolClock::class)->today());
        if ($on === null) {
            return;
        }
        $i = self::JOINER;
        $student = app(SaveStudent::class)->handle([
            'first_name' => self::JOINER_NAME, 'last_name' => self::FAMILY_NAMES[$i % count(self::FAMILY_NAMES)], 'admission_no' => sprintf('D1-%03d', $i + 1),
            'gender' => 'male', 'date_of_birth' => $start->subYears(7)->toDateString(),
        ]);
        $guardian = app(SaveGuardian::class)->handle(['name' => 'Parent of '.self::JOINER_NAME, 'phone' => sprintf('+975%d%06d', 17, $i + 1), 'email' => sprintf('parent%d@%s', $i + 1, $domain), 'relation' => 'mother']);
        app(LinkGuardian::class)->handle($guardian, $student, true, GuardianRole::Mother);
        app(EnrolStudent::class)->handle($student, $sections[$i % count($sections)], $on);
    }

    /**
     * The pilot's leaver and returner (LEAVER, RETURNER; pilot plan F3.2), as the school admin records them: both leave
     * on 14 April, the returner is re-admitted into the same section on 5 October. Written before fees are switched
     * on, so the dues are generated knowing it. On a seed day before 14 April, neither; before the return, the leaver only.
     *
     * @param  list<Section>  $sections  by class position
     */
    private function leaverAndReturner(CarbonImmutable $start, array $sections): void
    {
        $today = app(SchoolClock::class)->today();
        $leftOn = $start->addMonths(self::LEFT_ON[0])->addDays(self::LEFT_ON[1]);
        $backOn = $start->addMonths(self::BACK_ON[0])->addDays(self::BACK_ON[1]);
        if ($leftOn->greaterThan($today)) {
            return;
        }
        // The leaver from 14 April on, so the demo shows the rule most of the year (final review C, m53); the returner
        // only once back, as a student who left and came back.
        $students = Student::query()->orderBy('admission_no')->get()->all();
        $back = ! $backOn->greaterThan($today);
        foreach ($back ? [self::LEAVER, self::RETURNER] : [self::LEAVER] as $index) {
            app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $leftOn->toDateString()], $students[$index]);
        }
        if ($back) {
            app(ReadmitStudent::class)->handle($students[self::RETURNER]->refresh(), $sections[self::RETURNER % count($sections)], $backOn);
        }
    }

    /**
     * The pilot's waiting payment proof (CLAIMS), each sent by its guardian's user ($parents, in CLAIMS order) through
     * the app's Action, with a small PNG made here as the screenshot.
     *
     * @param  list<User>  $parents
     */
    private function claims(School $school, array $parents): void
    {
        $today = app(SchoolClock::class)->today();
        $students = Student::query()->orderBy('admission_no')->get()->all();
        foreach (self::CLAIMS as $n => [$index, $method, $journal]) {
            $shot = self::screenshot();
            try {
                $this->as($school, $parents[$n], fn (): FeePaymentClaim => app(SendPaymentClaim::class)->handle($students[$index],
                    ['amount' => '12500', 'method' => $method, 'journal_number' => $journal, 'paid_on' => $today->toDateString(), 'note' => null],
                    new UploadedFile($shot, 'payment.png', 'image/png', null, true)));
            } finally {
                @unlink($shot);
            }
        }
    }

    /** A temporary PNG file standing for a phone's payment screenshot; the caller deletes it. */
    private static function screenshot(): string
    {
        $image = imagecreatetruecolor(320, 200) ?: throw new LogicException('GD could not make the screenshot');
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 240, 244, 248));
        $path = (string) tempnam(sys_get_temp_dir(), 'demo-proof');
        imagepng($image, $path);

        return $path;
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
        app(CompleteBooksSetup::class)->handle($start->startOfYear(), $start, self::PILOT_BANKS);
        app(SwitchFeesOn::class)->handle($start);
        $this->withoutHostelAndMess();
        // The school's own expense headings and capital items, as its accountant sent them on 15 December 2026.
        PilotChart::apply();
        app(CreateFeeCalendar::class)->handle($year, null);
        $this->pilotDates($year, $start);
        // The accountant's answers of 21 December 2026, set before any dues: nobody pays month by month, so a student
        // is on the four instalments until the office sets another plan; and the yearly plan's discount is earned by
        // 31 March, by everyone. A leaver pays up to the month they leave in, which is every school's default.
        app(SaveSetting::class)->handle('fees.default_plan', FeePlan::Quarterly->value);
        app(SaveSetting::class)->handle(PlanDiscountLastDay::SETTING, self::PILOT_LAST_DAY);
        $draft = FeeScheduleVersion::query()->where('academic_year_id', $year->id)->with(['lines', 'terms'])->sole();
        // The school's own prices, for every class, in place of the draft's default (tuition Nu. 14,000 a month).
        $heads = FeeHead::query()->whereIn('code', array_keys(self::PILOT_FEES))->get()->keyBy('code');
        app(SaveFeeHead::class)->handle(['name' => self::LEARNING_RESOURCE_FEE], $heads['DEV'] ?? throw new LogicException('no once-a-year fee head'));
        app(SaveFeeHead::class)->handle(['name' => self::SCHOOL_FEE], $heads['TUI'] ?? throw new LogicException('no main fee head'));
        $lines = [];
        foreach (self::PILOT_FEES as $code => $ngultrum) {
            $lines[] = ['head_id' => ($heads[$code] ?? throw new LogicException("no fee head {$code}"))->id, 'class_id' => null, 'amount' => Money::ngultrum($ngultrum)];
        }
        // The annual payers and the second child's Sibling concession (5% off tuition, spec 6.2) are set before the
        // schedule is published, so no charge is made for them yet (saving a plan or a concession makes the dues as of
        // today): their year is charged on 1 March below, the concession written with the charge on the full fee, so
        // Nu. 1,50,000 less 7,500 less the 7,500 to earn is Nu. 1,35,000.
        $enrolments = Enrolment::query()->select('enrolments.*')->join('students', 'students.id', '=', 'enrolments.student_id')->orderBy('students.admission_no')->get()->all();
        $ids = fn (array $indexes): array => array_map(fn (int $i): string => $enrolments[$i]->id, $indexes);
        // The mid-year joiner (JOINER), where the seed day has one, pays annually too.
        $annual = isset($enrolments[self::JOINER]) ? [...self::ANNUAL, self::JOINER] : self::ANNUAL;
        // The plans and concessions are set on the switch-over day, as the office would have: a plan saved makes the
        // dues as of the school's today, so the clock stands on 1 March meanwhile, and no charge is dated later than
        // its issue day (pilot browser test, Major 7).
        $this->onDay($start, function () use ($ids, $annual, $start, $enrolments, $heads, $school, $principal, $accountant, $draft, $lines): void {
            app(SetPlanForMany::class)->handle($ids($annual), FeePlan::Annual, $start);
            $sibling = app(ProposeConcession::class)->handle($enrolments[self::SIBLING_SECOND], FeeConcessionType::query()->where('name', 'Sibling')->firstOrFail(),
                $heads['TUI'] ?? throw new LogicException('no tuition head'), ConcessionMethod::Percent, '0.05', null, $start, null, 'Second child in the school');
            $this->as($school, $principal, fn (): FeeConcession => app(ApproveConcession::class)->handle($sibling));
            $this->actAs($school, $accountant);
            $third = app(ProposeConcession::class)->handle($enrolments[self::SIBLING_THIRD], FeeConcessionType::query()->where('name', 'Sibling')->firstOrFail(),
                $heads['TUI'] ?? throw new LogicException('no tuition head'), ConcessionMethod::Percent, '0.1', null, $start, null, 'Third child in the school');
            $this->as($school, $principal, fn (): FeeConcession => app(ApproveConcession::class)->handle($third));
            $this->actAs($school, $accountant);
            // The annual plan 5% off when paid in time (spec R4: 30 days on the term; the pilot's fixed last day, 31 March,
            // set after the calendar, then decides each charge's own last day), set on the draft before it is published (a
            // published term is frozen); quarterly and half-yearly keep the draft's, no discount.
            app(PublishSchedule::class)->handle($draft, $start, $lines, [...$draft->rates(), FeePlan::Annual->value => '0.05'], [FeePlan::Annual->value => 30]);

            app(SetPlanForMany::class)->handle($ids(self::HALF_YEARLY), FeePlan::HalfYearly, $start);

            // A quarter off tuition for one student, the accountant's proposal and the principal's approval.
            $concession = app(ProposeConcession::class)->handle($enrolments[self::SCHOLAR], FeeConcessionType::query()->where('name', 'Scholarship')->firstOrFail(),
                FeeHead::query()->where('code', 'TUI')->firstOrFail(), ConcessionMethod::Percent, '0.25', null, $start, null, 'Merit scholarship');
            $this->as($school, $principal, fn (): FeeConcession => app(ApproveConcession::class)->handle($concession));
            $this->actAs($school, $accountant);
        });

        // The old books' balances on the switch-over date: one owed, one in credit.
        $arrears = $enrolments[self::OPENING_ARREARS];
        app(RecordOpeningArrears::class)->handle($arrears->student_id, $arrears->id, Money::ngultrum(7_500), $start->subDays(10), 'Unpaid fees from the old books');
        app(RecordOpeningCredit::class)->handle($enrolments[self::OPENING_CREDIT]->student_id, Money::ngultrum(3_000), $enrolments[self::OPENING_CREDIT]->id);

        $this->duesOnTheirDays($year, $enrolments, $start, $today);
        // The returner's months away (May to September), settled by the accountant. Their charges were issued in
        // earlier months, so cancelling them waits for the principal (design 6.3), who approves each.
        $returner = FeeEnrolment::query()->where('enrolment_id', $enrolments[self::RETURNER]->id)->first();
        if ($returner !== null && $enrolments[self::RETURNER]->placements()->count() > 1) {
            app(SettleAwayMonths::class)->handle($returner, 'Away from May to September; back on 5 October');
            $waiting = FeeAdjustmentRequest::query()->where('status', AdjustmentRequestStatus::Submitted)
                ->whereIn('fee_charge_id', FeeCharge::query()->where('enrolment_id', $returner->enrolment_id)->select('id'))->get();
            foreach ($waiting as $request) {
                $this->as($school, $principal, fn (): FeeAdjustmentRequest => app(ApproveAdjustmentRequest::class)->handle($request));
            }
            $this->actAs($school, $accountant);
        }
        // School fees go to the school's account (1100) or the cash box; only the enrichment program's to its own (1110).
        $accounts = LedgerAccount::query()->whereIn('code', ['1100', '1110', '1010'])->pluck('id', 'code');
        $bank = $accounts['1100'] ?? throw new LogicException('no school bank account');
        $enrichment = $accounts['1110'] ?? throw new LogicException('no enrichment program bank account');
        $cash = $accounts['1010'] ?? throw new LogicException('no cash on hand account');
        $this->annualPayments($enrolments, $start, $today, $bank);
        $owed = Outstanding::perStudent();
        $pay = fn (PaymentMethod $method, string $account, ?string $ref, array $lines) => app(RecordPayment::class)->handle(new RecordPaymentInput(
            (string) Str::uuid7(), $today, $method, $account, $ref, null, null,
            array_map(fn (array $line): PaymentLineInput => new PaymentLineInput($enrolments[$line[0]]->student_id, $line[1]), $lines),
        ));
        $pay(PaymentMethod::Mbob, $bank, 'MB-DEMO-1001', [[12, Money::ngultrum(25_000)]]);
        $pay(PaymentMethod::Mpay, $bank, 'MP-DEMO-2001', [[13, Money::ngultrum(37_500)]]);
        $pay(PaymentMethod::Cash, $cash, null, [[14, Money::ngultrum(12_500)]]);
        // One payment for a sibling pair, shared between them.
        [$sibling] = self::SIBLING_FIRSTS;
        $pay(PaymentMethod::Mbob, $bank, 'MB-DEMO-1002', [[$sibling, Money::ngultrum(12_500)], [$sibling + 1, Money::ngultrum(12_500)]]);
        $this->enrichment($enrolments[self::ENRICHMENT_JOINER], $owed, $today, $bank, $enrichment, $pay);
        $this->deposits($school, $enrolments, $today, $bank, $accountant, $principal, $pay);
        // Everything owed and Nu. 4,000 more: held in advance. Written last: it marks the seed finished (seeded()).
        $pay(PaymentMethod::Mpay, $bank, self::LAST_PAYMENT_REF, [[15, ($owed[$enrolments[15]->student_id] ?? Money::zero())->plus(Money::ngultrum(4_000))]]);
    }

    /**
     * Each charge issued on its own issue day, as the nightly job would have (pilot browser test, Major 7): the dues run
     * for every enrolment on each issue day of the year's calendar up to today, the clock on that day, then today. An
     * enrolment is run only from the day it starts (the joiner's, admitted mid-year, never on an earlier day); on a day
     * an enrolment starts that is no issue day, only the enrolments starting then, as the office makes a joiner's dues
     * the day it admits him.
     *
     * @param  array<int, Enrolment>  $enrolments  in admission order
     */
    private function duesOnTheirDays(AcademicYear $year, array $enrolments, CarbonImmutable $start, CarbonImmutable $today): void
    {
        $issueDays = FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('issue_on', '>=', $start->toDateString())
            ->where('issue_on', '<=', $today->toDateString())->distinct()->orderBy('issue_on')->pluck('issue_on')
            ->map(fn (mixed $day): string => CarbonImmutable::parse((string) $day)->toDateString())->push($today->toDateString())->unique()->values()->all();
        $joinDays = array_values(array_filter(array_unique(array_map(fn (Enrolment $enrolment): string => $enrolment->joined_on->toDateString(), $enrolments)),
            fn (string $day): bool => $day > $start->toDateString() && $day <= $today->toDateString() && ! in_array($day, $issueDays, true)));
        $days = [...$issueDays, ...$joinDays];
        sort($days);
        foreach ($days as $day) {
            $joinDay = in_array($day, $joinDays, true);
            $this->onDay(CarbonImmutable::parse($day), function () use ($day, $joinDay, $enrolments): void {
                // One run's reads (heads, prices, calendar, settings) for every enrolment, as the nightly job shares them.
                $context = new DuesContext;
                foreach ($enrolments as $enrolment) {
                    $joined = $enrolment->joined_on->toDateString();
                    if ($joined > $day || ($joinDay && $joined !== $day)) {
                        continue;
                    }
                    app(GenerateDues::class)->handle($enrolment->id, CarbonImmutable::parse($day), $context);
                }
            });
        }
    }

    /**
     * The annual payers' payments (pilot plan F2.4), each entered on the day it was received, as the office would have
     * (the clock moved to that day, so "Plan discounts given" flags none: R189): the sibling and the lump-sum payer on
     * 20 March, in time; the third on 1 April, too late. On a seed day before those days, a payment in time is received
     * today and the late one is not made.
     *
     * @param  array<int, Enrolment>  $enrolments  in admission order
     */
    private function annualPayments(array $enrolments, CarbonImmutable $start, CarbonImmutable $today, string $bank): void
    {
        $inTime = $start->addDays(19)->min($today);
        $late = $start->addMonthNoOverflow();
        $payments = [[self::SIBLING_SECOND, 135_000, $inTime, 'MB-DEMO-1004'], [self::LUMP_SUM, 142_500, $inTime, 'MB-DEMO-1005'], [self::SIBLING_THIRD, 127_500, $inTime, 'MB-DEMO-1007']];
        if (! $late->greaterThan($today)) {
            $payments[] = [self::LATE_ANNUAL, 142_500, $late, 'MB-DEMO-1006'];
        }
        foreach ($payments as [$index, $ngultrum, $on, $ref]) {
            $this->onDay($on, fn (): FeePayment => app(RecordPayment::class)->handle(new RecordPaymentInput((string) Str::uuid7(), $on, PaymentMethod::Mbob, $bank, $ref, null, null,
                [new PaymentLineInput($enrolments[$index]->student_id, Money::ngultrum($ngultrum))])));
        }
    }

    /**
     * $do with the clock standing on $day at 10:00 UTC, as the office would have done it that day; the clock as it was
     * after, whatever happens.
     *
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T
     */
    private function onDay(CarbonImmutable $day, Closure $do): mixed
    {
        $now = Carbon::getTestNow();
        Carbon::setTestNow(CarbonImmutable::parse($day->toDateString().' 10:00:00', 'UTC'));
        try {
            return $do();
        } finally {
            Carbon::setTestNow($now);
        }
    }

    /**
     * The pilot's issue and due days (PILOT_DATES) on the fee calendar just made, before any charge uses a row (a used
     * row's dates are frozen): SaveInstalment, as the accountant moves them on the Calendar screen.
     */
    private function pilotDates(AcademicYear $year, CarbonImmutable $start): void
    {
        foreach (self::PILOT_DATES as $plan => $rows) {
            foreach ($rows as $seq => [$months, $issueDay, $dueDay]) {
                $issueOn = $start->addMonths($months)->setDay($issueDay);
                $row = FeePlanInstalment::query()->where('academic_year_id', $year->id)->where('plan', FeePlan::from($plan))->where('seq', $seq)->sole();
                app(SaveInstalment::class)->handle($row, $issueOn, $issueOn->setDay($dueDay));
            }
        }
    }

    /**
     * The security deposits (pilot plan B2.6): the school's standard Nu. 12,500, set by the principal; deposits
     * received today by mBoB into the school's account for some students, and brought from the old books for those
     * who held one before the switch-over; and one leaving student's deposit released, Nu. 10,000 back to the family
     * and Nu. 2,500 kept for damages, asked by the accountant, approved by the principal and paid by transfer today.
     * The school pays a deposit back only when no fees are owed (`fees.deposit.refund_needs_no_dues`, the accountant's
     * answer 10 of 21 December 2026), so that family settles its fees first.
     *
     * @param  array<int, Enrolment>  $enrolments  in admission order
     * @param  Closure(PaymentMethod, string, ?string, list<array{int, Money}>): mixed  $pay
     */
    private function deposits(School $school, array $enrolments, CarbonImmutable $today, string $bank, User $accountant, User $principal, Closure $pay): void
    {
        $this->as($school, $principal, fn () => app(SaveSetting::class)->many(['fees.deposit.amount' => self::DEPOSIT * 100, DepositNumbers::REFUND_NEEDS_NO_DUES_SETTING => true]));
        $this->actAs($school, $accountant);
        $amount = Money::ngultrum(self::DEPOSIT);
        $receive = fn (int $index, string $ref): FeeDeposit => app(RecordDeposit::class)->handle(new RecordDepositInput(
            (string) Str::uuid7(), $enrolments[$index]->student_id, $amount, $today, PaymentMethod::Mbob, $bank, $ref));
        foreach (self::DEPOSITS_RECEIVED as $i => $index) {
            $receive($index, sprintf('MB-DEMO-30%02d', $i + 1));
        }
        foreach (self::DEPOSITS_OPENING as $index) {
            app(RecordOpeningDeposit::class)->handle($enrolments[$index]->student_id, $amount, $enrolments[$index]->id);
        }

        $receive(self::DEPOSIT_LEAVER, 'MB-DEMO-3099');
        // The no-due certificate first: the family pays everything owed, and only then is the deposit asked back.
        $due = Outstanding::perStudent()[$enrolments[self::DEPOSIT_LEAVER]->student_id] ?? Money::zero();
        if ($due->isPositive()) {
            $pay(PaymentMethod::Mbob, $bank, 'MB-DEMO-1008', [[self::DEPOSIT_LEAVER, $due]]);
        }
        $release = app(RequestDepositRelease::class)->handle($enrolments[self::DEPOSIT_LEAVER]->student_id, Money::ngultrum(10_000), Money::ngultrum(2_500), Money::zero(),
            'Leaving at the end of the year; a broken desk kept from the deposit');
        $this->as($school, $principal, fn (): FeeDepositRelease => app(ApproveDepositRelease::class)->handle($release));
        $this->actAs($school, $accountant);
        app(MarkDepositReleasePaid::class)->handle($release->refresh(), RefundMethod::BankTransfer, $bank, 'TR-DEMO-4001', $today);
    }

    /**
     * The pilot school has no hostel and no mess (the accountant's answer 5; the owner, 15 December 2026): their fee
     * heads are archived, then their expense accounts and the group over them. Their income accounts (4040, 4050) stay:
     * ArchiveAccount refuses an account a fee head points at, an archived head too.
     */
    private function withoutHostelAndMess(): void
    {
        foreach (FeeHead::query()->whereIn('code', ['HOS', 'MES'])->get() as $head) {
            app(ArchiveFeeHead::class)->handle($head, 'The school has no hostel and no mess');
        }
        foreach (['5310', '5320', '5300'] as $code) {
            app(ArchiveAccount::class)->handle(LedgerAccount::query()->where('code', $code)->sole());
        }
    }

    /**
     * A student joins the enrichment program today (the accountant's answer 8: a joiner mid-month pays for the days
     * left in the month). Their school fees are settled into the school's account first, so the program's fee, paid
     * into the program's own account, is the one thing that payment settles.
     *
     * @param  array<string, Money>  $owed  what each student owes, by student id
     * @param  Closure(PaymentMethod, string, ?string, list<array{int, Money}>): mixed  $pay
     */
    private function enrichment(Enrolment $enrolment, array $owed, CarbonImmutable $today, string $bank, string $program, Closure $pay): void
    {
        $due = $owed[$enrolment->student_id] ?? Money::zero();
        if ($due->isPositive()) {
            $pay(PaymentMethod::Mbob, $bank, 'MB-DEMO-1003', [[self::ENRICHMENT_JOINER, $due]]);
        }
        $days = $today->daysInMonth;
        $left = $days - $today->day + 1;
        $fee = Money::ngultrum((int) round(self::ENRICHMENT_MONTHLY * $left / $days));
        app(AddAdHocCharge::class)->handle($enrolment->student_id, $enrolment->id, FeeHead::query()->where('code', 'ENR')->firstOrFail()->id, $fee, $today,
            sprintf('Enrichment program, %d to %d %s (%d of %d days)', $today->day, $days, $today->format('F'), $left, $days), $today->startOfMonth(), $today->endOfMonth());
        $pay(PaymentMethod::Mpay, $program, 'MP-DEMO-2003', [[self::ENRICHMENT_JOINER, $fee]]);
    }
}
