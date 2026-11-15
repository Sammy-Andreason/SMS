<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * The school this container (request, job, command) is working for. It mirrors the
 * Postgres session setting `app.school_id` that row-level security reads.
 * Registered as a scoped singleton.
 */
final class CurrentSchool
{
    /** Transaction level at which a school switch is still allowed (the test wrapper's level in tests). */
    private static int $transactionBaseline = 0;

    private ?School $school = null;

    private const string CONTEXT_KEY = 'school_id';

    /** Tests only (their wrapper transaction is the baseline). Anywhere else it would switch the guard off. */
    public static function useTransactionBaseline(int $level): void
    {
        if (! app()->runningUnitTests()) {
            throw new LogicException('The transaction baseline can be moved only while running tests.');
        }

        self::$transactionBaseline = $level;
    }

    /**
     * Whether the caller holds a transaction of its own: one open above the baseline (the test wrapper's level in
     * tests, so a test sees what production would). Numbering and posting refuse to run without one.
     */
    public static function inTransaction(): bool
    {
        return DB::transactionLevel() > self::$transactionBaseline;
    }

    public function set(School $school): void
    {
        $this->guardAgainstTransaction('set');

        $this->apply(DB::connection(), $school->id);
        $this->school = $school;
        // For logs only (and carried into queued jobs by Laravel); nothing reads it to decide anything.
        Context::add(self::CONTEXT_KEY, $school->id);
    }

    public function clear(): void
    {
        $this->guardAgainstTransaction('clear');

        $this->apply(DB::connection(), '');
        $this->school = null;
        Context::forget(self::CONTEXT_KEY);
    }

    public function get(): ?School
    {
        return $this->school;
    }

    public function id(): ?string
    {
        return $this->school?->id;
    }

    public function require(): School
    {
        return $this->school ?? throw MissingSchoolContext::make('a school was required');
    }

    /**
     * Run a callback as the given school and restore the previous school afterwards.
     *
     * @template TReturn
     *
     * @param  callable(School): TReturn  $callback
     * @return TReturn
     */
    public function run(School $school, callable $callback): mixed
    {
        $this->guardAgainstTransaction('run as');

        $previous = $this->school;
        $this->set($school);

        try {
            $result = $callback($school);
        } catch (Throwable $e) {
            // A transaction the callback opened and abandoned can never be committed now. Roll it back, or the
            // restore below would be refused (no school switch inside a transaction) and hide $e, leaving the
            // caller in the wrong school.
            while (self::inTransaction()) {
                DB::rollBack();
            }

            $this->restore($previous);

            throw $e;
        }

        $this->restore($previous);

        return $result;
    }

    private function restore(?School $previous): void
    {
        if ($previous !== null) {
            $this->set($previous);
        } else {
            $this->clear();
        }
    }

    /**
     * Re-apply the current school to a connection that was just (re)established,
     * because a new session starts without the setting.
     */
    public function reapplyTo(ConnectionEstablished $event): void
    {
        $connection = $event->connection;

        if ($this->school === null
            || $connection->getDriverName() !== 'pgsql'
            || $connection->getName() !== DB::getDefaultConnection()) {
            return;
        }

        $this->apply($connection, $this->school->id);
    }

    private function apply(Connection $connection, string $value): void
    {
        $connection->select("select set_config('app.school_id', ?, false)", [$value]);
    }

    /**
     * Throws SchoolSwitchInTransaction if a school switch would be refused now. For callers that will
     * switch schools later and must refuse before doing any other work.
     */
    public function assertCanSwitch(string $action): void
    {
        $this->guardAgainstTransaction($action);
    }

    private function guardAgainstTransaction(string $action): void
    {
        if (self::inTransaction()) {
            throw SchoolSwitchInTransaction::make($action);
        }
    }
}
