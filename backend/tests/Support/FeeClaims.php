<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Database\Factories\LedgerAccountFactory;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\GuardianStudent;
use App\Modules\People\Models\Student;
use App\Platform\Database\ConstraintMode;
use App\Platform\Tenancy\Models\School;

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

    /**
     * In another, new school: a standing mBoB payment into its bank paid on 1 November 2026, and a waiting claim, both
     * with journal number $key. The current school is left as it was.
     */
    public static function takenInAnotherSchool(string $key): School
    {
        $theirs = School::factory()->create();
        inSchool($theirs, function () use ($key): void {
            $payment = FeePayment::factory()->create([
                'method' => PaymentMethod::Mbob, 'bank_ref' => $key, 'bank_ref_key' => $key, 'received_on' => '2026-11-01', 'entry_date' => '2026-11-01',
                'deposit_account_id' => LedgerAccountFactory::new()->createOne(['type' => AccountType::Asset, 'money_kind' => MoneyKind::Bank])->id,
            ]);
            // A payment stands with its lines (the deferred lines-sum constraint).
            FeePaymentLine::factory()->create(['fee_payment_id' => $payment->id]);
            FeePaymentClaim::factory()->create(['journal_number' => $key, 'journal_key' => $key]);
            // Checked now, inside that school: a later check from this school would not see its rows (RLS).
            ConstraintMode::checkAll();
        });

        return $theirs;
    }
}
