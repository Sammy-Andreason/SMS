<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Modules\Leave\Database\Factories\LeaveLedgerLineFactory;
use App\Modules\Leave\LedgerKind;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of the leave ledger (plan L2, T18): days added to or taken from a staff member's leave type in one leave
 * year, a multiple of 0.5 and never 0, pointing at the opening or request that made it (or neither, for an adjustment
 * with its note). A balance is the sum of its lines (LeaveBalances). Insert-only (a Fact), so not Auditable: who
 * recorded it is on the line. Written by LeaveLedgerWriter only (an architecture rule), with the values it had when
 * written: nothing recomputes a line from its type as it is now (T103).
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property string $leave_type_id
 * @property int $leave_year
 * @property LedgerKind $kind
 * @property float $days
 * @property string|null $opening_id
 * @property string|null $leave_request_id
 * @property string|null $note
 * @property string|null $recorded_by_user_id
 * @property CarbonImmutable $recorded_on
 * @property CarbonImmutable $created_at
 * @property-read LeaveRequest|null $request
 */
#[Fillable(['staff_id', 'leave_type_id', 'leave_year', 'kind', 'days', 'opening_id', 'leave_request_id', 'note', 'recorded_by_user_id', 'recorded_on'])]
#[Classified(DataClass::Fact)]
#[UseFactory(LeaveLedgerLineFactory::class)]
class LeaveLedgerLine extends Model
{
    /** @use HasFactory<LeaveLedgerLineFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'leave_ledger';

    /** @return BelongsTo<LeaveRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class, 'leave_request_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'leave_year' => 'integer',
            'kind' => LedgerKind::class,
            'days' => 'float',
            'recorded_on' => 'immutable_date',
            'created_at' => 'immutable_datetime',
        ];
    }
}
