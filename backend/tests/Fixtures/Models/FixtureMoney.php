<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A row of fixture_money, to round-trip MoneyCast through real bigint columns.
 *
 * @property string $id
 * @property Money $amount
 * @property Money $paid_amount
 * @property Money|null $refund_amount
 */
#[Fillable(['amount', 'paid_amount', 'refund_amount'])]
class FixtureMoney extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_money';

    protected function casts(): array
    {
        return ['amount' => MoneyCast::class, 'paid_amount' => MoneyCast::class, 'refund_amount' => MoneyCast::class];
    }
}
