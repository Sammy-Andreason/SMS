<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeChargeReissueFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A charge a re-issue dealt with for a return (table `fee_charge_reissues`, owner decision D1, option C; D1 review I1
 * and M1): ReissueCancelledMonths writes one for every charge whose settlement's marks it reversed, with the month the
 * student came back, whether or not it cancelled the months away again. So the Away list never offers that charge for
 * that return (Queries\LeaverCharges::awayCharges()): the family owes what the re-issue left (option C). That no fees
 * once paid turn into credit is LeaverSettlement::away()'s own rule (fees F1: money released to advance and still held
 * counts as paid), not this record's. Insert-only
 * (a Fact), so not Auditable: the re-issue's `fees.leaver.reissued` audit event is its record.
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_charge_id
 * @property CarbonImmutable $back_month
 */
#[Fillable(['fee_charge_id', 'back_month'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeeChargeReissueFactory::class)]
class FeeChargeReissue extends Model
{
    /** @use HasFactory<FeeChargeReissueFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_charge_reissues';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['back_month' => 'immutable_date'];
    }
}
