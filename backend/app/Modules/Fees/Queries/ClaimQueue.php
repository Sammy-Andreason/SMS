<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Models\FeePaymentClaim;
use Illuminate\Database\Eloquent\Builder;

/**
 * The payment proof queue (F6): the claims waiting for accounts, oldest sent first, and those checked, newest checked
 * first, each with its child (and the child's section now), its sender and its payment loaded.
 */
final class ClaimQueue
{
    private const array WITH = ['student.currentEnrolment.currentPlacement.section.schoolClass', 'sentBy', 'payment', 'recordedPayment'];

    /** @return Builder<FeePaymentClaim> */
    public static function waiting(): Builder
    {
        return FeePaymentClaim::query()->with(self::WITH)
            ->where('status', ClaimStatus::Waiting)
            ->orderBy('sent_at')->orderBy('id');
    }

    /** @return Builder<FeePaymentClaim> */
    public static function checked(ClaimStatus $status): Builder
    {
        return FeePaymentClaim::query()->with(self::WITH)
            ->where('status', $status)
            ->orderByDesc('checked_at')->orderByDesc('id');
    }

    /** How many claims wait (the home card). */
    public static function waitingCount(): int
    {
        return FeePaymentClaim::query()->where('status', ClaimStatus::Waiting)->count();
    }
}
