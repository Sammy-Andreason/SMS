<?php

declare(strict_types=1);

namespace App\Modules\Payables\Models;

use App\Modules\Payables\Database\Factories\BillLineFactory;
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
 * One line of a supplier's bill (plan E2a, M8; Draft): an account it is charged to (an expense, or equipment), what
 * it was for and a positive amount. Rewritten by SaveBill while its bill is a draft, held as it is after
 * (BillTriggers); the lines add up to the bill (linesSumTo). Its bill's audit and journal are its record.
 *
 * @property string $id
 * @property string $school_id
 * @property string $bill_id
 * @property int $line_no
 * @property string $expense_account_id
 * @property string $description
 * @property Money $amount
 */
#[Fillable(['bill_id', 'line_no', 'expense_account_id', 'description', 'amount'])]
#[Classified(DataClass::Draft)]
#[UseFactory(BillLineFactory::class)]
class BillLine extends Model
{
    /** @use HasFactory<BillLineFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'bill_lines';

    /** @return BelongsTo<Bill, $this> */
    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['line_no' => 'integer', 'amount' => MoneyCast::class];
    }
}
