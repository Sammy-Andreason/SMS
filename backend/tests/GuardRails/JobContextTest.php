<?php

declare(strict_types=1);

use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\MissingSchoolContext;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Jobs\RecordsSchoolJob;
use Tests\Fixtures\Jobs\TouchesTenantPlatformJob;

// These jobs go through the real database queue and `queue:work`, so dispatch ->
// payload -> worker -> middleware -> handle() all run. (The sync connection would
// also run middleware, but it never serialises the job, so it would not show a
// payload or Context problem.) The test wrapper's transaction is the commit baseline,
// so `afterCommit` jobs are pushed straight away, and the worker reads its own
// uncommitted `jobs` row on the same connection.
beforeEach(function (): void {
    config(['queue.default' => 'database']);
    RecordsSchoolJob::$seen = [];
    TouchesTenantPlatformJob::$count = null;
});

/** Run exactly one queued job, as `queue:work` would, and return the exit code. */
function runWorkerOnce(string $queue = 'default', bool $freshWorker = true): int
{
    // A real worker process starts with no school; dispatching code in these tests had one set.
    if ($freshWorker) {
        app(CurrentSchool::class)->clear();
    }

    return Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true, '--tries' => 1]);
}

it('runs a SchoolJob in the school it was dispatched from', function () {
    [$a, $b] = twoSchools();

    app(CurrentSchool::class)->set($a);
    RecordsSchoolJob::dispatch();
    app(CurrentSchool::class)->clear();

    // The worker is a different moment and a different school may be current.
    app(CurrentSchool::class)->set($b);
    app(CurrentSchool::class)->clear();

    expect(DB::table('jobs')->count())->toBe(1);

    runWorkerOnce();

    expect(RecordsSchoolJob::$seen)->toBe([['current' => $a->id, 'setting' => $a->id]]);
    expect(DB::table('jobs')->count())->toBe(0);
});

it('leaves the worker with no school after the job, even if it throws', function (bool $fail) {
    [$a] = twoSchools();

    app(CurrentSchool::class)->set($a);
    RecordsSchoolJob::dispatch(fail: $fail);

    runWorkerOnce();

    expect(RecordsSchoolJob::$seen)->toHaveCount(1)
        ->and(RecordsSchoolJob::$seen[0]['current'])->toBe($a->id);
    expect(DB::table('failed_jobs')->count())->toBe($fail ? 1 : 0);
    expect(app(CurrentSchool::class)->id())->toBeNull();
    expect(dbSchoolSetting())->toBe('');
})->with(['succeeds' => false, 'throws' => true]);

it('does not carry one job\'s school into the next', function () {
    [$a, $b] = twoSchools();

    app(CurrentSchool::class)->set($a);
    RecordsSchoolJob::dispatch();
    app(CurrentSchool::class)->set($b);
    RecordsSchoolJob::dispatch();

    runWorkerOnce();
    runWorkerOnce();

    expect(collect(RecordsSchoolJob::$seen)->pluck('setting')->sort()->values()->all())
        ->toBe(collect([$a->id, $b->id])->sort()->values()->all());
    expect(dbSchoolSetting())->toBe('');
});

it('throws when a SchoolJob is dispatched with no school set', function () {
    expect(app(CurrentSchool::class)->id())->toBeNull();

    expect(fn () => RecordsSchoolJob::dispatch())->toThrow(MissingSchoolContext::class);
    expect(DB::table('jobs')->count())->toBe(0);
});

it('lets a PlatformJob see no tenant rows', function () {
    $school = School::factory()->create();
    app(CurrentSchool::class)->set($school);
    DB::table('fixture_parents')->insert([
        'id' => (string) Str::uuid7(), 'school_id' => $school->id, 'name' => 'visible to its school',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(DB::table('fixture_parents')->count())->toBe(1);

    // Dispatched from inside a school, and the session still carries it: the middleware must clear it.
    TouchesTenantPlatformJob::dispatch();
    runWorkerOnce(freshWorker: false);

    expect(TouchesTenantPlatformJob::$count)->toBe(0);
    expect(app(CurrentSchool::class)->id())->toBe($school->id); // restored for the caller
    expect(dbSchoolSetting())->toBe($school->id);
});

it('carries Context into the job (verify at build)', function () {
    [$a] = twoSchools();
    app(CurrentSchool::class)->set($a);

    // CurrentSchool::set put school_id into Context; a request adds its request id.
    expect(Context::get('school_id'))->toBe($a->id);
    Context::add('request_id', 'req-123');
    RecordsSchoolJob::dispatch();

    $raw = DB::table('jobs')->value('payload');
    $payload = json_decode(is_string($raw) ? $raw : '', true);
    expect($payload)->toBeArray()->toHaveKey('illuminate:log:context');

    // Simulate a fresh worker process: the framework hydrates this from the payload on JobProcessing.
    Context::flush();
    expect(Context::has('school_id'))->toBeFalse();

    runWorkerOnce();

    // While the job ran, the log context named its school; the request id is still there for the log lines after.
    expect(RecordsSchoolJob::$contextSchool)->toBe($a->id)
        ->and(Context::get('request_id'))->toBe('req-123');
    // The school_id entry mirrors the current school, and after the job the worker has none.
    expect(Context::has('school_id'))->toBeFalse();
});

it('restores the caller\'s school after a SchoolJob runs inline on the sync connection', function (bool $fail) {
    config(['queue.default' => 'sync']);
    [$a, $b] = twoSchools();

    app(CurrentSchool::class)->set($a);
    $job = new RecordsSchoolJob(fail: $fail);
    app(CurrentSchool::class)->set($b);

    try {
        dispatch($job);
    } catch (RuntimeException) {
        // the failing variant rethrows from the sync queue
    }

    expect(RecordsSchoolJob::$seen)->toHaveCount(1)
        ->and(RecordsSchoolJob::$seen[0]['current'])->toBe($a->id);
    expect(app(CurrentSchool::class)->id())->toBe($b->id);
    expect(dbSchoolSetting())->toBe($b->id);
})->with([[false], [true]]);

it('restores the caller\'s school after a PlatformJob runs inline on the sync connection', function () {
    config(['queue.default' => 'sync']);
    [$a] = twoSchools();
    app(CurrentSchool::class)->set($a);

    TouchesTenantPlatformJob::dispatch();

    expect(TouchesTenantPlatformJob::$count)->toBe(0);
    expect(app(CurrentSchool::class)->id())->toBe($a->id);
    expect(dbSchoolSetting())->toBe($a->id);
});

it('leaves no job behind when the dispatching transaction rolls back', function () {
    [$a] = twoSchools();
    app(CurrentSchool::class)->set($a);

    try {
        DB::transaction(function (): never {
            RecordsSchoolJob::dispatch();
            TouchesTenantPlatformJob::dispatch();

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
        // expected
    }

    // afterCommit (set in both base constructors) held the jobs back, and the rollback dropped them.
    expect(DB::table('jobs')->count())->toBe(0);

    DB::transaction(fn () => RecordsSchoolJob::dispatch());
    expect(DB::table('jobs')->count())->toBe(1);
});
