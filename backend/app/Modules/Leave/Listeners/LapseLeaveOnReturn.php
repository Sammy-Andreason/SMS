<?php

declare(strict_types=1);

namespace App\Modules\Leave\Listeners;

use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\People\Events\StaffRestored;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Owner decision D30: someone restored a year or more after they were archived (to the moment: the same date and time
 * a year on counts) starts from zero carried leave, plus the full grant for the year they return. So, in the restore's
 * own transaction, each leave type's last leave year opened for them, before the current one, lapses what it holds
 * beyond its waiting requests (those keep their days until decided, T19), and is recorded as a year they came back
 * from, with every gap year after it (review N1, M9: even with nothing free, days given back or recorded later are not
 * carried). The year they return then opens on the next daily run carrying nothing, through any years they missed,
 * with its full grant (they joined long before). Someone back sooner carries as before (OpenLeaveYear).
 *
 * The restore holds the staff row already; LeaveLedgerWriter::lock() takes it again for the writer's own check. No
 * start month lock is taken: the start month cannot change once a year was opened (SaveLeaveYearStart), and with no
 * year opened there is nothing to lapse.
 */
final readonly class LapseLeaveOnReturn
{
    public function __construct(
        private LeaveLedgerWriter $writer,
        private LeavePolicies $policies,
        private LeaveBalances $balances,
        private SchoolClock $clock,
    ) {}

    public function handle(StaffRestored $event): void
    {
        if ($event->archivedAt->greaterThan(CarbonImmutable::now()->subYear())) {
            return;
        }

        Transactions::run(function () use ($event): void {
            $this->writer->lock($event->staffId);
            $current = $this->policies->currentYear();
            $note = (string) __('leave.ledger.return_note', ['date' => $this->clock->local($event->archivedAt)->translatedFormat('j M Y')]); // @pest-mutate-ignore: RemoveStringCast

            // Each type's last year opened for them (one query; the latest per type wins), in a fixed order.
            $last = [];
            foreach (LeaveYearOpening::query()->where('staff_id', $event->staffId)->orderBy('leave_year')->orderBy('id')->get(['leave_type_id', 'leave_year']) as $opening) {
                $last[$opening->leave_type_id] = $opening->leave_year;
            }

            foreach ($last as $typeId => $year) {
                if ($year >= $current) {
                    continue;
                }
                // The year they came back from and each gap year after it, up to the one they return to (review M9):
                // none carries, so days recorded late against a gap year are not carried either.
                for ($away = $year; $away < $current; $away++) {
                    $this->writer->recordReturn($event->staffId, $typeId, $away, $event->archivedAt);
                }
                $balance = $this->balances->one($event->staffId, $typeId, $year);
                $free = $balance->balance - $balance->waiting;
                if ($free > 0) {
                    $this->writer->lapseOnReturn($event->staffId, $typeId, $year, $free, $note);
                }
            }
        });
    }
}
