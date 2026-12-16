<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Leave\Actions\ApproveLeave;
use App\Modules\Leave\Actions\GrantLeaveYear;
use App\Modules\Leave\Actions\RejectLeave;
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
use App\Platform\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The leave ledger tests' fixtures (Stage 2 part 2 L2): Grant now, the daily run, a type by its starting key, a
 * balance, a waiting request and its decision through ApproveLeave and RejectLeave (L5). Needs a school set (signed in).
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

    /**
     * A waiting request of $staff for $type from $from to $to, of $days, charged to $year, made by factory (no rule is
     * asked), submitted by a new user: its maker, who is never the one deciding it.
     */
    public static function waiting(Staff $staff, LeaveSystemKey|LeaveType $type, string $from, string $to, float $days, int $year): LeaveRequest
    {
        $type = $type instanceof LeaveType ? $type : self::type($type);
        $request = LeaveRequest::factory()->create([
            'staff_id' => $staff->id, 'leave_type_id' => $type->id, 'from_date' => $from, 'to_date' => $to,
            'half_day' => false, 'days' => $days, 'leave_year' => $year,
        ]);
        $request->forceFill(['submitted_by_user_id' => User::factory()->create()->id, 'submitted_at' => now()])->save();

        return $request;
    }

    /** Approves $request through ApproveLeave, as whoever is signed in (a decider who did not make it); refreshed. */
    public static function approve(LeaveRequest $request, ?string $note = null): LeaveRequest
    {
        app(ApproveLeave::class)->handle($request, $note);

        return $request->refresh();
    }

    /** Rejects $request through RejectLeave, as whoever is signed in; refreshed. In a closed year its days lapse there. */
    public static function reject(LeaveRequest $request, string $reason = 'Not this time'): LeaveRequest
    {
        app(RejectLeave::class)->handle($request, $reason);

        return $request->refresh();
    }

    /**
     * Writes $request's taken line and marks it approved past its balance, straight through the writer under the staff
     * lock. Only for the one state no Action reaches (a balance below 0: ApproveLeave refuses over the balance, and
     * AdjustLeaveBalance below the waiting days), which the year opening must still handle (ruling T153).
     */
    public static function takeOverBalance(LeaveRequest $request): void
    {
        DB::transaction(function () use ($request): void {
            $writer = app(LeaveLedgerWriter::class);
            $writer->lock($request->staff_id);
            $writer->take($request);
            $request->forceFill([
                'status' => LeaveRequestStatus::Approved, 'decision' => ApprovalDecision::Approved, 'decided_at' => now(),
                'decided_by_user_id' => AccessContext::current()?->userId,
            ])->save();
        });
    }
}
