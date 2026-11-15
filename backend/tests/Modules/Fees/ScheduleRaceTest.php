<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\School\Models\AcademicYear;
use App\Platform\Authorization\AccessContext;
use App\Platform\Authorization\PermissionRegistry;
use App\Platform\Authorization\Role;
use App\Platform\Identity\Models\User;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/*
 * The schedule's two races, on two real connections (the second-process pattern): a draft save landing while a
 * publish waits for the draft, and two first drafts of a year at once.
 */

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Runs $race with this connection signed in as an accountant of a new committed school, with a plan head (tuition)
 * and a current 2026 year, and cleans up after.
 *
 * @param  Closure(School, FeeHead, AcademicYear): void  $race
 */
function scheduleRace(Closure $race): void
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
        $head = FeeHead::factory()->create(['code' => 'TUI', 'basis' => FeeBasis::Plan]);
        $year = AcademicYear::factory()->current()->create(['name' => '2026', 'starts_on' => '2026-03-01', 'ends_on' => '2026-12-15']);

        $race($school, $head, $year);
    } finally {
        app()->forgetInstance(AccessContext::class);
        RaceConnection::close(null, fn () => null);
        if ($school instanceof School) {
            purgeRacedSchedule($school);
        }
        $user?->delete();
    }
}

/**
 * Removes what a schedule race committed. A published version's lines and terms are refused to any role
 * (ScheduleTriggers) and the app role holds no DELETE on versions, so the owner removes them with those triggers
 * off, in its own transaction.
 */
function purgeRacedSchedule(School $school): void
{
    ActsInSchool::purgeAudit($school);
    $owner = DB::connection('pgsql_owner');
    $owner->transaction(function () use ($owner, $school): void {
        $owner->select("select set_config('app.school_id', ?, true)", [$school->id]);
        foreach (['fee_schedule_lines', 'fee_schedule_plan_terms'] as $table) {
            $owner->statement("alter table {$table} disable trigger {$table}_published");
            $owner->table($table)->delete();
            $owner->statement("alter table {$table} enable trigger {$table}_published");
        }
        $owner->table('fee_schedule_versions')->delete();
    });
    ActsInSchool::purgeFacts($school, ['fee_heads', 'ledger_accounts', 'academic_years']);
}

it('a draft save landing while a publish waits: the publish goes second and publishes the publisher\'s grid', function (): void {
    scheduleRace(function (School $school, FeeHead $tuition, AcademicYear $year): void {
        $draft = FeeScheduleVersion::factory()->create(['academic_year_id' => $year->id]);
        $line = FeeScheduleLine::factory()->create(['fee_schedule_version_id' => $draft->id, 'fee_head_id' => $tuition->id, 'amount' => Money::ngultrum(14_000)]);

        // The other side saves the draft as SaveScheduleDraft does: the draft FOR UPDATE, then its price, held open.
        $holder = RaceHolder::start('fees_schedule_save_race_holder', <<<'PHP'
            $pdo->prepare('select id from fee_schedule_versions where id = ? for update')->execute([$c['draft']]);
            $pdo->prepare('update fee_schedule_lines set amount = 9900000 where id = ?')->execute([$c['line']]);
            echo 'saving';
            PHP, ['school' => $school->id, 'draft' => $draft->id, 'line' => $line->id]);

        // This side publishes what its screen shows: it waits for the save, then writes its own grid over it and
        // publishes that, in one transaction under the draft's lock (ruling I1).
        $started = microtime(true);
        app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2026-03-01'), [['head_id' => $tuition->id, 'class_id' => null, 'amount' => Money::ngultrum(15_000)]], []);
        $waited = microtime(true) - $started;

        expect($holder->output())->toBe('saving')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($draft->refresh()->status)->toBe(ScheduleStatus::Published)
            ->and(array_map(fn (FeeScheduleLine $row): string => $row->amount->format(), FeeScheduleLine::query()->where('fee_schedule_version_id', $draft->id)->get()->all()))
            ->toBe(['Nu. 15,000.00']);
    });
});

it('two first drafts of a year at once make one draft', function (): void {
    scheduleRace(function (School $school, FeeHead $tuition, AcademicYear $year): void {
        // The other side starts the year's draft as StartScheduleDraft does: the year FOR UPDATE, then the draft.
        $holder = RaceHolder::start('fees_schedule_start_race_holder', <<<'PHP'
            $pdo->prepare('select id from academic_years where id = ? for update')->execute([$c['year']]);
            $pdo->prepare("insert into fee_schedule_versions (id, school_id, academic_year_id, effective_from, status, created_at, updated_at) values (?, ?, ?, '2026-03-01', 'draft', now(), now())")
                ->execute([$c['draft'], $c['school'], $c['year']]);
            echo 'starting';
            PHP, ['school' => $school->id, 'year' => $year->id, 'draft' => $draftId = (string) Str::uuid7()]);

        $started = microtime(true);
        $draft = app(StartScheduleDraft::class)->handle($year);
        $waited = microtime(true) - $started;

        // This side waited at the year, then found the other's draft and returned it: one draft, no index error.
        expect($holder->output())->toBe('starting')
            ->and($waited)->toBeGreaterThan(0.5)
            ->and($draft->id)->toBe($draftId)
            ->and(FeeScheduleVersion::query()->count())->toBe(1);
    });
});
