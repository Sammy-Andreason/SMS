<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Leave\Actions\GrantLeaveYear;
use App\Modules\Leave\Jobs\OpenLeaveYears;
use App\Modules\Leave\LeaveRequestStatus;
use App\Modules\Leave\LeaveSystemKey;
use App\Modules\Leave\Ledger\LeaveLedgerWriter;
use App\Modules\Leave\Models\LeaveLedgerLine;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Queries\LeaveBalance;
use App\Modules\Leave\Queries\LeaveBalances;
use App\Modules\People\Models\Staff;
use App\Platform\Approvals\ApprovalDecision;
use App\Platform\Authorization\AccessContext;
use Illuminate\Support\Facades\DB;

/**
 * The leave ledger tests' fixtures (Stage 2 part 2 L2): Grant now, the daily run, a type by its starting key, a
 * balance, a waiting request, and a decision through the writer as L5 will make it. Needs a school set (signed in).
 */
final class LeaveLedgers
{
    /** Grant now, as its holder presses it: the year opened. */
    public static function grantNow(): int
    {
        return app(GrantLeaveYear::class)->handle();
    }

    /** The daily run, in the current school. */
    public static function runDaily(): void
    {
        app()->call([new OpenLeaveYears, 'handle']);
    }

    public static function type(LeaveSystemKey $key): LeaveType
    {
        return LeaveType::query()->where('system_key', $key)->sole();
    }

    public static function balance(Staff $staff, LeaveSystemKey|LeaveType $type, int $year): LeaveBalance
    {
        $type = $type instanceof LeaveType ? $type : self::type($type);

        return app(LeaveBalances::class)->one($staff->id, $type->id, $year);
    }

    /** The sum of $staff's lines of $type in $year, summed by the database. */
    public static function ledgerSum(Staff $staff, LeaveSystemKey|LeaveType $type, int $year): float
    {
        $type = $type instanceof LeaveType ? $type : self::type($type);

        return (float) LeaveLedgerLine::query()->where('staff_id', $staff->id)->where('leave_type_id', $type->id)->where('leave_year', $year)->sum('days') + 0.0;
    }

    /** A waiting request of $staff for $type from $from to $to, of $days, charged to $year. */
    public static function waiting(Staff $staff, LeaveSystemKey|LeaveType $type, string $from, string $to, float $days, int $year): LeaveRequest
    {
        $type = $type instanceof LeaveType ? $type : self::type($type);

        return LeaveRequest::factory()->create([
            'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'from_date' => $from, 'to_date' => $to,
            'half_day' => false, 'days' => $days, 'leave_year' => $year,
        ]);
    }

    /** Approves $request as L5 will: under the staff lock, its taken line and its decision. */
    public static function approve(LeaveRequest $request): void
    {
        self::decide($request, ApprovalDecision::Approved, LeaveRequestStatus::Approved, fn (LeaveLedgerWriter $writer) => $writer->take($request));
    }

    /** Rejects $request as L5 will when its year is closed: its days lapse there. */
    public static function rejectInClosedYear(LeaveRequest $request): void
    {
        self::decide($request, ApprovalDecision::Rejected, LeaveRequestStatus::Rejected, fn (LeaveLedgerWriter $writer) => $writer->lapseRequest($request));
    }

    /** @param  \Closure(LeaveLedgerWriter): mixed  $line */
    private static function decide(LeaveRequest $request, ApprovalDecision $decision, LeaveRequestStatus $status, \Closure $line): void
    {
        DB::transaction(function () use ($request, $decision, $status, $line): void {
            $writer = app(LeaveLedgerWriter::class);
            $writer->lock($request->staff_id);
            $line($writer);
            $request->forceFill([
                'status' => $status, 'decision' => $decision, 'decided_at' => now(),
                'decided_by_user_id' => AccessContext::current()?->userId,
            ])->save();
        });
    }
}
