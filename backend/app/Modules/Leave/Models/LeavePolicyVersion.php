<?php

declare(strict_types=1);

namespace App\Modules\Leave\Models;

use App\Modules\Leave\Database\Factories\LeavePolicyVersionFactory;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A leave type's yearly policy from `effective_year` on (T14): its days a year (a multiple of 0.5) and whether
 * unused days carry forward, up to `carry_forward_cap` (null: no cap). Changed by SaveLeaveType while unused; once
 * a year opening has used it (`used_at`, L2) the database keeps it as it is.
 *
 * @property string $id
 * @property string $school_id
 * @property string $leave_type_id
 * @property int $effective_year
 * @property float $yearly_days
 * @property bool $carries_forward
 * @property float|null $carry_forward_cap
 * @property Carbon|null $used_at
 */
#[Fillable(['leave_type_id', 'effective_year', 'yearly_days', 'carries_forward', 'carry_forward_cap'])]
#[Classified(DataClass::Config)]
#[UseFactory(LeavePolicyVersionFactory::class)]
class LeavePolicyVersion extends Model
{
    /** @use HasFactory<LeavePolicyVersionFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'leave_policy_versions';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'effective_year' => 'integer',
            'yearly_days' => 'float',
            'carries_forward' => 'boolean',
            'carry_forward_cap' => 'float',
            'used_at' => 'datetime',
        ];
    }
}
