<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeScheduleLineFactory;
use App\Modules\School\Models\SchoolClass;
use App\Platform\Audit\Auditable;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One price of a schedule version (design 3.3): a head, for one class or (class_id null) every class. For a plan
 * head the amount is one month's price, for a once head the whole amount. Written by SaveScheduleDraft and
 * StartScheduleDraft while the version is a draft only (fee_schedule_lines_published).
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_schedule_version_id
 * @property string $fee_head_id
 * @property string|null $class_id
 * @property Money $amount
 * @property-read SchoolClass|null $schoolClass
 */
#[Fillable(['fee_schedule_version_id', 'fee_head_id', 'class_id', 'amount'])]
#[Classified(DataClass::Config)]
#[UseFactory(FeeScheduleLineFactory::class)]
class FeeScheduleLine extends Model
{
    /** @use HasFactory<FeeScheduleLineFactory> */
    use Auditable, BelongsToSchool, HasFactory;

    protected $table = 'fee_schedule_lines';

    /**
     * The class it prices, when it prices one (null: every class).
     *
     * @return BelongsTo<SchoolClass, $this>
     */
    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => MoneyCast::class];
    }
}
