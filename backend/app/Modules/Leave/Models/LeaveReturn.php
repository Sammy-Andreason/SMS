<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Modules\Leave\Database\Factories\LeaveReturnFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A leave year that someone restored a year or more after they were archived came back from, for one leave type (D30,
 * review N1): it carries nothing when it closes (LeavePolicies::lapsedOnReturn). Once per staff member, type and year.
 * Insert-only (a Fact), so not Auditable. Written by LeaveLedgerWriter only.
 *
 * @property string $id
 * @property string $school_id
 * @property string $staff_id
 * @property string $leave_type_id
 * @property int $leave_year
 * @property CarbonImmutable $archived_at when they had been archived
 */
#[Fillable(['staff_id', 'leave_type_id', 'leave_year', 'archived_at'])]
#[Classified(DataClass::Fact)]
#[UseFactory(LeaveReturnFactory::class)]
class LeaveReturn extends Model
{
    /** @use HasFactory<LeaveReturnFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'leave_returns';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'leave_year' => 'integer',
            'archived_at' => 'immutable_datetime',
        ];
    }
}
