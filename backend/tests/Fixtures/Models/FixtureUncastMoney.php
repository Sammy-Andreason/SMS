<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** The canary of the money casts guard rail: fixture_money read with only `amount` cast, so two amounts are bare ints. */
class FixtureUncastMoney extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_money';

    protected function casts(): array
    {
        return ['amount' => MoneyCast::class, 'paid_amount' => 'integer'];
    }
}
