<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Contracts\ChargeCreator;
use App\Modules\Fees\Models\FeeHead;
use App\Platform\Database\Transactions;
use App\Platform\Money\Money;
use App\Platform\Tenancy\CurrentSchool;
use Carbon\CarbonImmutable;

/**
 * Fees' ChargeCreator: the ad hoc charge's own writing (AddAdHocCharge::write), under the caller's transaction, with
 * the head found by its system key and the charge keyed by its origin (`source = module`; the partial unique index
 * `fee_charges_module_origin_once` is the backstop). The origin is looked up under the student's fee enrolment locks,
 * select first, never by catching the index: a failed statement would abort the caller's transaction.
 */
final readonly class FeesChargeCreator implements ChargeCreator
{
    public function __construct(private CurrentSchool $current, private AddAdHocCharge $charges) {}

    public function add(string $studentId, string $enrolmentId, string $feeHeadKey, Money $amount, CarbonImmutable $dueOn, string $description, string $originType, string $originId): string
    {
        Transactions::requireTransaction('ChargeCreator::add()');
        $this->current->require();
        // The origin answered first, by a plain read: a retry finds its charge even once its due date has passed, its
        // head is archived or its enrolment voided, which a new charge would be refused for. write() looks again
        // under the locks, for two first calls at once.
        $headId = FeeHead::query()->where('system_key', $feeHeadKey)->value('id');
        $made = AddAdHocCharge::madeFor($originType, $originId, $studentId, is_string($headId) ? $headId : null, $amount);
        if ($made !== null) {
            return $made->id;
        }

        // In a savepoint of its own: a refusal (a FieldError, or the books') takes the charge row with it, so a
        // caller that catches it and carries on commits no charge without its journal (Review Focus 1). Under
        // Transactions::flat there is no savepoint, and the caller's transaction must roll back.
        return Transactions::run(fn (): string => $this->charges->write($studentId, $enrolmentId, FeeHead::query()->where('system_key', $feeHeadKey), $amount, $dueOn, $description, origin: ['type' => $originType, 'id' => $originId])->id);
    }
}
