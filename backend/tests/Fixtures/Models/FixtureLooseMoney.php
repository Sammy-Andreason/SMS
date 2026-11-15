<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Money\MoneyCast;
use App\Platform\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/**
 * The canary: a frozen Fact whose amount its freeze leaves changeable.
 *
 * @property string $id
 */
#[Classified(DataClass::Fact)]
class FixtureLooseMoney extends Model
{
    use BelongsToSchool;

    protected $table = 'fixture_loose_money';

    protected function casts(): array
    {
        return ['amount' => MoneyCast::class];
    }
}
