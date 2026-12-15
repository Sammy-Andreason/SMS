<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;

/** The payment claim tests' fixtures (PaymentClaimTest, ConfirmPaymentClaimTest, RejectPaymentClaimTest). */
final class FeeClaims
{
    /** A guardian named $name linked now to $child: the primary when $child has no guardian yet. */
    public static function guardian(string $name, Student $child, ?string $email = null): Guardian
    {
        $guardian = Guardian::factory()->create(['name' => $name, 'email' => $email]);
        GuardianStudent::factory()->create(['guardian_id' => $guardian->id, 'student_id' => $child->id, 'is_primary' => ! GuardianStudent::query()->where('student_id', $child->id)->exists()]);

        return $guardian;
    }
}
