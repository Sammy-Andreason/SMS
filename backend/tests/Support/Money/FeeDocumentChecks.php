<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Fees\Actions\MarkRefundPaid;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\ReverseAdjustment;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\Actions\VoidDepositRelease;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\DepositKind;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\AdjustmentJournal;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\AllocationReleased;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Fees\Queries\ReceiptRegister;
use App\Modules\Fees\RefundStatus;
use App\Modules\Fees\Support\DepositNumbers;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Platform\Numbering\NumberFormat;
use App\Platform\Numbering\Numbering;
use App\Platform\Settings\Settings;

/**
 * Two properties of design 10.2 the money harness checks from the fee rows themselves, not from its own record of
 * what it did: 5, every fee document has exactly one journal per event and every journal of a Fees source type its
 * document (read through the Ledger's SourceJournals::counts(), per source type); and 6, the receipt numbers have no
 * gaps (the receipt register's counts: nothing missing, duplicated or unread, in every year), nor the opening credits'
 * and the refund vouchers' and the security deposit receipts' (each year's numbers 1 to what its counter handed out,
 * each once). The current school's.
 */
final class FeeDocumentChecks
{
    /** @return list<string> */
    public static function problems(): array
    {
        return [...self::journalProblems(), ...self::numberProblems()];
    }

    /**
     * Each Fees source type's journals against the journals its documents should have: a document with a journal
     * missing, one too many or of an event it has no reason for, and a journal with no document, are each a finding.
     *
     * @return list<string>
     */
    public static function journalProblems(): array
    {
        $problems = [];
        foreach (self::expected() as $sourceType => $documents) {
            $posted = app(SourceJournals::class)->counts($sourceType);
            foreach ($posted as $id => $events) {
                if (! array_key_exists($id, $documents)) {
                    $problems[] = "A journal of {$sourceType} {$id} has no document.";
                }
            }
            foreach ($documents as $id => $shapes) {
                $events = $posted[$id] ?? [];
                ksort($events);
                if (! in_array($events, $shapes, true)) {
                    $problems[] = "{$sourceType} {$id} has the journals ".json_encode($events).', not '.implode(' or ', array_map(json_encode(...), $shapes)).'.';
                }
            }
        }

        return $problems;
    }

    /**
     * The journals each fee document may have, by source type and id: a list of the event counts it may show (each
     * sorted by event), one shape but for a releasing row of a voided payment's line (made by the void, posting
     * nothing; or made while the payment stood, P9 and its reversal: the rows do not tell the two apart).
     *
     * @return array<string, array<string, list<array<string, int>>>>
     */
    private static function expected(): array
    {
        // An event and, when $reversed, its reversal: the events sorted, as counts() is compared.
        $events = function (string $event, ?string $reversal = null): array {
            $events = $reversal === null ? [$event => 1] : [$event => 1, $reversal => 1];
            ksort($events);

            return $events;
        };

        $charges = [];
        foreach (FeeCharge::query()->get(['id']) as $charge) {
            $charges[$charge->id] = [$events(ChargeIssued::EVENT)];
        }

        $adjustments = [];
        $rows = FeeChargeAdjustment::query()->get(['id', 'reverses_adjustment_id']);
        $reversed = [];
        foreach ($rows as $row) {
            if ($row->reverses_adjustment_id !== null) {
                $reversed[$row->reverses_adjustment_id] = true;
            }
        }
        foreach ($rows->whereNull('reverses_adjustment_id') as $adjustment) {
            // A reversing row posts nothing of its own: the reversal of its original's journal is keyed by the original.
            // Every other kind posts one `applied` journal: P3 to P5, and P23 for a plan discount (pilot plan F2.2).
            $adjustments[$adjustment->id] = [$events(AdjustmentJournal::EVENT, isset($reversed[$adjustment->id]) ? ReverseAdjustment::EVENT : null)];
        }

        $payments = [];
        $voidedPayments = [];
        foreach (FeePayment::query()->get(['id', 'voided_at']) as $payment) {
            $voidedPayments[$payment->id] = $payment->voided_at !== null;
            $payments[$payment->id] = [$events(PaymentRecorded::EVENT, $voidedPayments[$payment->id] ? VoidPayment::EVENT : null)];
        }

        $allocations = [];
        foreach (FeeAllocation::query()->where('at_receipt', false)->with('line:id,fee_payment_id')->get(['id', 'fee_payment_line_id', 'releases_allocation_id']) as $allocation) {
            $paymentVoided = $voidedPayments[$allocation->line->fee_payment_id] ?? false;
            $allocations[$allocation->id] = match (true) {
                $allocation->releases_allocation_id === null => [$events(AdvanceApplied::EVENT, $paymentVoided ? VoidPayment::EVENT : null)],
                $paymentVoided => [[], $events(AllocationReleased::EVENT, VoidPayment::EVENT)],
                default => [$events(AllocationReleased::EVENT)],
            };
        }

        $refunds = [];
        foreach (FeeRefund::query()->get(['id', 'status', 'paid_on']) as $refund) {
            $refunds[$refund->id] = match (true) {
                $refund->status === RefundStatus::Paid => [$events(RefundPaid::EVENT)],
                $refund->status === RefundStatus::Void && $refund->paid_on !== null => [$events(RefundPaid::EVENT, VoidRefund::EVENT)],
                default => [[]],
            };
        }

        // A security deposit (pilot plan B2.2a): its P24 journal (an opening deposit's P25, keyed alike, B2.3), and a
        // voided one's reversal (B2.2b).
        $deposits = [];
        foreach (FeeDeposit::query()->get(['id', 'voided_at']) as $deposit) {
            $deposits[$deposit->id] = [$events(DepositReceived::EVENT, $deposit->voided_at !== null ? VoidDeposit::EVENT : null)];
        }

        // A release of a deposit (pilot plan B2.4b, B2.5): its damages part's P21 once approved, its refund's P20 once
        // paid; a void reverses what had posted, each under its own event (`kept_voided`, `refund_voided`). A void
        // release's shape follows what had posted (its entry date, its paid day), not its status. Its fees part's P22 is
        // the payment's record, above.
        $releases = [];
        foreach (FeeDepositRelease::query()->get(['id', 'status', 'damages_amount', 'entry_date', 'paid_on']) as $release) {
            $void = $release->status === DepositReleaseStatus::Void;
            $shape = [];
            if ($release->entry_date !== null && $release->damages_amount->isPositive()) {
                $shape += $events(DepositKept::EVENT, $void ? VoidDepositRelease::KEPT_VOIDED : null);
            }
            if ($release->paid_on !== null) {
                $shape += $events(DepositRefundPaid::EVENT, $void ? VoidDepositRelease::REFUND_VOIDED : null);
            }
            ksort($shape);
            $releases[$release->id] = [$shape];
        }

        return [
            ChargeIssued::SOURCE_TYPE => $charges,
            DepositReceived::SOURCE_TYPE => $deposits,
            DepositKept::SOURCE_TYPE => $releases,
            AdjustmentJournal::SOURCE_TYPE => $adjustments,
            PaymentRecorded::SOURCE_TYPE => $payments,
            AdvanceApplied::SOURCE_TYPE => $allocations,
            RefundPaid::SOURCE_TYPE => $refunds,
        ];
    }

    /**
     * The receipt register of every year proves whole (nothing missing, duplicated or unread); the opening documents
     * (credits and deposits, one counter), the refund vouchers and the deposit receipts have as many numbers as their
     * counters handed out, none twice.
     *
     * @return list<string>
     */
    public static function numberProblems(): array
    {
        $problems = [];
        foreach (ReceiptRegister::years() as $name) {
            $year = ReceiptRegister::year($name);
            if ($year === null) {
                continue;
            }
            $counts = ReceiptRegister::counts($year);
            if ($counts['missing'] !== 0 || $counts['duplicated'] !== 0 || $counts['unread'] !== 0) {
                $problems[] = "The receipts of {$name} are not whole: ".json_encode($counts).'.';
            }
        }

        // The opening counter numbers the opening credits and the opening deposits together (pilot plan B2.3); opening
        // charges take no number of their own.
        $opening = [
            ...FeePayment::query()->where('method', PaymentMethod::Opening)->pluck('receipt_no')->all(),
            ...FeeDeposit::query()->where('kind', DepositKind::Opening)->pluck('receipt_no')->all(),
        ];
        $problems = [...$problems, ...self::counted('opening document', RecordOpeningCredit::COUNTER, RecordOpeningCredit::FORMAT, $opening)];
        // One RF- counter numbers the fee refunds and the deposit releases' refunds together (pilot plan B2.5).
        $vouchers = [
            ...FeeRefund::query()->whereNotNull('voucher_no')->pluck('voucher_no')->all(),
            ...FeeDepositRelease::query()->whereNotNull('refund_no')->pluck('refund_no')->all(),
        ];

        $problems = [...$problems, ...self::counted('refund voucher', MarkRefundPaid::COUNTER, MarkRefundPaid::FORMAT, $vouchers)];
        // The deposit counter numbers the deposits received and the payments from the deposit together (pilot plan
        // B2.4a); the receipt register leaves the latter out.
        $deposits = [
            ...FeeDeposit::query()->where('kind', DepositKind::Received)->pluck('receipt_no')->all(),
            ...FeePayment::query()->where('method', PaymentMethod::Deposit)->pluck('receipt_no')->all(),
        ];

        return [...$problems, ...self::counted('deposit receipt', DepositNumbers::COUNTER, DepositNumbers::FORMAT, $deposits)];
    }

    /**
     * Each year's $numbers, read by the school's pattern ($formatKey) with that year filled in, must be 1 to what
     * $counter handed out in it, each once (review N4: a count summed across the years would let a number of the
     * wrong year through); a number no year's pattern reads is a finding too.
     *
     * @param  array<array-key, mixed>  $numbers
     * @return list<string>
     */
    public static function counted(string $what, string $counter, string $formatKey, array $numbers): array
    {
        $numbering = app(Numbering::class);
        $format = app(Settings::class)->string($formatKey);
        $unread = array_values(array_map(strval(...), array_filter($numbers, is_string(...))));
        $problems = [];
        foreach ($numbering->scopes($counter) as $scope) {
            $pattern = "\x01".NumberFormat::sequencePattern($format, ['FY' => $scope])."\x01";
            $read = [];
            foreach ($unread as $index => $number) {
                if (preg_match($pattern, $number, $match) === 1) {
                    $read[] = (int) $match[1];
                    unset($unread[$index]);
                }
            }
            sort($read);
            $issued = $numbering->issued($counter, $scope);
            if ($read !== ($issued === 0 ? [] : range(1, $issued))) {
                $problems[] = "The {$what} numbers of {$scope} read ".json_encode($read).", not 1 to {$issued}.";
            }
        }
        foreach ($unread as $number) {
            $problems[] = "The {$what} number {$number} is in no year its counter numbered.";
        }

        return $problems;
    }
}
