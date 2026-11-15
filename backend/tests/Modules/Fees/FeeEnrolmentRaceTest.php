<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\EnsureFeeEnrolment;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeEnrolmentPlan;
use App\Modules\Fees\Models\FeePlanInstalment;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Student;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\Support\LedgerChart;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * Ruling C1 on two real connections (the second-process pattern): a start-page correction and the first fee
 * enrolment never cross. Both take the school's fees-start lock (Queries\FeeEnrolmentLocks::feesStart) before the start month is
 * read or asked about, so whichever goes second sees what the first committed.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Runs $race with this connection signed in as an accountant of a new committed school: books switched over on
 * 1 November 2026, fees started from November, the 2026 year's twelve monthly calendar rows, and one enrolment.
 * Cleans up after.
 *
 * @param  Closure(School, Enrolment): void  $race
 */
function feeEnrolmentRace(Closure $race): void
{
    $school = null;
    $user = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        $user = User::factory()->create();
        app(CurrentSchool::class)->set($school);
        Auth::guard('web')->setUser($user);
        app()->instance(AccessContext::class, new AccessContext($user->id, [Role::Accountant], null, [], null, app(PermissionRegistry::class)));
        LedgerChart::switchOverOn('2026-11-01');
        SchoolSetting::query()->create(['key' => 'fees.start_month', 'value' => '2026-11-01']);
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);
        foreach (range(0, 11) as $i) {
            $month = CarbonImmutable::parse('2026-03-01')->addMonths($i);
            FeePlanInstalment::factory()->create(['academic_year_id' => $year->id, 'seq' => $i + 1, 'covers_from' => $month->toDateString()]);
        }
        $enrolment = Enrolment::factory()->create(['academic_year_id' => $year->id, 'class_id' => SchoolClass::factory()->create()->id]);

        $race($school, $enrolment);
    } finally {
        app()->forgetInstance(AccessContext::class);
        RaceConnection::close($school, function (): void {
            FeeEnrolmentPlan::query()->delete();
            FeeEnrolment::query()->delete();
            Enrolment::query()->delete();
            Student::query()->delete();
            FeePlanInstalment::query()->delete();
            AcademicYear::query()->delete();
            SchoolClass::query()->delete();
        });
        $user?->delete();
    }
}

it('a start-month correction in progress: the first fee enrolment waits and bakes the corrected month', function (): void {
    feeEnrolmentRace(function (School $school, Enrolment $enrolment): void {
        // This request has read the start month already (November), as a screen would have.
        expect(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-11-01');

        // The other side corrects the month as SwitchFeesOn does: the fees-start lock, the month saved, held open.
        $holder = RaceHolder::start('fees_start_correction_race_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['fees_start:'.$c['school']]);
            $pdo->prepare("update school_settings set value = '\"2026-12-01\"' where key = 'fees.start_month'")->execute();
            echo 'correcting';
            PHP, ['school' => $school->id]);

        $started = microtime(true);
        $fe = app(EnsureFeeEnrolment::class)->handle($enrolment);
        $waited = microtime(true) - $started;

        // It waited for the correction and read the month afresh under the lock: December, not the November it
        // had remembered.
        expect($holder->output())->toBe('correcting')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($fe->billing_from->toDateString())->toBe('2026-12-01');
    });
});

it('a first fee enrolment in progress: a start-month correction waits and is refused', function (): void {
    feeEnrolmentRace(function (School $school, Enrolment $enrolment): void {
        // The other side makes the first fee enrolment as EnsureFeeEnrolment does: the fees-start lock, then the row.
        $holder = RaceHolder::start('fees_start_enrolment_race_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['fees_start:'.$c['school']]);
            $pdo->prepare("insert into fee_enrolments (id, school_id, enrolment_id, billing_from, billing_to, period_kind, created_at, updated_at) values (?, ?, ?, '2026-11-01', '2027-02-28', 'full_year', now(), now())")
                ->execute([$c['fee_enrolment'], $c['school'], $c['enrolment']]);
            echo 'enrolling';
            PHP, ['school' => $school->id, 'enrolment' => $enrolment->id, 'fee_enrolment' => (string) Str::uuid7()]);

        $started = microtime(true);
        $refusal = refusedWith(fn () => app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-12-01')));
        $waited = microtime(true) - $started;

        // It waited at the lock, then saw the fee enrolment: the month is frozen, and its own save went with it.
        expect($holder->output())->toBe('enrolling')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($refusal)->toBe('start_month|fees.start.frozen');
        app(Settings::class)->forget();
        expect(app(Settings::class)->dateOrNull('fees.start_month')?->toDateString())->toBe('2026-11-01');
    });
});

it('once the month is frozen: a new fee enrolment takes no fees-start lock', function (): void {
    feeEnrolmentRace(function (School $school, Enrolment $enrolment): void {
        // Another student's fee enrolment exists, so the start month is frozen for good.
        $first = Enrolment::factory()->create(['academic_year_id' => $enrolment->academic_year_id, 'class_id' => $enrolment->class_id]);
        app(EnsureFeeEnrolment::class)->handle($first);

        // The other side holds the fees-start lock (as a start page run would, before it is refused).
        $holder = RaceHolder::start('fees_start_frozen_race_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['fees_start:'.$c['school']]);
            echo 'holding';
            PHP, ['school' => $school->id]);

        $started = microtime(true);
        $fe = app(EnsureFeeEnrolment::class)->handle($enrolment);
        $waited = microtime(true) - $started;

        // Made at once, without waiting for it.
        expect($waited)->toBeLessThan(0.5)
            ->and($fe->billing_from->toDateString())->toBe('2026-11-01')
            ->and($holder->output())->toBe('holding');
    });
});

it('once the month is frozen: two first fee enrolments of one enrolment at once make one', function (): void {
    feeEnrolmentRace(function (School $school, Enrolment $enrolment): void {
        $first = Enrolment::factory()->create(['academic_year_id' => $enrolment->academic_year_id, 'class_id' => $enrolment->class_id]);
        app(EnsureFeeEnrolment::class)->handle($first);

        // The other side makes this enrolment's fee enrolment as EnsureFeeEnrolment does once the month is frozen:
        // the enrolment's own creation lock, then the row, held open.
        $holder = RaceHolder::start('fees_enrolment_create_race_holder', <<<'PHP'
            $pdo->prepare('select pg_advisory_xact_lock(hashtext(?))')->execute(['fee_enrolment:'.$c['enrolment']]);
            $pdo->prepare("insert into fee_enrolments (id, school_id, enrolment_id, billing_from, billing_to, period_kind, created_at, updated_at) values (?, ?, ?, '2026-11-01', '2027-02-28', 'full_year', now(), now())")
                ->execute([$c['fee_enrolment'], $c['school'], $c['enrolment']]);
            echo 'enrolling';
            PHP, ['school' => $school->id, 'enrolment' => $enrolment->id, 'fee_enrolment' => $id = (string) Str::uuid7()]);

        $started = microtime(true);
        $fe = app(EnsureFeeEnrolment::class)->handle($enrolment);
        $waited = microtime(true) - $started;

        // It waited, then found the other's row: one fee enrolment, no unique-index error.
        expect($holder->output())->toBe('enrolling')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($fe->id)->toBe($id)
            ->and(FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->count())->toBe(1);
    });
});
