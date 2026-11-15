<?php

declare(strict_types=1);

namespace App\Platform\Numbering;

use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Gapless document numbers per school, per counter (`fees.receipt`) and per scope (the financial year), D28.
 *
 * next() runs in the transaction that saves the document, so the number and the document commit together: a rollback
 * gives the number back. The counter row is locked until that transaction ends, so callers of one counter queue
 * behind each other; take the number last, just before the document's insert (the fees design's §5.5 lock order).
 */
final readonly class Numbering
{
    /** Creates the counter on its first use; a caller that loses the race to create it waits, then does nothing. */
    private const string INSERT_COUNTER = <<<'SQL'
        insert into document_counters (id, school_id, counter_key, scope, created_at, updated_at)
        values (?, ?, ?, ?, now(), now())
        on conflict (school_id, counter_key, scope) do nothing
        SQL;

    /** Locks the counter row (waiting for a holder's commit, then reading its value) and takes its number. */
    private const string TAKE_NUMBER = <<<'SQL'
        update document_counters set next_value = next_value + 1, updated_at = now()
        where school_id = ? and counter_key = ? and scope = ?
        returning next_value - 1
        SQL;

    public function __construct(private CurrentSchool $school) {}

    public function next(string $counterKey, string $scope): int
    {
        if (! Transactions::inTransaction()) {
            throw NotInTransaction::make($counterKey);
        }

        $schoolId = $this->school->require()->id;

        DB::insert(self::INSERT_COUNTER, [(string) Str::uuid7(), $schoolId, $counterKey, $scope]);
        $number = DB::scalar(self::TAKE_NUMBER, [$schoolId, $counterKey, $scope]);

        // The row was just made if missing, and RLS shows this school's own: anything but an int is a broken schema.
        if (! is_int($number)) {
            throw new LogicException("The counter [{$counterKey}] for [{$scope}] gave no number.");
        }

        return $number;
    }
}
