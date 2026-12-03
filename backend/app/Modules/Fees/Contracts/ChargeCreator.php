<?php

declare(strict_types=1);

namespace App\Modules\Fees\Contracts;

use App\Platform\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Another module adds a charge to a student's dues (design 2.2, 4.2; ARCHITECTURE 1.4): admissions, enrichment,
 * library fines (Stage 5; no caller in this plan). Bound by Fees (Support\FeesChargeCreator).
 */
interface ChargeCreator
{
    /**
     * Adds a charge (`source = module`) for $studentId on $enrolmentId under the live fee head whose system key is
     * $feeHeadKey (a key the school cannot change; never FeeHead::OPENING_BALANCE), issued today and due $dueOn,
     * posted (P1), with the student's advance applied to it (D16); returns its id. Idempotent on ($originType,
     * $originId): called again for the same origin, it returns the charge already made and adds nothing (one made for
     * another student, head or amount is a LogicException: the caller would believe it charged what it did not). It must be
     * called inside the caller's own transaction (Platform\Database\NotInTransaction otherwise), so the caller's
     * document and the charge commit together; it takes the student's fee locks (design 5.5 steps 0 to 7), so the
     * caller holds none of the later steps' locks yet. Refused as the ad hoc charge is (a FieldError: `fee_head_id`,
     * `amount`, `due_on`, `description`, `student_id`, `enrolment_id`; the books' `entry_date`, `form`). It writes in a
     * savepoint of its own, so a refusal leaves nothing of the charge in the caller's transaction; under
     * Transactions::flat there is none, and any exception from add() must roll the caller's transaction back.
     */
    public function add(string $studentId, string $enrolmentId, string $feeHeadKey, Money $amount, CarbonImmutable $dueOn, string $description, string $originType, string $originId): string;
}
