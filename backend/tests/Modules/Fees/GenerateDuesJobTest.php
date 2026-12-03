<?php

declare(strict_types=1);

use App\Modules\Fees\Actions\AssignFeeHead;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\Actions\SwitchFeesOn;
use App\Modules\Fees\Jobs\GenerateDuesJob;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Support\FeesStartState;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Models\AccountMapping;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\People\EnrolmentStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Audit\AuditVia;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\ScrubbedFailure;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Settings\Models\SchoolSetting;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Jobs\Queues;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ActsInSchool;
use Tests\Support\FeeDues;
use Tests\Support\FeeEnrolments;
use Tests\Support\Money\ChecksBooksAfterEach;

beforeEach(function (): void {
    Carbon::setTestNow('2026-11-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
    ActsInSchool::none();
});

/** @return list<array<string, mixed>|null> the school's `fees.dues.generated` events' counts, oldest first */
function duesEvents(string $action = GenerateDuesJob::AUDIT): array
{
    return array_values(AuditEvent::query()->where('action', $action)->orderBy('id')->get()->map(fn (AuditEvent $event): ?array => $event->after)->all());
}

it('runs from 02:00 school time, once a day, for every enrolment not void, and audits one event with counts', function (): void {
    ['section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    $void = FeeEnrolments::enrol($section, 'Dawa');
    $void->forceFill(['status' => EnrolmentStatus::Void])->save();

    // 01:00 in Thimphu (19:00 UTC): not due, nothing queued or run.
    Carbon::setTestNow('2026-03-04 19:00:00');
    expect(GenerateDuesJob::isDue())->toBeFalse();
    GenerateDuesJob::dispatchSync();
    expect(FeeCharge::query()->count())->toBe(0)->and(duesEvents())->toBe([]);

    // 02:00 in Thimphu, 5 March: March's charge for each enrolment not void, as of the school's today.
    Carbon::setTestNow('2026-03-04 20:00:00');
    expect(GenerateDuesJob::isDue())->toBeTrue();
    GenerateDuesJob::dispatchSync();

    expect(FeeDues::rows($pema))->toBe([['TUI', '2026-03-01..2026-03-31', 1, 'Nu. 14,000.00', '2026-03-05', '2026-03-15']])
        ->and(FeeDues::rows($karma))->toHaveCount(1)
        ->and(FeeDues::rows($void))->toBe([])
        ->and(duesEvents())->toEqual([[
            'enrolments' => 2, 'run' => 2, 'charges' => 2, 'total' => 2_800_000, 'conceded' => 0, 'students' => 2, 'no_open_month' => 0, 'refused' => [], 'failed' => 0, 'as_of' => '2026-03-05',
        ]]);

    // Done for the day: at 03:00 it is not due again, and a run that was queued anyway returns at once.
    Carbon::setTestNow('2026-03-04 21:00:00');
    expect(GenerateDuesJob::isDue())->toBeFalse();
    GenerateDuesJob::dispatchSync();
    expect(duesEvents())->toHaveCount(1);

    // The next night adds nothing, and says so: both read, none run.
    Carbon::setTestNow('2026-03-05 20:00:00');
    GenerateDuesJob::dispatchSync();
    expect(FeeCharge::query()->count())->toBe(2)
        ->and(duesEvents()[1]['charges'] ?? null)->toBe(0)
        ->and(duesEvents()[1]['run'] ?? null)->toBe(0)
        ->and(duesEvents()[1]['enrolments'] ?? null)->toBe(2);
});

it('makes no fee enrolment for a year with nothing published, so the start month stays correctable (ruling R-b)', function (): void {
    ['section' => $section, 'year' => $year] = FeeDues::school(publish: false);
    FeeEnrolments::enrol($section, 'Pema');
    FeeEnrolments::enrol($section, 'Karma');

    Carbon::setTestNow('2026-03-04 20:00:00');
    GenerateDuesJob::dispatchSync();
    expect(FeeEnrolment::query()->count())->toBe(0)
        ->and(duesEvents()[0]['enrolments'] ?? null)->toBe(0);

    // Still before the first fee enrolment: the start page may move the month.
    Carbon::setTestNow('2026-11-15 10:00:00');
    app(SwitchFeesOn::class)->handle(CarbonImmutable::parse('2026-04-01'));
    app(Settings::class)->forget();
    expect(app(Settings::class)->dateOrNull(FeesStartState::START_MONTH)?->toDateString())->toBe('2026-04-01');

    // Once a schedule is published, the next night makes them, and charges from April.
    FeeDues::publish($year);
    Carbon::setTestNow('2026-04-04 20:00:00');
    GenerateDuesJob::dispatchSync();
    expect(FeeEnrolment::query()->count())->toBe(2)
        ->and(FeeCharge::query()->count())->toBe(2);
});

it('counts the enrolments whose day is in no open month, and those the books refuse', function (): void {
    ChecksBooksAfterEach::leaveUnchecked('the receivable mapping is removed on purpose');
    ['section' => $section] = FeeDues::school();
    FeeEnrolments::enrol($section, 'Pema');
    FeeEnrolments::enrol($section, 'Karma');

    // 5 March, with March closed: nothing is dated in it, and both are counted.
    app(ClosePeriod::class)->handle(FiscalPeriod::query()->where('starts_on', '2026-03-01')->sole());
    Carbon::setTestNow('2026-03-04 20:00:00');
    GenerateDuesJob::dispatchSync();
    expect(FeeCharge::query()->count())->toBe(0)
        ->and(duesEvents()[0])->toMatchArray(['run' => 2, 'charges' => 0, 'no_open_month' => 2, 'refused' => []]);

    // 5 April, with Fees receivable not mapped: each refused by the books, by its message, and the run goes on.
    AccountMapping::query()->where('mapping_key', 'fees.receivable')->delete();
    Carbon::setTestNow('2026-04-04 20:00:00');
    GenerateDuesJob::dispatchSync();
    expect(FeeCharge::query()->count())->toBe(0)
        ->and(duesEvents()[1])->toMatchArray(['run' => 2, 'charges' => 0, 'no_open_month' => 0, 'refused' => ['ledger.mapping_missing' => 2]]);
});

it('reports and counts an enrolment an unexpected error stops, and charges the others (N1)', function (): void {
    Exceptions::fake();
    ['section' => $section] = FeeDues::school(prices: ['HOS' => 9_000]);
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    // Hostel's income account is one the lines trigger refuses (a group account): Pema's post fails as a raw
    // database error, whoever runs it (the assignment's own after-commit run is refused and reported too).
    FeeDues::head('HOS')->forceFill(['income_account_id' => LedgerAccount::query()->where('is_postable', false)->firstOrFail()->id])->save();
    app(AssignFeeHead::class)->handle($pema, FeeDues::head('HOS'), CarbonImmutable::parse('2026-03-01'));

    Carbon::setTestNow('2026-03-04 20:00:00');
    GenerateDuesJob::dispatchSync();

    // Karma is charged; Pema has nothing, is counted, and the error reported; the day's run succeeded.
    expect(FeeDues::rows($karma))->toHaveCount(1)
        ->and(FeeDues::rows($pema))->toBe([])
        ->and(duesEvents()[0] ?? [])->toMatchArray(['run' => 2, 'charges' => 1, 'failed' => 1])
        ->and(duesEvents(GenerateDuesJob::FAILED))->toBe([])
        ->and(GenerateDuesJob::isDue())->toBeFalse();
    // Reported scrubbed (phase C review M10): the class, SQLSTATE and the enrolment, never the query's bindings.
    Exceptions::assertReported(fn (ScrubbedFailure $e): bool => str_contains($e->getMessage(), "Dues for enrolment [{$pema->id}] failed: ".QueryException::class.' (SQLSTATE '));
    Exceptions::assertNotReported(QueryException::class);
});

it('audits an error outside the per-enrolment loop, throws it, and runs again the same day', function (): void {
    ['section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    // A rounding no code knows breaks the run's shared reads (DuesContext), before any enrolment is run.
    SchoolSetting::query()->updateOrCreate(['key' => 'fees.rounding'], ['value' => 'bogus']);
    app(Settings::class)->forget();

    Carbon::setTestNow('2026-03-04 20:00:00');
    expect(fn () => GenerateDuesJob::dispatchSync())->toThrow(ValueError::class);
    expect(FeeDues::rows($pema))->toBe([])
        ->and(duesEvents(GenerateDuesJob::FAILED))->toEqual([[
            'enrolments' => 1, 'run' => 0, 'charges' => 0, 'total' => 0, 'conceded' => 0, 'students' => 0, 'no_open_month' => 0, 'refused' => [], 'failed' => 0, 'as_of' => '2026-03-05', 'error' => ValueError::class,
        ]])
        ->and(duesEvents())->toBe([])
        ->and(GenerateDuesJob::$progress)->toBeNull()
        // Not done for the day: the next hour's run is due, and once the setting is put right it charges.
        ->and(GenerateDuesJob::isDue())->toBeTrue();

    SchoolSetting::query()->where('key', 'fees.rounding')->delete();
    app(Settings::class)->forget();
    Carbon::setTestNow('2026-03-04 21:00:00');
    GenerateDuesJob::dispatchSync();

    expect(FeeDues::rows($pema))->toHaveCount(1)
        ->and(duesEvents()[0] ?? [])->toMatchArray(['charges' => 1, 'failed' => 0])
        ->and(GenerateDuesJob::isDue())->toBeFalse();
});

it('counts an enrolment whose year has a schedule but no fee calendar yet (N4)', function (): void {
    ['section' => $section] = FeeDues::school();
    FeeEnrolments::enrol($section, 'Pema');
    // The next year: a schedule published (its first draft copies this year's prices), no calendar yet.
    $next = AcademicYear::factory()->create(['name' => '2027', 'starts_on' => '2027-03-01', 'ends_on' => '2027-12-15']);
    $draft = app(StartScheduleDraft::class)->handle($next)->load(['lines', 'terms']);
    $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['amount']], $draft->priceLines());
    app(PublishSchedule::class)->handle($draft, CarbonImmutable::parse('2027-03-01'), $lines, $draft->rates());
    FeeEnrolments::enrol(sectionIn($next, SchoolClass::query()->where('name', 'V')->sole(), 'A'), 'Karma', '2027-03-01');

    Carbon::setTestNow('2027-03-04 20:00:00');
    GenerateDuesJob::dispatchSync();

    expect(duesEvents()[0] ?? [])->toMatchArray(['refused' => ['fees.calendar.missing' => 1]]);
});

it('audits a timeout with the counts the run had reached (N5)', function (): void {
    ['school' => $school] = FeeDues::school();
    GenerateDuesJob::$progress = ['enrolments' => 120, 'run' => 7, 'charges' => 9, 'total' => 12_600_000, 'students' => 7, 'no_open_month' => 0, 'refused' => [], 'failed' => 0, 'as_of' => '2026-03-05'];
    $job = new GenerateDuesJob;
    ActsInSchool::none();

    $job->failed(new TimeoutExceededException('timed out'));

    $events = inSchool($school, fn () => AuditEvent::query()->where('action', GenerateDuesJob::FAILED)->get());
    expect($events)->toHaveCount(1)
        ->and($events[0]?->after)->toMatchArray(['run' => 7, 'charges' => 9, 'as_of' => '2026-03-05', 'error' => TimeoutExceededException::class]);
});

it('runs from a worker with nobody signed in, and stops sixty days after a billing period ends', function (): void {
    ['school' => $school, 'section' => $section] = FeeDues::school();
    $pema = FeeEnrolments::enrol($section, 'Pema');
    $karma = FeeEnrolments::enrol($section, 'Karma');
    FeeEnrolments::ensure($karma);
    config(['queue.default' => 'database']);
    $work = function (string $utc) use ($school): void {
        Carbon::setTestNow($utc);
        inSchool($school, fn () => GenerateDuesJob::dispatch());
        Auth::guard('web')->forgetUser();
        app()->forgetInstance(AccessContext::class);
        app(CurrentSchool::class)->clear();
        expect(Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'default', '--once' => true, '--tries' => 1]))->toBe(0);
    };

    // 1 May 2027 in Thimphu: the billing period ended on 28 February, sixty days before 29 April. Karma's fee
    // enrolment, and Pema's year (no fee enrolment yet: its calendar ends then too), are past it: nothing is run.
    $work('2027-04-30 20:00:00');
    expect(inSchool($school, fn (): int => FeeCharge::query()->count()))->toBe(0);

    // 29 April: still within sixty days, so both are generated, the whole year at once, by a job with no user.
    $work('2027-04-28 20:00:00');
    $events = inSchool($school, fn () => AuditEvent::query()->where('action', GenerateDuesJob::AUDIT)->orderBy('id')->get());
    expect(inSchool($school, fn (): int => FeeCharge::query()->where('enrolment_id', $pema->id)->count()))->toBe(12)
        ->and(inSchool($school, fn (): int => FeeCharge::query()->where('enrolment_id', $karma->id)->count()))->toBe(12)
        ->and($events->map(fn (AuditEvent $event): array => [$event->after['enrolments'] ?? null, $event->actor_user_id, $event->via])->all())
        ->toEqualCanonicalizing([[0, null, AuditVia::Job], [2, null, AuditVia::Job]]);
});

it('gives up within its queue\'s retry window and once only, so a long night is never run twice at once', function (): void {
    [$school] = twoSchools();
    $job = inSchool($school, fn () => new GenerateDuesJob);

    expect($job->tries)->toBe(1)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->timeout)->toBeLessThan(config()->integer('queue.connections.database.retry_after'))
        ->and($job->queue ?? Queues::DEFAULT)->toBe(Queues::DEFAULT);
});

it('schedules GenerateDuesJob every hour, queued only for schools with fees on where it is due', function (): void {
    [$on, $off] = twoSchools();
    inSchool($on, fn () => SchoolModule::factory()->create(['module_key' => 'fees', 'enabled_at' => now()]));
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === GenerateDuesJob::SCHEDULE);
    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('0 * * * *');

    // 01:00 in Thimphu: none; 02:00: the school with fees on.
    Carbon::setTestNow('2026-03-04 19:00:00');
    $event?->run(app());
    expect(Queue::pushed(GenerateDuesJob::class))->toHaveCount(0);

    Carbon::setTestNow('2026-03-04 20:00:00');
    $event?->run(app());
    $schools = Queue::pushed(GenerateDuesJob::class)->map(fn (mixed $job): string => $job instanceof GenerateDuesJob ? $job->schoolId : '')->all();
    expect($schools)->toBe([$on->id]);
});
