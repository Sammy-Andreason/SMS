<?php

declare(strict_types=1);

namespace App\Modules\Fees\Actions\Concerns;

use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Platform\Http\FieldError;

/**
 * What the Actions that move a concession on share (ApproveConcession, RejectConcession, EndConcession): its fee
 * enrolment locked FOR UPDATE first (the row every money Action locks first, design 5.5 step 4, so a decision never
 * crosses a dues run reading the concessions), then the concession itself FOR UPDATE, read again, and refused
 * unless it stands in $status (a second click finds it moved: $refusal).
 */
trait DecidesConcession
{
    private static function lockConcession(FeeConcession $concession, ConcessionStatus $status, FieldError $refusal): FeeConcession
    {
        FeeEnrolment::query()->whereKey($concession->fee_enrolment_id)->lockForUpdate()->firstOrFail();
        $locked = FeeConcession::query()->lockForUpdate()->findOrFail($concession->id);

        return $locked->status === $status ? $locked : throw $refusal;
    }
}
