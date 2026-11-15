<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

/**
 * The other side of a RaceConnection: a second PHP process on its own PDO connection, as another request. It sets the
 * school, opens a transaction, runs $body (PHP with `$pdo` and the `$c` variables in scope; what it echoes is its
 * output), then holds that transaction open for a second before it commits. start() returns once it is holding.
 */
final class RaceHolder
{
    private const string PRELUDE = <<<'PHP'
        $c = json_decode((string) getenv('RACE'), true);
        $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'] ?: null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->prepare("select set_config('app.school_id', ?, false)")->execute([$c['school']]);
        $pdo->beginTransaction();
        PHP;

    private const string HOLD = <<<'PHP'
        $pdo->prepare("select set_config('application_name', ?, false)")->execute([$c['name']]);
        $pdo->query('select pg_sleep(1)');
        $pdo->commit();
        PHP;

    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    private function __construct(private mixed $process, private array $pipes) {}

    /** @param  array<string, string>  $vars  must hold `school`, the school id to run as */
    public static function start(string $name, string $body, array $vars): self
    {
        $db = RaceConnection::settings();
        $env = ['RACE' => (string) json_encode([
            'host' => $db['host'] ?? '127.0.0.1', 'port' => $db['port'] ?? 5432, 'database' => $db['database'] ?? '',
            'username' => $db['username'] ?? '', 'password' => $db['password'] ?? '', 'name' => $name,
        ] + $vars)] + getenv();

        $process = proc_open([PHP_BINARY, '-r', self::PRELUDE."\n".$body."\n".self::HOLD], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if ($process === false) {
            throw new RuntimeException('the holder process did not start');
        }
        $holder = new self($process, $pipes);

        // Its pipes are only flushed at exit, so watch the database: once it is in the sleep, it holds its locks.
        for ($i = 0; $i < 250; $i++) {
            usleep(20000);
            if (DB::scalar("select count(*) from pg_stat_activity where datname = current_database() and application_name = ? and state = 'active' and query like '%pg_sleep%'", [$name]) === 1) {
                return $holder;
            }
        }

        $errors = stream_get_contents($pipes[2]);
        $holder->close();

        throw new LogicException("the holder process [{$name}] never took its locks: {$errors}");
    }

    /** Waits for the holder to commit and exit, and returns what it echoed. */
    public function output(): string
    {
        $output = (string) stream_get_contents($this->pipes[1]);
        $this->close();

        return $output;
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
    }
}
