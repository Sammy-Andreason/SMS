<?php

declare(strict_types=1);

namespace App\Modules\Leave\Queries;

use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use Illuminate\Support\Collection;

/**
 * Leave balances, read from the ledger (plan L2, T40): the balance is the sum of the year's lines, summed by the
 * database, and its parts are the same lines grouped by kind and way (in, or out at the close). One grouped query over leave_ledger, one over
 * leave_requests (the waiting days) and one over leave_year_openings (which years were opened), for one staff member
 * or a page of them.
 *
 * The types listed, in the school's order: every type not archived, and an archived one where the person has a line
 * or an opening that year (ruling T116).
 */
final readonly class LeaveBalances
{
    /** @return list<LeaveBalance> */
    public function for(string $staffId, int $year): array
    {
        return $this->many([$staffId], $year)[$staffId];
    }

    /** One type's balance, whether or not that type is listed (an archived one with no line is all zeros). */
    public function one(string $staffId, string $typeId, int $year): LeaveBalance
    {
        $type = LeaveType::query()->findOrFail($typeId);

        return $this->build([$staffId], $year, collect([$type]), keepAll: true)[$staffId][0];
    }

    /**
     * @param  list<string>  $staffIds
     * @return array<string, list<LeaveBalance>> staff id => its balances
     */
    public function many(array $staffIds, int $year): array
    {
        return $this->build($staffIds, $year, LeaveType::query()->orderBy('position')->orderBy('name')->get(), keepAll: false);
    }

    /**
     * @param  list<string>  $staffIds
     * @param  Collection<int, LeaveType>  $types
     * @return array<string, list<LeaveBalance>>
     */
    private function build(array $staffIds, int $year, Collection $types, bool $keepAll): array
    {
        $typeIds = $types->pluck('id')->all();

        // Per person, type, kind and way (a line tied to the opening of the year after its own is the close's, going
        // out of the year): the lines' sum, and the sum of every line of that person's type, the balance (a window
        // over the groups: one query, summed by the database). The way, not the sign, tells a carry in from a carry
        // out: a close counted again (D27) writes either sign in either year.
        $parts = [];
        $balances = [];
        $lines = LeaveLedgerLine::query()
            ->leftJoin('leave_year_openings as closing', 'closing.id', '=', 'leave_ledger.opening_id')
            ->whereIn('leave_ledger.staff_id', $staffIds)->whereIn('leave_ledger.leave_type_id', $typeIds)->where('leave_ledger.leave_year', $year)
            ->groupBy('leave_ledger.staff_id', 'leave_ledger.leave_type_id', 'leave_ledger.kind', 'outward')
            ->selectRaw('leave_ledger.staff_id, leave_ledger.leave_type_id, leave_ledger.kind, coalesce(closing.leave_year > leave_ledger.leave_year, false) as outward, sum(leave_ledger.days) as days, sum(sum(leave_ledger.days)) over (partition by leave_ledger.staff_id, leave_ledger.leave_type_id) as balance')
            ->toBase()->get();
        foreach ($lines as $row) {
            $key = self::text($row->staff_id).'|'.self::text($row->leave_type_id);
            $parts[$key][self::text($row->kind)][$row->outward === true ? 1 : 0] = self::days($row->days);
            $balances[$key] = self::days($row->balance);
        }

        $waiting = [];
        $requests = LeaveRequest::query()
            ->whereIn('staff_id', $staffIds)->whereIn('leave_type_id', $typeIds)->where('leave_year', $year)
            ->where('status', LeaveRequestStatus::Waiting)
            ->groupBy('staff_id', 'leave_type_id')
            ->selectRaw('staff_id, leave_type_id, sum(days) as days')
            ->toBase()->get();
        foreach ($requests as $row) {
            $waiting[self::text($row->staff_id).'|'.self::text($row->leave_type_id)] = self::days($row->days);
        }

        $opened = [];
        foreach (LeaveYearOpening::query()->whereIn('staff_id', $staffIds)->whereIn('leave_type_id', $typeIds)->where('leave_year', $year)->get(['staff_id', 'leave_type_id']) as $opening) {
            $opened[] = $opening->staff_id.'|'.$opening->leave_type_id;
        }

        $result = [];
        foreach ($staffIds as $staffId) {
            $result[$staffId] = [];
            foreach ($types as $type) {
                $key = $staffId.'|'.$type->id;
                $kinds = $parts[$key] ?? [];
                $isOpened = in_array($key, $opened, true);
                if (! $keepAll && $type->archived_at !== null && $kinds === [] && ! $isOpened) {
                    continue;
                }

                // A kind's sum in the year, coming in or staying (0) or going out at its close (1); + 0.0 keeps -0.0 out.
                $part = fn (LedgerKind $kind, int $way): float => $kinds[$kind->value][$way] ?? 0.0;
                $all = fn (LedgerKind $kind): float => $part($kind, 0) + $part($kind, 1);
                $balance = $balances[$key] ?? 0.0;
                $held = $waiting[$key] ?? 0.0;

                $result[$staffId][] = new LeaveBalance(
                    typeId: $type->id,
                    typeName: $type->name,
                    isPaid: $type->is_paid,
                    counting: $type->counting,
                    year: $year,
                    granted: $all(LedgerKind::Grant),
                    carriedForward: $part(LedgerKind::CarryForward, 0),
                    carriedOut: -$part(LedgerKind::CarryForward, 1) + 0.0,
                    adjusted: $all(LedgerKind::Adjust),
                    taken: -$all(LedgerKind::Taken) + 0.0,
                    lapsed: -$all(LedgerKind::Lapse) + 0.0,
                    balance: $balance,
                    waiting: $held,
                    available: $balance - $held,
                    opened: $isOpened,
                );
            }
        }

        return $result;
    }

    private static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        throw new \UnexpectedValueException('A text column read as '.get_debug_type($value).'.');
    }

    /** A numeric(5,1) sum as the database gives it (a string), as a float: halves are exact. */
    private static function days(mixed $value): float
    {
        if (is_numeric($value)) {
            return (float) $value;
        }

        throw new \UnexpectedValueException('A days sum read as '.get_debug_type($value).'.');
    }
}
