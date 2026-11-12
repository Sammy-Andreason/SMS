<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Models\School;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;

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

    public static function useTransactionBaseline(int $level): void
    {
        self::$transactionBaseline = $level;
    }

    public function set(School $school): void
    {
        $this->guardAgainstTransaction('set');

        $this->apply(DB::connection(), $school->id);
        $this->school = $school;
    }

    public function clear(): void
    {
        $this->guardAgainstTransaction('clear');

        $this->apply(DB::connection(), '');
        $this->school = null;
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
            return $callback($school);
        } finally {
            if ($previous !== null) {
                $this->set($previous);
            } else {
                $this->clear();
            }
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
        if (DB::transactionLevel() > self::$transactionBaseline) {
            throw SchoolSwitchInTransaction::make($action);
        }
    }
}
