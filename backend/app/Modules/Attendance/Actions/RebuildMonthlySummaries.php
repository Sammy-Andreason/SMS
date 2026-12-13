<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Actions;

use App\Modules\Attendance\Queries\MonthlySummaries;
use App\Modules\Attendance\Sync\ApplyMark;
use App\Platform\Sync\SyncCounter;
use Illuminate\Support\Facades\DB;

/**
 * Recounts the current school's monthly summaries from the marks (S200): some keys, or all of them (the
 * `attendance:rebuild-summaries` command). A rebuild equals what ApplyMark keeps up as it goes. It takes the
 * attendance counter's lock first, as every writer of marks does (S152), so no mark changes under it.
 */
final readonly class RebuildMonthlySummaries
{
    public function __construct(private MonthlySummaries $summaries, private SyncCounter $counter) {}

    /**
     * Recounts the rows of the keys given (month as Y-m).
     *
     * @param  list<array{enrolment_id: string, month: string}>  $keys
     */
    public function forKeys(array $keys): void
    {
        DB::transaction(function () use ($keys): void {
            $this->counter->lock(ApplyMark::STREAM);
            $this->summaries->refresh($keys);
        });
    }

    /** Recounts every row of the current school. */
    public function all(): void
    {
        DB::transaction(function (): void {
            $this->counter->lock(ApplyMark::STREAM);
            $this->summaries->rebuild();
        });
    }
}
