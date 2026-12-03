<?php

declare(strict_types=1);

namespace App\Modules\Fees\Queries;

use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\People\Models\Student;
use App\Platform\Money\Money;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * A student's fee statement (design 8.1; C12): every fee row of the student's, in the order of the days their journals
 * were posted on, with a running balance of what they owe less what they hold in advance, ending with the tie-out to
 * the books: the closing balance beside `PartyBalances::balance('fees.receivable', student)` less the advance balance,
 * both as of the statement's last day, and the difference, which must be nothing.
 *
 * Each row is dated as its journal is, so the statement to any day ties to the books as of that day: a charge on its
 * issue day (P1), a concession, cancellation or write-off and an adjustment's reversal on its `effective_on` (P3, P4,
 * P5, and their reversals: ReverseAdjustment posts on that day), a payment's line on the payment's `entry_date` (P6:
 * the whole line, whether on charges or in advance), a payment's void and a paid refund's void on the day their
 * reversal was posted (the original's day while its month was open, else the day voided: read from the books,
 * SourceJournals::entryDates, since the payment and the refund keep no such day), and a refund paid on `paid_on` (P10,
 * carry 1: the as-of advance uses the day it was paid). Advance applied (P8) and an allocation released (P9) move money
 * between what is owed and what is held, so they are no rows. A refund asked for or approved and not yet paid holds
 * advance but moves nothing: a memo row on the day it was asked for. A balance can be negative on a day in between
 * (a split reversal, a backdated payment): it is shown as it is (carry 2).
 *
 * Reads only the student's own rows, in a fixed number of statements (carry 9). With no last day it stops at today
 * (review M9: as the PDF says). Refunds asked for or approved are read as they stand today, so a statement to a past
 * day shows the books' advance alone, without the line of what was free to use then (review M3). Where the books give
 * no reversal day for a void, the day voided is used and a warning logged (review M10): the tie-out then says so.
 */
final class StudentStatement
{
    public static function for(Student $student, ?CarbonImmutable $from, ?CarbonImmutable $to): Statement
    {
        $clock = app(SchoolClock::class);
        $today = CalendarDay::of($clock->today());
        $from = CalendarDay::orNull($from);
        $to = CalendarDay::orNull($to) ?? $today;

        $entries = [];
        $charges = FeeCharge::query()->where('student_id', $student->id)->get(['id', 'description', 'amount', 'issued_on'])->keyBy('id');
        foreach ($charges as $charge) {
            $entries[] = StatementEntry::debit($charge->issued_on, 'charge', $charge->description, null, $charge->amount, $charge->id);
        }

        $adjustments = FeeChargeAdjustment::query()->whereIn('fee_charge_id', FeeCharge::query()->select('id')->where('student_id', $student->id))
            ->get(['id', 'fee_charge_id', 'kind', 'amount', 'effective_on', 'reverses_adjustment_id']);
        $kinds = $adjustments->pluck('kind', 'id');
        foreach ($adjustments as $adjustment) {
            $charge = (string) $charges->get($adjustment->fee_charge_id)?->description;
            if ($adjustment->reverses_adjustment_id === null) {
                $entries[] = StatementEntry::credit($adjustment->effective_on, $adjustment->kind->value, (string) __('fees.statement.row.'.$adjustment->kind->value, ['charge' => $charge]), null, $adjustment->amount, $adjustment->id);
            } else {
                $reversed = $kinds->get($adjustment->reverses_adjustment_id);
                $entries[] = StatementEntry::debit($adjustment->effective_on, 'adjustment_reversed', (string) __('fees.statement.row.adjustment_reversed', ['kind' => $reversed instanceof AdjustmentKind ? __('fees.statement.kind.'.$reversed->value) : '', 'charge' => $charge]), null, $adjustment->amount, $adjustment->id);
            }
        }

        $lines = FeePaymentLine::query()->where('student_id', $student->id)->with('payment:id,receipt_no,entry_date,voided_at')->get(['id', 'fee_payment_id', 'amount']);
        $voided = array_values($lines->filter(fn (FeePaymentLine $line): bool => $line->payment->voided_at !== null)->map(fn (FeePaymentLine $line): string => $line->fee_payment_id)->unique()->all());
        $voidDays = $voided === [] ? [] : app(SourceJournals::class)->entryDates(PaymentRecorded::SOURCE_TYPE, $voided, 'voided');
        foreach ($lines as $line) {
            $payment = $line->payment;
            $entries[] = StatementEntry::credit($payment->entry_date, 'payment', (string) __('fees.statement.row.payment', ['receipt' => $payment->receipt_no]), $payment->receipt_no, $line->amount, $line->id);
            if ($payment->voided_at !== null) {
                $entries[] = StatementEntry::debit($voidDays[$payment->id] ?? self::voidedOn(PaymentRecorded::SOURCE_TYPE, $payment->id, $payment->voided_at), 'payment_voided', (string) __('fees.statement.row.payment_voided', ['receipt' => $payment->receipt_no]), $payment->receipt_no, $line->amount, $line->id);
            }
        }

        $refunds = FeeRefund::query()->where('student_id', $student->id)->get(['id', 'amount', 'status', 'voucher_no', 'paid_on', 'submitted_at', 'voided_at']);
        $voidedPaid = array_values(array_map(strval(...), $refunds->filter(fn (FeeRefund $refund): bool => $refund->status === RefundStatus::Void && $refund->paid_on !== null)->modelKeys()));
        $refundVoidDays = $voidedPaid === [] ? [] : app(SourceJournals::class)->entryDates(RefundPaid::SOURCE_TYPE, $voidedPaid, 'voided');
        $held = Money::zero();
        foreach ($refunds as $refund) {
            if ($refund->paid_on !== null) {
                $entries[] = StatementEntry::debit($refund->paid_on, 'refund_paid', (string) __('fees.statement.row.refund_paid', ['voucher' => (string) $refund->voucher_no]), $refund->voucher_no, $refund->amount, $refund->id);
                if ($refund->status === RefundStatus::Void) {
                    $entries[] = StatementEntry::credit($refundVoidDays[$refund->id] ?? self::voidedOn(RefundPaid::SOURCE_TYPE, $refund->id, $refund->voided_at ?? $clock->now()), 'refund_voided', (string) __('fees.statement.row.refund_voided', ['voucher' => (string) $refund->voucher_no]), $refund->voucher_no, $refund->amount, $refund->id);
                }
            } elseif (in_array($refund->status, [RefundStatus::Submitted, RefundStatus::Approved], true)) {
                $day = $clock->local($refund->submitted_at ?? $clock->now());
                $entries[] = StatementEntry::memo($day, 'refund_held', (string) __('fees.statement.row.refund_held.'.$refund->status->value, ['amount' => $refund->amount->format()]), $refund->id);
                $held = CalendarDay::of($day)->greaterThan($to) ? $held : $held->plus($refund->amount);
            }
        }

        usort($entries, fn (StatementEntry $a, StatementEntry $b): int => $a->sortKey <=> $b->sortKey);

        $opening = Money::zero();
        $balance = Money::zero();
        $rows = [];
        foreach ($entries as $entry) {
            if ($entry->on->greaterThan($to)) {
                continue;
            }
            $balance = $balance->plus($entry->debit)->minusAllowingNegative($entry->credit);
            if ($from !== null && $entry->on->lessThan($from)) {
                $opening = $balance;

                continue;
            }
            $rows[] = new StatementRow($entry->on, $entry->kind, $entry->description, $entry->reference, $entry->debit, $entry->credit, $balance, $entry->memo);
        }

        $books = app(PartyBalances::class);
        $receivable = $books->balance(ChargeIssued::RECEIVABLE, PartyKind::Student, $student->id, $to);
        $advance = $books->balance(PaymentRecorded::ADVANCE, PartyKind::Student, $student->id, $to);
        $ledger = $receivable->minusAllowingNegative($advance);
        // Refunds are read as they stand today: to a past day, the books' advance is shown alone (review M3).
        $current = ! $to->lessThan($today);

        return new Statement($student, $from, $to, $opening, $rows, $balance, $receivable, $advance, $ledger, $balance->minusAllowingNegative($ledger),
            $current ? $held : null, $current ? $advance->minusAllowingNegative($held) : null);
    }

    /** The day a void is dated when the books give no reversal day for it: the day voided, with a warning (review M10). */
    private static function voidedOn(string $sourceType, string $id, CarbonImmutable $voidedAt): CarbonImmutable
    {
        Log::warning('The fee statement found no reversal journal for a void; it is dated the day voided, and the tie-out will differ.', ['source_type' => $sourceType, 'source_id' => $id]);

        return app(SchoolClock::class)->local($voidedAt);
    }
}
