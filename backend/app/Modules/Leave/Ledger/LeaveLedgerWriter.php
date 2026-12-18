<?php

declare(strict_types=1);

namespace App\Modules\Leave\Ledger;

use App\Modules\Leave\LedgerKind;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveReturn;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

/**
 * The one writer of the leave ledger (plan L2; an architecture rule keeps every other `LeaveLedgerLine` write out of
 * app/). Every line is written inside a transaction that holds the staff member's `staff` row FOR UPDATE, taken by
 * lock(): so two writers for one person (an opening and an adjustment, two requests, a cancel and an approval) take
 * turns, and each reads a balance nobody else is changing.
 *
 * Each write asserts the lock is held for that staff id in this transaction (NotInTransaction outside one, a
 * LogicException without the lock). The writer remembers the locks it took and the transaction level that took each;
 * the connection's transaction events keep that true: a savepoint rolled back drops the locks it took (PostgreSQL
 * releases them), a savepoint released hands them to its parent, and the end of the outermost transaction drops all
 * (LeaveServiceProvider forwards the events to transactionEnded()).
 *
 * A line's days, year, type and staff come from the opening or request it is written for, or from the caller, never
 * from the leave type as it is now (T103): a line is written once with its values and never recomputed.
 */
final class LeaveLedgerWriter
{
    /** @var array<string, int> staff id => the transaction level that holds its row lock */
    private static array $held = [];

    public function __construct(private readonly SchoolClock $clock) {}

    /** Locks $staffId's row FOR UPDATE until this transaction ends. Throws NotInTransaction outside one. */
    public function lock(string $staffId): Staff
    {
        Transactions::requireTransaction('LeaveLedgerWriter::lock()');

        $staff = Staff::query()->whereKey($staffId)->lockForUpdate()->firstOrFail();
        $level = $staff->getConnection()->transactionLevel();
        self::$held[$staffId] = min(self::$held[$staffId] ?? $level, $level);

        return $staff;
    }

    /** The opening's year's grant: $days (> 0) added to it. */
    public function grant(LeaveYearOpening $o, float $days): LeaveLedgerLine
    {
        return $this->write($o->staff_id, $o->leave_type_id, $o->leave_year, LedgerKind::Grant, self::positive($days), openingId: $o->id);
    }

    /** $days (> 0) carried into the opening's year. */
    public function carryIn(LeaveYearOpening $o, float $days): LeaveLedgerLine
    {
        return $this->write($o->staff_id, $o->leave_type_id, $o->leave_year, LedgerKind::CarryForward, self::positive($days), openingId: $o->id);
    }

    /** $days (> 0) carried out of the year before the opening's: a negative line there. */
    public function carryOut(LeaveYearOpening $o, float $days): LeaveLedgerLine
    {
        return $this->write($o->staff_id, $o->leave_type_id, $o->leave_year - 1, LedgerKind::CarryForward, -self::positive($days), openingId: $o->id);
    }

    /** $days (> 0) of the year before the opening's that lapse when it closes: a negative line there. */
    public function lapseAtOpening(LeaveYearOpening $o, float $days): LeaveLedgerLine
    {
        return $this->write($o->staff_id, $o->leave_type_id, $o->leave_year - 1, LedgerKind::Lapse, -self::positive($days), openingId: $o->id);
    }

    /** An approved request's days taken from its own leave year. */
    public function take(LeaveRequest $r): LeaveLedgerLine
    {
        return $this->write($r->staff_id, $r->leave_type_id, $r->leave_year, LedgerKind::Taken, -self::positive($r->days), requestId: $r->id);
    }

    /** A request held back in a closed year (T19), rejected or cancelled: its days lapse there. */
    public function lapseRequest(LeaveRequest $r): LeaveLedgerLine
    {
        return $this->write($r->staff_id, $r->leave_type_id, $r->leave_year, LedgerKind::Lapse, -self::positive($r->days), requestId: $r->id);
    }

    /**
     * $days (> 0) of $staffId's $typeId left in leave year $year that lapse when they come back after a year or more
     * away (D30), with $note: a lapse tied to neither an opening nor a request.
     */
    public function lapseOnReturn(string $staffId, string $typeId, int $year, float $days, string $note): LeaveLedgerLine
    {
        return $this->write($staffId, $typeId, $year, LedgerKind::Lapse, -self::positive($days), note: $note);
    }

    /**
     * $staffId came back after a year or more away (archived at $archivedAt) from leave year $year of $typeId (D30,
     * review N1): that year carries nothing when it closes, whatever lapsed at the return. Once per staff member, type
     * and year: a second return from the same year records nothing more.
     */
    public function recordReturn(string $staffId, string $typeId, int $year, CarbonImmutable $archivedAt): void
    {
        $this->assertLocked($staffId, 'return');

        LeaveReturn::query()->firstOrCreate(['staff_id' => $staffId, 'leave_type_id' => $typeId, 'leave_year' => $year], ['archived_at' => $archivedAt]);
    }

    /** $days (either sign, not 0) added by hand to $staffId's $type in leave year $year, with its note. */
    public function adjust(string $staffId, LeaveType $type, int $year, float $days, string $note): LeaveLedgerLine
    {
        return $this->write($staffId, $type->id, $year, LedgerKind::Adjust, $days, note: $note);
    }

    /**
     * The close made by opening $o counted again (D27): $days (not 0) more carried out of the year before into $o's
     * year, or fewer when negative, with the office's $note. Two lines: one in each year.
     */
    public function recountCarry(LeaveYearOpening $o, float $days, string $note): void
    {
        $days = self::nonZero($days);
        $this->write($o->staff_id, $o->leave_type_id, $o->leave_year - 1, LedgerKind::CarryForward, -$days, openingId: $o->id, note: $note);
        $this->write($o->staff_id, $o->leave_type_id, $o->leave_year, LedgerKind::CarryForward, $days, openingId: $o->id, note: $note);
    }

    /**
     * The close made by opening $o counted again (D27): $days (not 0) more lapsed in the year before $o's, or fewer
     * when negative (days that lapsed, used after all), with the office's $note.
     */
    public function recountLapse(LeaveYearOpening $o, float $days, string $note): LeaveLedgerLine
    {
        return $this->write($o->staff_id, $o->leave_type_id, $o->leave_year - 1, LedgerKind::Lapse, -self::nonZero($days), openingId: $o->id, note: $note);
    }

    /**
     * Keeps the remembered locks true when a transaction on $connection ends (LeaveServiceProvider, on
     * TransactionCommitted and TransactionRolledBack, both fired after the level has changed).
     */
    public static function transactionEnded(Connection $connection, bool $committed): void
    {
        if ($connection->getName() !== (new Staff)->getConnection()->getName()) {
            return;
        }

        if (! Transactions::inTransaction()) {
            self::$held = [];

            return;
        }

        $level = $connection->transactionLevel();
        foreach (self::$held as $staffId => $at) {
            if ($at > $level) {
                if ($committed) {
                    self::$held[$staffId] = $level;
                } else {
                    unset(self::$held[$staffId]);
                }
            }
        }
    }

    private function write(string $staffId, string $typeId, int $year, LedgerKind $kind, float $days, ?string $openingId = null, ?string $requestId = null, ?string $note = null): LeaveLedgerLine
    {
        $this->assertLocked($staffId, $kind->value);

        return LeaveLedgerLine::query()->create([
            'staff_id' => $staffId,
            'leave_type_id' => $typeId,
            'leave_year' => $year,
            'kind' => $kind,
            'days' => $days,
            'opening_id' => $openingId,
            'leave_request_id' => $requestId,
            'note' => $note,
            'recorded_by_user_id' => AccessContext::current()?->userId,
            'recorded_on' => $this->clock->today()->toDateString(),
        ]);
    }

    private function assertLocked(string $staffId, string $what): void
    {
        Transactions::requireTransaction("LeaveLedgerWriter ({$what})");

        $at = self::$held[$staffId] ?? null;
        if ($at === null || $at > (new Staff)->getConnection()->transactionLevel()) {
            throw new LogicException("A leave ledger line ({$what}) is written only with the staff row locked in this transaction (LeaveLedgerWriter::lock).");
        }
    }

    private static function positive(float $days): float
    {
        return $days > 0 ? $days : throw new InvalidArgumentException("Days must be more than 0, not [{$days}].");
    }

    private static function nonZero(float $days): float
    {
        return $days !== 0.0 ? $days : throw new InvalidArgumentException('Days must not be 0.');
    }
}
