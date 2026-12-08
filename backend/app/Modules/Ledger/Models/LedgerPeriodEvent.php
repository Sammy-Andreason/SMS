<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\LedgerPeriodEventFactory;
use App\Modules\Ledger\PeriodAction;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A month closed or reopened, by whom and when, and the warnings a close was passed over with their reasons (insert-only;
 * ClosePeriod and ReopenPeriod write it).
 *
 * @property string $id
 * @property string $school_id
 * @property string $fiscal_period_id
 * @property PeriodAction $action
 * @property string|null $reason
 * @property string $by_user_id
 * @property Carbon $at
 * @property array<string, string>|null $overrides the warnings a close passed over, check name => reason
 */
#[Fillable(['fiscal_period_id', 'action', 'reason', 'by_user_id', 'at', 'overrides'])]
#[Classified(DataClass::Fact)]
#[UseFactory(LedgerPeriodEventFactory::class)]
class LedgerPeriodEvent extends Model
{
    /** @use HasFactory<LedgerPeriodEventFactory> */
    use BelongsToSchool, HasFactory;

    /** `at` keeps microseconds (ledger:verify orders postings against closes by it). */
    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['action' => PeriodAction::class, 'at' => 'datetime', 'overrides' => 'array'];
    }
}
