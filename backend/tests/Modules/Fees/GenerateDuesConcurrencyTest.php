<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\Models\FeeCharge;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\FactPurge;
use Tests\Support\LedgerChart;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * Two generation runs for one enrolment at once (design 5.5: the job and the screen), on two real connections (the
 * second-process pattern). Both lock the student's fee enrolments FOR UPDATE before they read what exists, so the
 * second waits for the first and then finds its charge: a month is never charged twice. The exclusion constraint is
 * the backstop.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('two runs at once add nothing twice', function (): void {
    $school = null;
    $user = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Accountant], null, [], null, app(PermissionRegistry::class)));

        // Committed: the books from March 2026, fees from March, tuition at Nu. 14,000 a month for March's monthly
        // instalment, and one enrolment on the monthly plan.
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
        $enrolment = Enrolment::factory()->create(['academic_year_id' => $year->id, 'class_id' => SchoolClass::factory()->create()->id, 'joined_on' => '2026-03-01']);
        $fe = FeeEnrolment::factory()->create(['enrolment_id' => $enrolment->id, 'billing_from' => '2026-03-01', 'billing_to' => '2027-02-28']);
        FeeEnrolmentPlan::factory()->create(['fee_enrolment_id' => $fe->id, 'plan' => FeePlan::Monthly, 'effective_from' => '2026-03-01']);

        // The other run, as GenerateDues does: the fee enrolment FOR UPDATE, then March's charge, held open.
        $holder = RaceHolder::start('fees_generate_race_holder', <<<'PHP'
            $pdo->prepare('select id from fee_enrolments where id = ? for update')->execute([$c['fee_enrolment']]);
            $pdo->prepare("insert into fee_charges (id, school_id, student_id, enrolment_id, fee_head_id, source, basis, covers_from, covers_to, months, fee_plan_instalment_id, unit_amount, amount, issued_on, due_on, description, created_at, updated_at) values (?, ?, ?, ?, ?, 'schedule', 'plan', '2026-03-01', '2026-03-31', 1, ?, 1400000, 1400000, '2026-03-01', '2026-03-10', 'Tuition, March 2026', now(), now())")
                ->execute([$c['charge'], $c['school'], $c['student'], $c['enrolment'], $c['head'], $c['instalment']]);
            echo 'charging';
            PHP, ['school' => $school->id, 'fee_enrolment' => $fe->id, 'charge' => (string) Str::uuid7(), 'student' => $enrolment->student_id, 'enrolment' => $enrolment->id, 'head' => $tuition->id, 'instalment' => $march->id]);

        $started = microtime(true);
        $result = app(GenerateDues::class)->handle($enrolment, CarbonImmutable::parse('2026-03-01'));
        $waited = microtime(true) - $started;

        // It waited for the other run, then found March charged: nothing added, nothing posted.
        expect($holder->output())->toBe('charging')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($result->charges)->toBe(0)
            ->and(FeeCharge::query()->where('enrolment_id', $enrolment->id)->count())->toBe(1)
            ->and(DB::table('journals')->count())->toBe(0);
    } finally {
        app()->forgetInstance(AccessContext::class);
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        RaceConnection::close(null, fn () => null);
        if ($school instanceof School) {
            purgeGenerateRace($school);
        }
        $user?->delete();
    }
});

/**
 * Removes what the race committed. A published version's lines are refused to any role (ScheduleTriggers), so the
 * owner removes them with that trigger off, in its own transaction; the charges and the rest go through the
 * owner's purge of insert-only tables.
 */
function purgeGenerateRace(School $school): void
{
    ActsInSchool::purgeAudit($school);
    $owner = DB::connection('pgsql_owner');
    $owner->transaction(function () use ($owner, $school): void {
        FactPurge::on($owner);
        $owner->select("select set_config('app.school_id', ?, true)", [$school->id]);
        $owner->table('fee_charges')->delete();
        $owner->statement('alter table fee_schedule_lines disable trigger fee_schedule_lines_published');
        $owner->table('fee_schedule_lines')->delete();
        $owner->statement('alter table fee_schedule_lines enable trigger fee_schedule_lines_published');
        $owner->table('fee_schedule_plan_terms')->delete();
        $owner->table('fee_schedule_versions')->delete();
    });
    ActsInSchool::purgeFacts($school, [
        'fee_enrolment_plans', 'fee_enrolments', 'fee_plan_instalments', 'enrolment_placements', 'enrolments', 'students',
        'classes', 'academic_years', 'fee_heads', 'ledger_account_mappings', 'fiscal_periods', 'fiscal_years', 'ledger_accounts', 'school_settings',
    ]);
}
