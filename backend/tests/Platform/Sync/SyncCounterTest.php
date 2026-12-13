<?php

declare(strict_types=1);

use App\Platform\Sync\SyncCounter;
use App\Platform\Sync\SyncCounterRow;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/** SyncCounter::next($stream) in a transaction of its own (a savepoint under the test's). */
function nextSyncValue(string $stream): int
{
    return DB::transaction(fn (): int => app(SyncCounter::class)->next($stream));
}

it('hands out increasing values per school and stream', function (): void {
    [$a, $b] = twoSchools();

    inSchool($a, function (): void {
        expect(nextSyncValue('attendance'))->toBe(1)
            ->and(nextSyncValue('attendance'))->toBe(2)
            ->and(nextSyncValue('other'))->toBe(1)
            ->and(nextSyncValue('attendance'))->toBe(3);
    });

    inSchool($b, function (): void {
        expect(nextSyncValue('attendance'))->toBe(1)
            // One row per school and stream; another school's are not seen.
            ->and(SyncCounterRow::query()->count())->toBe(1);
    });

    inSchool($a, fn () => expect(SyncCounterRow::query()->orderBy('stream')->pluck('value', 'stream')->all())->toBe(['attendance' => 3, 'other' => 1]));
});

it('locks a stream without stepping it, and answers its value', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        DB::transaction(function (): void {
            $counter = app(SyncCounter::class);
            expect($counter->lock('attendance'))->toBe(0)
                ->and($counter->next('attendance'))->toBe(1)
                ->and($counter->lock('attendance'))->toBe(1)
                ->and($counter->lock('attendance'))->toBe(1)
                ->and($counter->next('attendance'))->toBe(2);
        });
        expect(fn () => app(SyncCounter::class)->lock('attendance'))->toThrow(LogicException::class, 'SyncCounter::lock()')
            ->and(fn () => DB::transaction(fn () => app(SyncCounter::class)->lock('')))->toThrow(LogicException::class, 'needs a stream');
    });
});

it('refuses to run outside a transaction', function (): void {
    [$a] = twoSchools();

    inSchool($a, function (): void {
        expect(fn () => app(SyncCounter::class)->next('attendance'))->toThrow(LogicException::class, 'SyncCounter::next()');
        expect(SyncCounterRow::query()->count())->toBe(0);
    });
});

/*
 * Two writers on two real connections, outside the test's wrapping transaction (ARCH 6.3: values become visible in
 * commit order). The other process has taken a value and not committed; this side's next() must wait for that commit,
 * then take the value after it. Both when the counter row is the holder's own uncommitted insert, and when it was
 * there before.
 */
it('serialises two writers: the second waits for the first to commit', function (bool $existing): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        app(CurrentSchool::class)->set($school);
        if ($existing) {
            expect(nextSyncValue('attendance'))->toBe(1);
        }

        $holder = RaceHolder::start('sync_counter_race_holder', <<<'PHP'
            $pdo->prepare($c['insert'])->execute([$c['id'], $c['school'], 'attendance']);
            $lock = $pdo->prepare($c['lock']);
            $lock->execute([$c['school'], 'attendance']);
            $value = (int) $lock->fetchColumn() + 1;
            $pdo->prepare($c['step'])->execute([$value, $c['school'], 'attendance']);
            echo $value;
            PHP, ['id' => (string) Str::uuid7(), 'school' => $school->id, 'insert' => SyncCounter::INSERT, 'lock' => SyncCounter::LOCK, 'step' => SyncCounter::STEP]);

        $started = microtime(true);
        $mine = nextSyncValue('attendance');
        $waited = microtime(true) - $started;
        $theirs = (int) $holder->output();

        expect($waited)->toBeGreaterThan(0.3)
            ->and($theirs)->toBe($existing ? 2 : 1)
            ->and($mine)->toBe($theirs + 1)
            ->and(SyncCounterRow::query()->count())->toBe(1);
    } finally {
        $holder?->close();
        RaceConnection::close($school, function (): void {
            SyncCounterRow::query()->get()->each(fn (SyncCounterRow $row) => $row->delete());
        });
    }
})->with([
    'the counter row is the first writer\'s own insert' => [false],
    'the counter row was there before' => [true],
]);
