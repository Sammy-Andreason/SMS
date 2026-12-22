<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Database\Transactions;
use App\Platform\Tenancy\Events\SchoolEntered;
use App\Platform\Tenancy\Models\School;
use Closure;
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
    private ?School $school = null;

    private const string CONTEXT_KEY = 'school_id';

    /** @var (Closure(School): void)|null a test's observer of every school set (observeForTests) */
    private static ?Closure $observer = null;

    /**
     * A test hook: $observer hears every school set from now on, in any container, until it is given null. The
     * money tests' after-each ledger:verify uses it to check every school a test worked in. Refused outside tests.
     *
     * @param  (Closure(School): void)|null  $observer
     */
    public static function observeForTests(?Closure $observer): void
    {
        if ($observer !== null && ! app()->runningUnitTests()) {
            throw new LogicException('CurrentSchool::observeForTests() is for tests only.');
        }

        self::$observer = $observer;
    }

    public function set(School $school): void
    {
        $this->guardAgainstTransaction('set');

        $this->apply(DB::connection(), $school->id);
        $this->school = $school;
        // For logs only (and carried into queued jobs by Laravel); nothing reads it to decide anything.
        Context::add(self::CONTEXT_KEY, $school->id);

        if (self::$observer !== null) {
            (self::$observer)($school);
        }
        // Last: the school is current, so a listener may read and write for it (SchoolEntered).
        event(new SchoolEntered($school));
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
            while (Transactions::inTransaction()) {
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
        if (Transactions::inTransaction()) {
            throw SchoolSwitchInTransaction::make($action);
        }
    }
}
