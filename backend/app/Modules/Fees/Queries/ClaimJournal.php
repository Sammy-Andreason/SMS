<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\ClaimStatus;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\PaymentMethod;
use App\Platform\Http\FieldError;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The parent side's journal number rule (F4; P13, P14): a number is taken school-wide, in any account, by a standing
 * mBoB, MPay or bank-transfer payment (a confirmed claim through its payment), by a standing security deposit of those
 * methods (merge review I1, ruling R178: one transfer is never booked as a deposit held and a fee receipt from a
 * claim; the clerk records it on the payment form with "The same transfer" if it truly paid both) or by a waiting
 * claim. A cheque, cash, a voided payment or deposit and a rejected claim hold nothing. The clerk's own rule (per
 * receiving account, DuplicateReference) is unchanged: this one is stricter, since a parent cannot say which account
 * the money went into.
 */
final class ClaimJournal
{
    /** The methods whose journal number a claim may not repeat. */
    private const array METHODS = [PaymentMethod::Mbob, PaymentMethod::Mpay, PaymentMethod::BankTransfer];

    /**
     * The day $key was first used, in the current school: the earliest of a standing payment's bank date and a waiting
     * claim's sent day (the school's calendar day). Null when it is free. The date is all a parent is told.
     */
    public static function firstUse(string $key): ?CarbonImmutable
    {
        // The claims first (F4+F5 review minor 1): each read is its own snapshot. A confirm committing after this read
        // leaves its claim waiting here; one committing before it shows its payment to the read below. Payments first,
        // a confirm committing between the two would be missed by both.
        $sent = FeePaymentClaim::query()
            ->where('status', ClaimStatus::Waiting)
            ->where('journal_key', $key)
            ->min('sent_at');

        $paid = self::standing($key)->min('received_on');
        $held = self::deposits($key)->min('received_on');

        $days = [];
        foreach ([$paid, $held] as $day) {
            if (is_string($day)) {
                $days[] = CarbonImmutable::parse($day)->startOfDay();
            }
        }
        if (is_string($sent)) {
            $local = app(SchoolClock::class)->local(CarbonImmutable::parse($sent));
            $days[] = CarbonImmutable::parse($local->toDateString())->startOfDay();
        }

        return $days === [] ? null : min($days);
    }

    /**
     * Whether a waiting claim holds $key (the waiting claims' unique index allows one), in the current school; with
     * $sentBy, only one sent by one of those guardian records.
     *
     * @param  list<string>|null  $sentBy
     */
    public static function waiting(string $key, ?array $sentBy = null): bool
    {
        return FeePaymentClaim::query()->where('status', ClaimStatus::Waiting)->where('journal_key', $key)
            ->when($sentBy !== null, fn (Builder $claims) => $claims->whereIn('sent_by_guardian_id', $sentBy ?? []))
            ->exists();
    }

    /**
     * The clerk's side of the same rule (F6; P81, P82): the earliest standing mBoB, MPay or bank-transfer payment with
     * $key paid into an account other than $accountId, which a claim may not be confirmed over. One into $accountId
     * itself is RecordPayment's own refusal (DuplicateReference::standing), and no other claim can be waiting with $key
     * (the waiting claims' unique index). ConfirmPaymentClaim asks it under the claim's lock; the queue shows it first.
     */
    public static function standingElsewhere(string $key, string $accountId): ?FeePayment
    {
        return self::standing($key)
            ->where('deposit_account_id', '<>', $accountId)
            ->orderBy('received_on')->orderBy('id')
            ->first();
    }

    /**
     * The earliest standing mBoB, MPay or bank-transfer payment with $key, in any account, that has a line for
     * $studentId: the payment a claim for that child with that number already stands on (Phase F review I2, P105).
     * RejectPaymentClaim tells the family it is recorded, rather than to send the proof again.
     */
    public static function recordedFor(string $key, string $studentId): ?FeePayment
    {
        return self::standing($key)
            ->whereHas('lines', fn (Builder $lines) => $lines->where('student_id', $studentId))
            ->orderBy('received_on')->orderBy('id')
            ->first();
    }

    /**
     * standingElsewhere() as the refusal the clerk is shown (`bank_ref|fees.claim.journal_used_elsewhere`), naming
     * that payment's receipt and bank date (N5: the clerk's side may), or null. An account that is no id finds
     * nothing: RecordPayment refuses it on its own field. Then the earliest standing security deposit with $key, in
     * any account, the same one included (`bank_ref|fees.claim.journal_on_deposit`, naming its receipt and bank date;
     * merge review I1, R178): a claim is never confirmed over a deposit's number, since the queue has no "same
     * transfer" choice; the clerk rejects it, or records the payment on the form with that tick.
     */
    public static function usedElsewhere(string $key, string $accountId): ?FieldError
    {
        $first = Str::isUuid($accountId) ? self::standingElsewhere($key, $accountId) : null;
        if ($first !== null) {
            return new FieldError('bank_ref', 'fees.claim.journal_used_elsewhere', [
                'receipt' => $first->receipt_no,
                'date' => $first->received_on->format('j M Y'),
            ]);
        }
        $deposit = self::deposits($key)->orderBy('received_on')->orderBy('id')->first();

        return $deposit === null ? null : new FieldError('bank_ref', 'fees.claim.journal_on_deposit', [
            'receipt' => $deposit->receipt_no,
            'date' => $deposit->received_on->translatedFormat(Column::DATE_FORMAT),
        ]);
    }

    /**
     * The standing (not voided) mBoB, MPay and bank-transfer payments that hold $key, in any account.
     *
     * @return Builder<FeePayment>
     */
    private static function standing(string $key): Builder
    {
        return FeePayment::query()
            ->whereNull('voided_at')
            ->where('bank_ref_key', $key)
            ->whereIn('method', self::METHODS);
    }

    /**
     * The standing (not voided) mBoB, MPay and bank-transfer security deposits that hold $key, in any account (merge
     * review I1).
     *
     * @return Builder<FeeDeposit>
     */
    private static function deposits(string $key): Builder
    {
        return FeeDeposit::query()
            ->whereNull('voided_at')
            ->where('bank_ref_key', $key)
            ->whereIn('method', self::METHODS);
    }
}
