<?php

declare(strict_types=1);

namespace App\Platform\Sync;

use App\Platform\Database\Transactions;
use App\Platform\Tenancy\CurrentSchool;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * The per-school change counters of offline sync (ARCHITECTURE 6.3). next() runs in the transaction that writes the
 * change: it locks the stream's row until that transaction ends, so writers of one stream queue behind each other
 * and the values become visible in commit order. A pull's cursor (the last value it saw) therefore never moves past
 * a change still to commit, as a Postgres sequence's would.
 */
final readonly class SyncCounter
{
    /**
     * Makes the stream's row at 0 if it is missing. A second writer's insert waits for a first one's uncommitted row,
     * then does nothing.
     *
     * @internal public for the concurrency test, whose second process runs these very statements
     */
    public const string INSERT = <<<'SQL'
        insert into sync_counters (id, school_id, stream, value, created_at, updated_at)
        values (?, ?, ?, 0, now(), now())
        on conflict (school_id, stream) do nothing
        SQL;

    /** Locks the stream's row until the transaction ends and reads its value. */
    public const string LOCK = 'select value from sync_counters where school_id = ? and stream = ? for update';

    /** Stores the stream's new value (its row already locked). */
    public const string STEP = 'update sync_counters set value = ?, updated_at = now() where school_id = ? and stream = ?';

    public function __construct(private CurrentSchool $school) {}

    /** The stream's next change number in the current school: 1 first, then one more each time. */
    public function next(string $stream): int
    {
        if ($stream === '') {
            throw new LogicException('SyncCounter::next() needs a stream.');
        }

        Transactions::requireTransaction("SyncCounter::next() for [{$stream}]");

        $schoolId = $this->school->require()->id;
        DB::insert(self::INSERT, [(string) Str::uuid7(), $schoolId, $stream]);
        $value = DB::scalar(self::LOCK, [$schoolId, $stream]);
        if (! is_int($value)) {
            throw new LogicException("The sync counter [{$stream}] has no row.");
        }

        DB::update(self::STEP, [$value + 1, $schoolId, $stream]);

        return $value + 1;
    }
}
