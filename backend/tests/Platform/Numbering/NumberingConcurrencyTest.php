<?php

declare(strict_types=1);

use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RaceConnection;
use Tests\Support\RaceHolder;

/** Another request's next() on fees.receipt/2027: Numbering's own statement, in a second process. */
function startNumberHolder(School $school): RaceHolder
{
    return RaceHolder::start('numbering_race_holder', <<<'PHP'
        $next = $pdo->prepare($c['sql']);
        $next->execute([$c['id'], $c['school'], 'fees.receipt', '2027']);
        echo $next->fetchColumn();
        PHP, ['school' => $school->id, 'id' => (string) Str::uuid7(), 'sql' => Numbering::NEXT]);
}

/**
 * next() on this connection, timed: [number, seconds it took].
 *
 * @return array{int, float}
 */
function timedNext(): array
{
    $started = microtime(true);
    $number = DB::transaction(fn (): int => app(Numbering::class)->next('fees.receipt', '2027'));

    return [$number, microtime(true) - $started];
}

/*
 * Two connections, as two requests, outside the test's wrapping transaction. The other process takes a number and holds
 * its transaction open; this connection's next() waits for that commit, then takes the number after it.
 */
it('two concurrent callers get consecutive numbers', function (bool $counterExists): void {
    $school = null;
    $holder = null;

    try {
        RaceConnection::open();
        $school = School::factory()->create();
        app(CurrentSchool::class)->set($school);
        // Steady state: the counter is committed before the race. Otherwise both callers race to create it.
        $first = $counterExists ? DB::transaction(fn (): int => app(Numbering::class)->next('fees.receipt', '2027')) : 0;

        $holder = startNumberHolder($school);
        [$mine, $waited] = timedNext();

        expect($holder->output())->toBe((string) ($first + 1))
            ->and($mine)->toBe($first + 2)
            ->and($waited)->toBeGreaterThan(0.3) // it waited for the holder's commit
            ->and(DB::transaction(fn (): int => app(Numbering::class)->next('fees.receipt', '2027')))->toBe($first + 3)
            ->and(DB::table('document_counters')->count())->toBe(1);
    } finally {
        $holder?->close();
        // The app role may not delete a counter; the table's owner may.
        RaceConnection::close($school, fn () => DB::connection('pgsql_owner')->transaction(function () use ($school): void {
            $owner = DB::connection('pgsql_owner');
            $owner->select("select set_config('app.school_id', ?, true)", [$school?->id]);
            $owner->table('document_counters')->delete();
        }));
    }
})->with([
    'the first use of a counter' => [false],
    'a counter already in use' => [true],
]);
