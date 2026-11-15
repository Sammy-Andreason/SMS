<?php

declare(strict_types=1);

use App\Modules\Ledger\Actions\CreateFiscalYear;
use App\Modules\Ledger\Actions\FiscalYearAlreadyMade;
use App\Modules\Ledger\Jobs\EnsureNextFiscalYear;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\FiscalYear;
use App\Modules\Ledger\PeriodStatus;
use App\Platform\Audit\Models\AuditEvent;
use App\Platform\Http\FieldError;
use App\Platform\Settings\Models\SchoolModule;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

afterEach(function (): void {
    Carbon::setTestNow();
});

/** Runs EnsureNextFiscalYear in the current school, as its worker would. */
function ensureNextFiscalYear(): void
{
    app()->call([new EnsureNextFiscalYear, 'handle']);
}

/** @return list<array{string, string, string}> the current school's years as [name, starts_on, ends_on] */
function fiscalYears(): array
{
    return array_values(FiscalYear::query()->orderBy('starts_on')->get()
        ->map(fn (FiscalYear $year): array => [$year->name, $year->starts_on->toDateString(), $year->ends_on->toDateString()])
        ->all());
}

it('creates twelve monthly periods', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        $year = app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));

        expect([$year->name, $year->starts_on->toDateString(), $year->ends_on->toDateString()])->toBe(['2027', '2027-01-01', '2027-12-31']);

        $periods = FiscalPeriod::query()->where('fiscal_year_id', $year->id)->orderBy('starts_on')->get();
        expect($periods)->toHaveCount(12)
            ->and($periods->map(fn (FiscalPeriod $p): string => $p->starts_on->toDateString().'..'.$p->ends_on->toDateString())->first())->toBe('2027-01-01..2027-01-31')
            ->and($periods->map(fn (FiscalPeriod $p): string => $p->starts_on->toDateString().'..'.$p->ends_on->toDateString())->get(1))->toBe('2027-02-01..2027-02-28')
            ->and($periods->last()?->ends_on->toDateString())->toBe('2027-12-31')
            ->and($periods->every(fn (FiscalPeriod $p): bool => $p->status === PeriodStatus::Open && $p->closed_at === null && $p->closed_by_user_id === null))->toBeTrue();

        // Each month begins the day after the one before ends: no gap, no overlap.
        $list = array_values($periods->all());
        for ($i = 1; $i < count($list); $i++) {
            expect($list[$i]->starts_on->toDateString())->toBe($list[$i - 1]->ends_on->addDay()->toDateString());
        }

        // The year and each period are audited as created.
        expect(AuditEvent::query()->where('action', 'ledger.fiscal_year.created')->count())->toBe(1)
            ->and(AuditEvent::query()->where('action', 'ledger.period.created')->count())->toBe(12);

        // The next year follows on from the last; a gap is refused.
        expect(app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2028-01-01'))->name)->toBe('2028')
            ->and(refusedWith(fn () => app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2029-02-01'))))->toBe('starts_on|ledger.fiscal_year.not_next');
    });

    // A year that crosses calendar years is named for both (D35 lets setup choose the month).
    $b = School::factory()->create();
    inSchool($b, function (): void {
        $year = app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2026-07-01'));

        expect([$year->name, $year->starts_on->toDateString(), $year->ends_on->toDateString()])->toBe(['2026-27', '2026-07-01', '2027-06-30'])
            ->and(FiscalPeriod::query()->where('fiscal_year_id', $year->id)->max('ends_on'))->toBe('2027-06-30');
    });

    // Each school has its own years.
    expect(inSchool($a, fn (): int => FiscalYear::query()->count()))->toBe(2);
});

it('keeps a year\'s name, which numbers its journals', function (): void {
    ActsInSchool::as(School::factory()->create());
    $year = app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));

    // The journal counter's scope: a renamed year would restart its numbers at 1 (M3).
    expectViolation(fn () => $year->forceFill(['name' => '2027-renamed'])->save(), 'fiscal_years_immutable');
    expectViolation(fn () => $year->fresh()?->forceFill(['ends_on' => '2027-12-30'])->save(), 'fiscal_years_immutable');
});

it('years cannot overlap', function (): void {
    [$a, $b] = twoSchools();

    inSchool($a, function (): void {
        $year = app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));

        // The Action refuses a start inside or before the last year: that year is made already (what the job takes
        // as done). A start after a gap is refused too, but as a plain mistake.
        foreach (['2027-07-01', '2026-01-01', '2027-01-01'] as $start) {
            expect(refusedWith(fn () => app(CreateFiscalYear::class)->handle(CarbonImmutable::parse($start))))->toBe('starts_on|ledger.fiscal_year.not_next', $start)
                ->and(fn () => app(CreateFiscalYear::class)->handle(CarbonImmutable::parse($start)))->toThrow(FiscalYearAlreadyMade::class);
        }
        try {
            app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2029-01-01'));
        } catch (FieldError $gap) {
            expect($gap)->not->toBeInstanceOf(FiscalYearAlreadyMade::class)
                ->and($gap->messageKey)->toBe('ledger.fiscal_year.not_next');
        }
        expect($gap ?? null)->not->toBeNull();

        // The database refuses an overlapping year or month however it is written.
        expectViolation(fn () => FiscalYear::factory()->create(['name' => '2027-28', 'starts_on' => '2027-07-01', 'ends_on' => '2028-06-30']), 'fiscal_years_no_overlap');
        expectViolation(fn () => FiscalPeriod::factory()->create(['fiscal_year_id' => $year->id, 'starts_on' => '2027-03-01', 'ends_on' => '2027-03-31']), 'fiscal_periods_no_overlap');

        // A period's year and dates never move once written.
        $march = FiscalPeriod::query()->where('starts_on', '2027-03-01')->firstOrFail();
        expectViolation(fn () => $march->forceFill(['ends_on' => '2027-03-30'])->save(), 'fiscal_periods_immutable');
        expectViolation(fn () => $year->forceFill(['ends_on' => '2027-11-30'])->save(), 'fiscal_years_immutable');
    });

    // Another school may have the same year.
    expect(inSchool($b, fn (): string => app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'))->name))->toBe('2027');
});

it('a year is twelve months and a month starts on the first, however it is written', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        expectViolation(fn () => FiscalYear::factory()->create(['starts_on' => '3500-01-01', 'ends_on' => '3500-11-30']), 'fiscal_years_twelve_months');
        expectViolation(fn () => FiscalYear::factory()->create(['starts_on' => '3501-01-01', 'ends_on' => '3502-01-31']), 'fiscal_years_twelve_months');

        $year = FiscalYear::factory()->create();
        expectViolation(fn () => FiscalPeriod::factory()->forYear($year)->create(['starts_on' => $year->starts_on->addDays(3)->toDateString()]), 'fiscal_periods_starts_on_first_of_month');
        expect(FiscalPeriod::factory()->forYear($year, month: 2)->create()->starts_on->toDateString())->toBe($year->starts_on->addMonths(2)->toDateString());
    });
});

it('refuses a start that is not the first of a month', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        expect(refusedWith(fn () => app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-15'))))->toBe('starts_on|ledger.fiscal_year.not_first_of_month')
            ->and(FiscalYear::query()->count())->toBe(0)
            ->and(FiscalPeriod::query()->count())->toBe(0);
    });
});

it('creates next year sixty days ahead, once', function (): void {
    [$a, $none] = twoSchools();

    inSchool($a, fn () => app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01')));

    // 2027 ends on 31 December; sixty days before is 1 November (in the school's own time zone).
    Carbon::setTestNow(CarbonImmutable::parse('2027-10-31 23:30', 'Asia/Thimphu'));
    inSchool($a, fn () => ensureNextFiscalYear());
    expect(inSchool($a, fn (): array => fiscalYears()))->toBe([['2027', '2027-01-01', '2027-12-31']]);

    Carbon::setTestNow(CarbonImmutable::parse('2027-11-01 00:30', 'Asia/Thimphu'));
    inSchool($a, function (): void {
        ensureNextFiscalYear();
        ensureNextFiscalYear();
    });

    inSchool($a, function (): void {
        expect(fiscalYears())->toBe([['2027', '2027-01-01', '2027-12-31'], ['2028', '2028-01-01', '2028-12-31']])
            ->and(FiscalPeriod::query()->count())->toBe(24)
            // A job has nobody signed in: the year is audited with no actor.
            ->and(AuditEvent::query()->where('action', 'ledger.fiscal_year.created')->orderByDesc('occurred_at')->firstOrFail()->actor_user_id)->toBeNull();
    });

    // A school whose books are not set up yet has no year to follow on from: nothing is made.
    inSchool($none, fn () => ensureNextFiscalYear());
    expect(inSchool($none, fn (): int => FiscalYear::query()->count()))->toBe(0);

    // A school whose job did not run for a while catches up to sixty days ahead.
    Carbon::setTestNow(CarbonImmutable::parse('2029-11-15 12:00', 'Asia/Thimphu'));
    inSchool($a, fn () => ensureNextFiscalYear());
    expect(inSchool($a, fn (): array => array_column(fiscalYears(), 0)))->toBe(['2027', '2028', '2029', '2030']);
});

it('schedules EnsureNextFiscalYear daily for each school with the ledger on', function (): void {
    [$on, $off] = twoSchools();
    inSchool($on, fn () => SchoolModule::factory()->create(['module_key' => 'ledger', 'enabled_at' => now()]));
    Queue::fake();

    $event = collect(app(Schedule::class)->events())->first(fn (Event $event): bool => $event->description === EnsureNextFiscalYear::SCHEDULE);

    expect($event)->toBeInstanceOf(CallbackEvent::class)
        ->and($event?->expression)->toBe('0 0 * * *');

    $event?->run(app());

    $schools = Queue::pushed(EnsureNextFiscalYear::class)->map(fn (mixed $job): string => $job instanceof EnsureNextFiscalYear ? $job->schoolId : '')->all();
    expect($schools)->toBe([$on->id]);
});

/*
 * Two connections, as the job and the Books setup screen at once. The other process has written the school's first
 * year and holds its transaction open. This connection sees no year yet, so it gets as far as its own insert, waits
 * on the no-overlap constraint, and is refused: one year, never two.
 */
it('two creates at once give one year and refuse the second', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        app(CurrentSchool::class)->set($school);

        $holder = RaceHolder::start('ledger_year_race_holder', <<<'PHP'
            $pdo->prepare("insert into fiscal_years (id, school_id, name, starts_on, ends_on, created_at, updated_at) values (?, ?, '2027', '2027-01-01', '2027-12-31', now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'created';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);

        $refusal = refusedWith(fn () => app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01')));

        expect($holder->output())->toBe('created')
            ->and($refusal)->toBe('starts_on|ledger.fiscal_year.overlaps')
            ->and(FiscalYear::query()->count())->toBe(1)
            ->and(FiscalPeriod::query()->count())->toBe(0);
    } finally {
        $holder?->close();
        RaceConnection::close($school, fn () => FiscalYear::query()->get()->each(fn (FiscalYear $year) => $year->delete()));
    }
});

/*
 * The job against another run at the same moment. This school's 2027 is committed. The other process has written
 * 2028 and holds its transaction open. The job, at the sixty-day mark, sees 2027 as the latest, waits at the
 * no-overlap constraint, and returns quietly once the other commits: one 2028, and no failed job.
 */
it('a job that meets another run making the same year returns quietly', function (): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        app(CurrentSchool::class)->set($school);
        app(CreateFiscalYear::class)->handle(CarbonImmutable::parse('2027-01-01'));

        $holder = RaceHolder::start('ledger_next_year_race_holder', <<<'PHP'
            $pdo->prepare("insert into fiscal_years (id, school_id, name, starts_on, ends_on, created_at, updated_at) values (?, ?, '2028', '2028-01-01', '2028-12-31', now(), now())")
                ->execute([$c['id'], $c['school']]);
            echo 'created';
            PHP, ['school' => $school->id, 'id' => (string) Str::uuid7()]);

        Carbon::setTestNow(CarbonImmutable::parse('2027-11-01 09:00', 'Asia/Thimphu'));
        ensureNextFiscalYear();

        expect($holder->output())->toBe('created')
            ->and(array_column(fiscalYears(), 0))->toBe(['2027', '2028'])
            // Only the first year's months: the holder wrote 2028 alone, and the job's own 2028 rolled back.
            ->and(FiscalPeriod::query()->count())->toBe(12);
    } finally {
        $holder?->close();
        RaceConnection::close($school, function (): void {
            FiscalPeriod::query()->get()->each(fn (FiscalPeriod $period) => $period->delete());
            FiscalYear::query()->get()->each(fn (FiscalYear $year) => $year->delete());
        });
    }
});
