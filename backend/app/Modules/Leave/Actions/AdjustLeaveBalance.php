<?php

declare(strict_types=1);

namespace App\Modules\Leave\Actions;

use App\Modules\Leave\LeavePermission;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Models\LeaveYearOpening;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\Leave\Queries\LeavePolicies;
use App\Modules\People\Models\Staff;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\CurrentSchool;

/**
 * Adds days to, or takes days from, a staff member's leave type in the current leave year by hand, with a note (plan
 * L2): opening balances at go-live (T21), or a correction. `days` is not 0, a multiple of 0.5, from -366 to 366
 * (`leave.adjust.days_invalid`); the note is required, at most 200 characters (`leave.adjust.note_required`). The year
 * must be opened for that person and type (`leave.adjust.not_opened`), and the balance may not go below the days their
 * waiting requests hold (`leave.adjust.below_waiting`). Under the staff row lock, so the balance it checks is the one it
 * changes. The ledger line is the record (who, when, the note). Needs leave.balance.adjust.
 */
final readonly class AdjustLeaveBalance
{
    public const int MAX_NOTE = 200;

    public const float MAX_DAYS = 366.0;

    public function __construct(
        private CurrentSchool $current,
        private LeaveLedgerWriter $writer,
        private LeavePolicies $policies,
        private LeaveBalances $balances,
    ) {}

    public function handle(Staff $staff, LeaveType $type, float $days, string $note): void
    {
        $this->current->require();
        AccessContext::require(LeavePermission::BALANCE_ADJUST);

        if ($days === 0.0 || abs($days) > self::MAX_DAYS || fmod($days * 2, 1.0) !== 0.0) {
            throw new FieldError('days', 'leave.adjust.days_invalid');
        }
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > self::MAX_NOTE) {
            throw new FieldError('note', 'leave.adjust.note_required');
        }

        $year = $this->policies->currentYear();

        Transactions::run(function () use ($staff, $type, $days, $note, $year): void {
            $this->writer->lock($staff->id);

            $opened = LeaveYearOpening::query()->where('staff_id', $staff->id)->where('leave_type_id', $type->id)->where('leave_year', $year)->exists();
            if (! $opened) {
                throw new FieldError('days', 'leave.adjust.not_opened');
            }

            $balance = $this->balances->one($staff->id, $type->id, $year);
            if ($balance->balance + $days < $balance->waiting) {
                throw new FieldError('days', 'leave.adjust.below_waiting');
            }

            $this->writer->adjust($staff->id, $type, $year, $days, $note);
        });
    }
}
