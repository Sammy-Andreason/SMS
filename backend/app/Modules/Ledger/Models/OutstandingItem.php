<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Models;

use App\Modules\Ledger\Database\Factories\OutstandingItemFactory;
use App\Modules\Ledger\OutstandingDirection;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A cheque written and not yet presented, or a deposit not yet credited, at switch-over (Phase F review I-3): one item
 * of an OutstandingList, insert-only. Its id is its journal's source id, (SOURCE_TYPE, id, `posted`); its reference is
 * how the matcher meets the statement line it presents as (Support\LedgerSourceReferences).
 *
 * @property string $id
 * @property string $school_id
 * @property string $outstanding_list_id
 * @property int $line_no
 * @property CarbonImmutable $item_date
 * @property string|null $reference
 * @property string $description
 * @property OutstandingDirection $direction
 * @property Money $amount
 */
#[Fillable(['outstanding_list_id', 'line_no', 'item_date', 'reference', 'description', 'direction', 'amount'])]
#[Classified(DataClass::Fact)]
#[UseFactory(OutstandingItemFactory::class)]
class OutstandingItem extends Model
{
    /** @use HasFactory<OutstandingItemFactory> */
    use BelongsToSchool, HasFactory;

    /** The source type of an item's journal, and its event: (SOURCE_TYPE, id, `posted`). */
    public const string SOURCE_TYPE = 'ledger.outstanding_item';

    protected $table = 'ledger_outstanding_items';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['item_date' => 'immutable_date', 'direction' => OutstandingDirection::class, 'amount' => MoneyCast::class];
    }
}
