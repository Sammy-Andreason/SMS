<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Ledger\Actions\ApplyChartTemplate;
use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The fee race tests' committed school (RaceConnection; the other side a RaceHolder): the books from March 2026 (the
 * chart template: the bank, 1100, and cash, 1010), fees from March, tuition at Nu. 14,000 a month for March and April,
 * published, and $students (first names, Dorji) enrolled from March, each with a fee enrolment on the monthly plan
 * unless $withFeeEnrolment is false; an accountant, Sonam Wangmo, acting. purge() removes everything it committed.
 * Needs a test clock in November 2026.
 */
final readonly class FeeRace
{
    /** @param  array<string, Enrolment>  $enrolments  by first name */
    private function __construct(
        public School $school,
        public User $user,
        public array $enrolments,
        public FeePlanInstalment $march,
        public FeeHead $tuition,
    ) {}

    /**
     * @param  Closure(self): void  $race
     * @param  list<string>  $students
     */
    public static function run(Closure $race, array $students = ['Pema'], bool $withFeeEnrolment = true): void
    {
        $school = null;
        $user = null;

        try {
            RaceConnection::open();
            $school = School::factory()->create();
            $user = User::factory()->create(['display_name' => 'Sonam Wangmo']);
            app(CurrentSchool::class)->set($school);
            Auth::guard('web')->setUser($user);
            app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Accountant], null, [], null, app(PermissionRegistry::class)));

            app(ApplyChartTemplate::class)->handle();
            app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2026-01-01'));
            LedgerChart::switchOverOn('2026-03-01');
            SchoolSetting::query()->create(['key' => 'fees.start_month', 'value' => '2026-03-01']);
            $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
            $tuition = FeeHead::factory()->create(['code' => 'TUI', 'name' => 'Tuition', 'basis' => FeeBasis::Plan]);
            $version = FeeScheduleVersion::factory()->create(['academic_year_id' => $year->id]);
            FeeScheduleLine::factory()->create(['fee_schedule_version_id' => $version->id, 'fee_head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(14_000)]);
            $version->forceFill(['status' => ScheduleStatus::Published, 'published_at' => now(), 'published_by_user_id' => $user->id])->save();
            $march = FeePlanInstalment::factory()->create(['academic_year_id' => $year->id]);
            FeePlanInstalment::factory()->create(['academic_year_id' => $year->id, 'seq' => 2, 'covers_from' => '2026-04-01']);
            $class = SchoolClass::factory()->create();
            $enrolments = [];
            foreach ($students as $first) {
                $student = Student::factory()->create(['first_name' => $first, 'last_name' => 'Dorji']);
                $enrolments[$first] = $enrolment = Enrolment::factory()->create(['student_id' => $student->id, 'academic_year_id' => $year->id, 'class_id' => $class->id, 'joined_on' => '2026-03-01']);
                if ($withFeeEnrolment) {
                    $fe = FeeEnrolment::factory()->create(['enrolment_id' => $enrolment->id, 'billing_from' => '2026-03-01', 'billing_to' => '2027-02-28']);
                    FeeEnrolmentPlan::factory()->create(['fee_enrolment_id' => $fe->id, 'plan' => FeePlan::Monthly, 'effective_from' => '2026-03-01']);
                }
            }

            $race(new self($school, $user, $enrolments, $march, $tuition));
        } finally {
            app()->forgetInstance(AccessContext::class);
            Event::forget(TransactionRolledBack::class);
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            RaceConnection::close(null, fn () => null);
            if ($school instanceof School) {
                self::purge($school);
            }
            $user?->delete();
        }
    }

    /** One of the enrolled students' enrolment, by first name. */
    public function enrolment(string $first): Enrolment
    {
        return $this->enrolments[$first];
    }

    /**
     * Removes what a race committed for $school: every fact through the owner's purge of insert-only tables (a
     * published version's lines with their trigger off), then the rest. A new fee table or fact trigger joins here.
     */
    public static function purge(School $school): void
    {
        ActsInSchool::purgeAudit($school);
        $owner = DB::connection('pgsql_owner');
        $owner->transaction(function () use ($owner, $school): void {
            FactPurge::on($owner);
            $owner->select("select set_config('app.school_id', ?, true)", [$school->id]);
            foreach (['fee_reminders', 'fee_deposit_releases', 'fee_deposits', 'fee_refunds', 'fee_allocations', 'fee_payment_lines', 'fee_payment_claims', 'fee_payments', 'fee_class_acceptances', 'fee_charge_reissues', 'fee_charge_adjustments', 'fee_adjustment_requests', 'fee_concessions', 'fee_concession_types', 'fee_charges'] as $table) {
                $owner->table($table)->delete();
            }
            $owner->statement('alter table fee_schedule_lines disable trigger fee_schedule_lines_published');
            $owner->table('fee_schedule_lines')->delete();
            $owner->statement('alter table fee_schedule_lines enable trigger fee_schedule_lines_published');
            $owner->table('fee_schedule_plan_terms')->delete();
            $owner->table('fee_schedule_versions')->delete();
        });
        ActsInSchool::purgeFacts($school, [
            'fee_opening_imports', 'files', 'journal_lines', 'journals', 'document_counters', 'notification_deliveries', 'sms_usage_monthly', 'fee_enrolment_plans', 'fee_enrolments', 'fee_plan_instalments', 'enrolment_placements', 'enrolments', 'guardian_students', 'guardians', 'students',
            'classes', 'academic_years', 'fee_heads', 'ledger_account_mappings', 'fiscal_periods', 'fiscal_years', 'ledger_accounts', 'school_settings',
        ]);
    }
}
