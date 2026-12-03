<?php

declare(strict_types=1);

use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\ForEachSchool;
use App\Platform\Tenancy\Models\School;
use App\Platform\Tenancy\SchoolSwitchInTransaction;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Jobs\RecordsSchoolJob;
use Tests\Fixtures\Jobs\RefusesSchoolJob;
use Tests\Support\Fixtures;

beforeEach(function (): void {
    Fixtures::enableSwitchableModules();
    Queue::fake();
});

function switchedOn(School $school, string $module, bool $on = true): void
{
    inSchool($school, fn () => SchoolModule::factory()->create(['module_key' => $module, 'enabled_at' => $on ? now() : null]));
}

/** @return list<string> the school ids of the queued RecordsSchoolJobs */
function queuedSchools(): array
{
    $ids = Queue::pushed(RecordsSchoolJob::class)->map(fn (mixed $job): string => $job instanceof RecordsSchoolJob ? $job->schoolId : '')->sort()->values()->all();

    return array_values($ids);
}

it('ForEachSchool queues one job per active school with the module on', function (): void {
    [$on, $off] = twoSchools();
    $never = School::factory()->create();
    $inactive = School::factory()->create(['is_active' => false]);
    switchedOn($on, 'anchor');
    switchedOn($off, 'anchor', false);
    switchedOn($inactive, 'anchor');

    expect(ForEachSchool::dispatch(RecordsSchoolJob::class, 'anchor'))->toBe(1)
        ->and(queuedSchools())->toBe([$on->id]);

    // With no module named: every active school.
    $all = [$on->id, $off->id, $never->id];
    sort($all);
    expect(ForEachSchool::dispatch(RecordsSchoolJob::class, arguments: [false]))->toBe(3)
        ->and(array_values(array_unique(queuedSchools())))->toBe($all)
        // No school is left current.
        ->and(app(CurrentSchool::class)->get())->toBeNull()
        ->and(dbSchoolSetting())->toBe('');

    // An always-on module needs no row.
    expect(ForEachSchool::dispatch(RecordsSchoolJob::class, 'people'))->toBe(3);
});

it('queues only where the job\'s own condition holds, asked in each school\'s context', function (): void {
    [$a, $b] = twoSchools();
    $asked = [];

    $queued = ForEachSchool::dispatch(RecordsSchoolJob::class, when: function () use (&$asked, $a): bool {
        $asked[] = app(CurrentSchool::class)->get()?->id;

        return app(CurrentSchool::class)->get()?->id === $a->id;
    });

    $both = [$a->id, $b->id];
    sort($both);
    sort($asked);
    expect($queued)->toBe(1)
        ->and(queuedSchools())->toBe([$a->id])
        ->and($asked)->toBe($both);
});

it('reads no tenant table outside a school context', function (): void {
    [$a, $b] = twoSchools();
    switchedOn($a, 'anchor');
    $outside = [];
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$outside): void {
        if (app(CurrentSchool::class)->get() === null) {
            $outside[] = $query->sql;
        }
    });

    ForEachSchool::dispatch(RecordsSchoolJob::class, 'anchor');

    // Outside a school only the global schools table is read (and the setting cleared); school_modules inside each.
    expect($outside)->not->toBeEmpty();
    foreach ($outside as $sql) {
        expect(preg_match('/from "schools"|set_config/', $sql))->toBe(1, $sql);
    }
});

it('refuses to run inside a transaction', function (): void {
    twoSchools();

    expect(fn () => DB::transaction(fn () => ForEachSchool::dispatch(RecordsSchoolJob::class)))
        ->toThrow(SchoolSwitchInTransaction::class);
    Queue::assertNothingPushed();
});

it('reports a school that fails and carries on with the rest', function (): void {
    $created = School::factory()->count(3)->create()->sortBy('slug')->values()->all();
    [$first, $failing, $last] = $created;
    RefusesSchoolJob::$refuse = $failing->id;
    Exceptions::fake();

    try {
        expect(ForEachSchool::dispatch(RefusesSchoolJob::class))->toBe(2);
    } finally {
        RefusesSchoolJob::$refuse = null;
    }

    $queued = Queue::pushed(RefusesSchoolJob::class)->map(fn (mixed $job): string => $job instanceof RefusesSchoolJob ? $job->schoolId : '')->all();
    expect($queued)->toContain($first->id, $last->id)
        ->and(in_array($failing->id, $queued, true))->toBeFalse()
        ->and(app(CurrentSchool::class)->get())->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Fixture job refused this school on purpose.');
});
