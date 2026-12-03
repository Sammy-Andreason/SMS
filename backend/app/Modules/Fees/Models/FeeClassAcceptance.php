<?php

declare(strict_types=1);

namespace App\Modules\Fees\Models;

use App\Modules\Fees\Database\Factories\FeeClassAcceptanceFactory;
use App\Platform\Database\Classified;
use App\Platform\Database\DataClass;
use App\Platform\Tenancy\BelongsToSchool;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A charge priced for another class than its enrolment's (after ChangeClass, design 4.3, O9) that the accountant
 * accepted as it is (Actions\AcceptClassPrice), for the class its enrolment was in then, with a reason and who
 * accepted it. Insert-only (a Fact); several per charge and class may exist (a correction whose request was
 * rejected, then another; a class moved back to: C11 fix round 2), each request dealt with once. A correction names
 * what it posted (the difference charge, or the cancellation made at once), so a later one nets against it.
 *
 * @property string $id
 * @property string $school_id
 * @property string $fee_charge_id
 * @property string $class_id
 * @property string $reason
 * @property string $by_user_id
 * @property bool $corrected the difference was posted (CorrectClassPrice), not accepted as charged
 * @property string|null $fee_adjustment_request_id the request a cheaper price waits on (rejected: listed again)
 * @property string|null $difference_charge_id the charge a dearer correction posted
 * @property string|null $fee_charge_adjustment_id the cancellation a cheaper correction made at once
 * @property CarbonImmutable|null $months_from a cheaper correction's first month (it took the months from it to the charge's last)
 * @property-read FeeCharge $charge
 */
#[Fillable(['fee_charge_id', 'class_id', 'reason', 'by_user_id', 'corrected', 'fee_adjustment_request_id', 'difference_charge_id', 'fee_charge_adjustment_id', 'months_from'])]
#[Classified(DataClass::Fact)]
#[UseFactory(FeeClassAcceptanceFactory::class)]
class FeeClassAcceptance extends Model
{
    /** @use HasFactory<FeeClassAcceptanceFactory> */
    use BelongsToSchool, HasFactory;

    protected $table = 'fee_class_acceptances';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['corrected' => 'boolean', 'months_from' => 'immutable_date'];
    }

    /** @return BelongsTo<FeeCharge, $this> */
    public function charge(): BelongsTo
    {
        return $this->belongsTo(FeeCharge::class, 'fee_charge_id');
    }
}
