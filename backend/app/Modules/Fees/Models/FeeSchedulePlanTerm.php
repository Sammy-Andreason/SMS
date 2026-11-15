<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeSchedulePlanTermFactory;
use App\Modules\Fees\FeePlan;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A plan's discount in a schedule version (design 3.3, D2): a rate as numeric(9,6) gives it, a string never turned
 * into a float (InstalmentAmount multiplies a Money by it). Written by SaveScheduleDraft and StartScheduleDraft while
 * the version is a draft only (fee_schedule_plan_terms_published).
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_schedule_version_id
 * @property FeePlan $plan
 * @property string $discount_rate
 */
#[Fillable(['fee_schedule_version_id', 'plan', 'discount_rate'])]
#[Classified(DataClass::Config)]
#[UseFactory(FeeSchedulePlanTermFactory::class)]
class FeeSchedulePlanTerm extends Model
{
    /** @use HasFactory<FeeSchedulePlanTermFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_schedule_plan_terms';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['plan' => FeePlan::class, 'discount_rate' => 'decimal:6'];
    }
}
