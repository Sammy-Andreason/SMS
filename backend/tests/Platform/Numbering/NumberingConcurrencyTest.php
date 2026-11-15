<?php

declare(strict_types=1);

use App\Platform\Database\Transactions;
use App\Platform\Numbering\Numbering;
use App\Platform\Tenancy\CurrentSchool;
use App\Platform\Tenancy\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ActsInSchool;

/*
 * Two connections, as two requests, outside the test's wrapping transaction. Another process takes the first number of
 * a counter that does not exist yet, with Numbering's own statements, and holds its transaction open. This connection's
 * next() waits for that commit, then takes the number after it: 1 and 2, no duplicate, no gap.
 */
it('two concurrent callers get consecutive numbers', function (): void {
    $original = DB::getDefaultConnection();
    $config = config("database.connections.{$original}");
    config(['database.connections.race_a' => $config]);
    $current = app(CurrentSchool::class);
    $school = null;
    $holder = null;
    $pipes = [];

    try {
        DB::setDefaultConnection('race_a');
        // race_a has no wrapping transaction, so its baseline is 0.
        Transactions::useTestBaseline(0);
        $school = School::factory()->create();

        // Numbering's statements are private; the holder runs the very same SQL.
        $statement = function (string $name): string {
            $sql = (new ReflectionClassConstant(Numbering::class, $name))->getValue();

            return is_string($sql) ? $sql : throw new LogicException("Numbering::{$name} is not SQL.");
        };
        $script = <<<'PHP'
            $c = json_decode((string) getenv('RACE'), true);
            $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'] ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->prepare("select set_config('app.school_id', ?, false)")->execute([$c['school']]);
            $pdo->beginTransaction();
            // Numbering::next()'s own statements, so this stands for another request's next().
            $pdo->prepare($c['insert'])->execute([$c['id'], $c['school'], 'fees.receipt', '2027']);
            $take = $pdo->prepare($c['take']);
            $take->execute([$c['school'], 'fees.receipt', '2027']);
            $number = $take->fetchColumn();
            $pdo->query("set application_name = 'numbering_race_holder'");
            $pdo->query('select pg_sleep(1)');
            $pdo->commit();
            echo $number;
            PHP;
        $db = is_array($config) ? $config : [];
        $env = ['RACE' => (string) json_encode([
            'host' => $db['host'] ?? '127.0.0.1', 'port' => $db['port'] ?? 5432, 'database' => $db['database'] ?? '',
            'username' => $db['username'] ?? '', 'password' => $db['password'] ?? '',
            'school' => $school->id, 'id' => (string) Str::uuid7(),
            'insert' => $statement('INSERT_COUNTER'), 'take' => $statement('TAKE_NUMBER'),
        ])] + getenv();
        $holder = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if ($holder === false) {
            throw new RuntimeException('the holder process did not start');
        }

        // Its pipes are only flushed at exit, so watch the database: once it is in the sleep, it holds number 1.
        $holding = false;
        for ($i = 0; $i < 250 && ! $holding; $i++) {
            usleep(20000);
            $holding = DB::scalar("select count(*) from pg_stat_activity where datname = current_database() and application_name = 'numbering_race_holder' and state = 'active' and query like '%pg_sleep%'") === 1;
        }
        expect($holding)->toBeTrue('the holder process never took its number');

        $current->set($school);
        $started = microtime(true);
        $mine = DB::transaction(fn (): int => app(Numbering::class)->next('fees.receipt', '2027'));
        $waited = microtime(true) - $started;

        $theirs = stream_get_contents($pipes[1]);
        proc_close($holder);
        $holder = null;

        expect($theirs)->toBe('1')
            ->and($mine)->toBe(2)
            ->and($waited)->toBeGreaterThan(0.3) // it waited for the holder's commit
            ->and(DB::transaction(fn (): int => app(Numbering::class)->next('fees.receipt', '2027')))->toBe(3)
            ->and(DB::table('document_counters')->count())->toBe(1);
    } finally {
        if (is_resource($holder)) {
            proc_close($holder);
        }
        if ($school instanceof School) {
            DB::setDefaultConnection('race_a');
            Transactions::useTestBaseline(0);
            $current->set($school);
            DB::table('document_counters')->delete();
            $current->clear();
            ActsInSchool::purgeAudit($school);
            $school->delete();
        }
        DB::setDefaultConnection($original);
        Transactions::useTestBaseline(DB::transactionLevel());
        DB::purge('race_a');
    }
});
