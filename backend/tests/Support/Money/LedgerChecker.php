<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Banking\Actions\VoidBankAdjustment;
use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeeScheduleLine;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\ScheduleStatus;
use App\Modules\Ledger\Contracts\AccountTotals;
use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\SourceJournals;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\OutstandingDirection;
use App\Modules\Ledger\Verify\LedgerVerifier;
use App\Modules\Payables\Actions\PayBills;
use App\Modules\Payables\Actions\RecordPettyCashVoucher;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\Actions\VoidBillPayment;
use App\Modules\Payables\Actions\VoidPettyCashVoucher;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\BillPaymentAllocation;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\Models\Supplier;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Modules\Payables\Queries\BillReads;
use App\Platform\Database\ConstraintMode;
use App\Platform\Money\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The checker after every step of the money property harness (design 10.2): the same LedgerVerifier as ledger:verify
 * (for $month, or the whole school), after the deferred checks a commit would run. The properties of 10.2 that apply
 * to what exists: 1 (debits equal credits, every journal balances); 2 (Fees receivable per student equals the
 * student's outstanding charges: Fees' own check, run by the verifier, and the run's own record of what each owes,
 * RunSubledger); 3 (Fees received in advance per student equals their unallocated payment money less refunds paid:
 * Fees' own check); 5 (every fee document has exactly one journal per event and every journal its document, read
 * from the fee rows through SourceJournals::counts(): FeeDocumentChecks; and the journals per source type, document
 * and event are the run's expected ones, and no other); 6 (no gap in journal numbers, the verifier's; nor in receipt,
 * opening credit and refund voucher numbers, FeeDocumentChecks); 7 (no journal posted into a month closed at the
 * time); 8 (a replay changes nothing) is MoneyProperty's. 4 (accounts payable per supplier equals what its bills owe:
 * Payables' own check, run by the verifier, E2b), and 5 for the bills, the bill payments (payablesProblems, E3), the
 * petty cash vouchers (E4, with the floats never below nothing: Review Focus 8), and Banking's transfers and
 * adjustments (bankingProblems, F1); 6 for the payment and petty cash vouchers, and no over-matched line (G5).
 */
final class LedgerChecker
{
    /** @return list<string> */
    public static function problems(MoneyProperty $run, ?FiscalPeriod $month = null): array
    {
        try {
            ConstraintMode::checkAll();
        } catch (QueryException $e) {
            return ['A deferred check fails: '.$e->getMessage()];
        }

        $problems = app(LedgerVerifier::class)->run($month)->lines();

        // Every journal of the school, of any source type: one an operation did not expect (a module posting on the
        // side) is a finding too.
        $posted = [];
        foreach (DB::select('select source_type, source_id, source_event, count(*) as journals from journals group by source_type, source_id, source_event') as $row) {
            /** @var object{source_type: string, source_id: string, source_event: string, journals: int} $row */
            $posted["{$row->source_type} {$row->source_id} {$row->source_event}"] = $row->journals;
        }
        ksort($posted);
        $expected = $run->expectedJournals;
        ksort($expected);
        if ($posted !== $expected) {
            $problems[] = 'The journals per document and event are '.json_encode($posted).', not '.json_encode($expected).'.';
        }

        return [...$problems, ...FeeDocumentChecks::problems(), ...self::chargeProblems(), ...self::planDiscountProblems(), ...self::openingProblems(), ...self::outstandingProblems(), ...self::payablesProblems(), ...self::bankingProblems(), ...self::matchProblems()];
    }

    /**
     * The ledger's opening journal (L4, review minor): at most one in force (posted and not reversed), each it and its
     * reversal dated the switch-over date, and none with a line on a control account.
     *
     * @return list<string>
     */
    private static function openingProblems(): array
    {
        $problems = [];
        $inForce = DB::scalar("select count(*) from journals j where j.source_type = 'ledger.opening' and j.kind = 'opening'
            and not exists (select 1 from journals r where r.reverses_journal_id = j.id)");
        if (! is_int($inForce) || $inForce > 1) {
            $problems[] = 'More than one opening journal is in force.';
        }
        $switchOver = app(BooksSetup::class)->switchOverDate()?->toDateString();
        foreach (DB::select("select journal_no, entry_date::text as entry_date from journals where source_type = 'ledger.opening' and entry_date <> ?::date", [$switchOver]) as $row) {
            /** @var object{journal_no: string, entry_date: string} $row */
            $problems[] = "Opening journal {$row->journal_no} is dated {$row->entry_date}, not the switch-over date.";
        }
        foreach (DB::select("select distinct j.journal_no from journals j join journal_lines l on l.journal_id = j.id join ledger_accounts a on a.id = l.account_id
            where j.source_type = 'ledger.opening' and a.is_control") as $row) {
            /** @var object{journal_no: string} $row */
            $problems[] = "Opening journal {$row->journal_no} has a line on a control account.";
        }

        return $problems;
    }

    /**
     * The bank's outstanding items at switch-over (Phase F review I-3): every journal a list posted is dated the
     * switch-over date and is reversed exactly when the list is voided; a list's journals put nothing on the bank or
     * on 3900 between them; and a standing list ties: its statement balance, less the items out, plus the items in, is
     * its bank's typed opening figure (SaveOpeningFigures keeps that figure while it stands).
     *
     * @return list<string>
     */
    private static function outstandingProblems(): array
    {
        $problems = [];
        $switchOver = app(BooksSetup::class)->switchOverDate()?->toDateString();
        foreach (OutstandingList::query()->with('items')->orderBy('id')->get() as $list) {
            $sources = [[OutstandingList::SOURCE_TYPE, $list->id], ...$list->items->map(fn (OutstandingItem $item): array => [OutstandingItem::SOURCE_TYPE, $item->id])->all()];
            $net = Money::zero();
            foreach ($list->items as $item) {
                $net = $item->direction === OutstandingDirection::In ? $net->plus($item->amount) : $net->minusAllowingNegative($item->amount);
            }
            $bank = 0;
            $equity = 0;
            foreach ($sources as [$type, $id]) {
                $journals = DB::select('select j.source_event, j.kind, j.entry_date::text as entry_date, sum(case when l.account_id = ? then l.debit_amount - l.credit_amount else 0 end)::bigint as bank,
                    sum(case when l.account_id <> ? then l.debit_amount - l.credit_amount else 0 end)::bigint as other
                    from journals j join journal_lines l on l.journal_id = j.id where j.source_type = ? and j.source_id = ? group by j.id, j.source_event, j.kind, j.entry_date', [$list->account_id, $list->account_id, $type, $id]);
                $events = [];
                foreach ($journals as $journal) {
                    /** @var object{source_event: string, kind: string, entry_date: string, bank: int, other: int} $journal */
                    $events[] = $journal->source_event;
                    if ($journal->source_event === 'posted') {
                        // Each item a normal journal with its bank line on its own side; the net back an opening one
                        // (Phase F waves A+B re-review m2: a net back posted as normal would be an uncleared entry).
                        $item = $type === OutstandingItem::SOURCE_TYPE ? $list->items->firstWhere('id', $id) : null;
                        $kind = $item === null ? 'opening' : 'normal';
                        if ($journal->kind !== $kind) {
                            $problems[] = "Outstanding list {$list->id}'s {$type} {$id} journal is of kind {$journal->kind}, not {$kind}.";
                        }
                        if ($item !== null && ($journal->bank > 0) !== ($item->direction === OutstandingDirection::In)) {
                            $problems[] = "Outstanding item {$id}'s bank line is not on its own side.";
                        }
                    }
                    $bank += $journal->bank;
                    $equity += $journal->other;
                    if ($journal->entry_date !== $switchOver) {
                        $problems[] = "Outstanding list {$list->id}'s {$type} journal is dated {$journal->entry_date}, not the switch-over date.";
                    }
                }
                sort($events);
                $posts = $type === OutstandingItem::SOURCE_TYPE || ! $net->isZero();
                $expected = ! $posts ? [] : ($list->voided_at === null ? ['posted'] : ['posted', 'voided']);
                if ($events !== $expected) {
                    $problems[] = "Outstanding list {$list->id}'s {$type} {$id} has the journals ".json_encode($events).', not '.json_encode($expected).'.';
                }
            }
            if ($bank !== 0 || $equity !== 0) {
                $problems[] = "Outstanding list {$list->id}'s journals put {$bank} on the bank and {$equity} elsewhere, not nothing.";
            }
            if ($list->voided_at === null) {
                $figure = OpeningFigure::query()->where('account_id', $list->account_id)->first();
                $typed = $figure === null ? Money::zero() : $figure->debit_amount->minusAllowingNegative($figure->credit_amount);
                if (! $list->statementBalance()->plus($net)->equals($typed)) {
                    $problems[] = "Outstanding list {$list->id} does not tie to its bank's typed figure {$typed->format()}.";
                }
            }
        }

        return $problems;
    }

    /**
     * The bills against their journals (E2b), read from the bill rows through SourceJournals::counts(): an approved
     * bill has exactly one `approved` journal; a voided one that was approved (it keeps its entry date) that and its
     * `voided` reversal; any other bill (a draft, one waiting, rejected, or withdrawn before approval) none; and every
     * `payables.bill` journal has its bill. An opening bill's journal is dated the switch-over date, and its reversal
     * (ruling I1: on the switch-over date while that month is open, else the day voided) never before it; the harness's
     * void operation checks each reversal's exact day. The bill payments are billPaymentProblems()' (E3).
     *
     * @return list<string>
     */
    private static function payablesProblems(): array
    {
        $problems = [];
        $journals = app(SourceJournals::class);
        $posted = $journals->counts(BillApproved::SOURCE_TYPE);
        $bills = Bill::query()->orderBy('id')->get(['id', 'status', 'entry_date', 'is_opening']);
        $known = [];
        foreach ($bills as $bill) {
            $known[$bill->id] = true;
            $expected = match (true) {
                $bill->status === BillStatus::Approved => [BillApproved::EVENT => 1],
                $bill->status === BillStatus::Void && $bill->entry_date !== null => [BillApproved::EVENT => 1, VoidBill::EVENT => 1],
                default => [],
            };
            $events = $posted[$bill->id] ?? [];
            ksort($events);
            ksort($expected);
            if ($events !== $expected) {
                $problems[] = "Bill {$bill->id} ({$bill->status->value}) has the journals ".json_encode($events).', not '.json_encode($expected).'.';
            }
        }
        foreach (array_keys($posted) as $id) {
            if (! isset($known[$id])) {
                $problems[] = "A journal of payables.bill {$id} has no bill.";
            }
        }

        $opening = array_values(array_map(strval(...), $bills->where('is_opening', true)->modelKeys()));
        $switchOver = app(BooksSetup::class)->switchOverDate()?->toDateString();
        foreach ($opening === [] ? [] : $journals->journals(BillApproved::SOURCE_TYPE, $opening, BillApproved::EVENT) as $id => $journal) {
            $day = $journal->entryDate;
            if ($day->toDateString() !== $switchOver) {
                $problems[] = "Opening bill {$id} is posted on {$day->toDateString()}, not the switch-over date.";
            }
        }
        foreach ($opening === [] ? [] : $journals->journals(BillApproved::SOURCE_TYPE, $opening, VoidBill::EVENT) as $id => $journal) {
            $day = $journal->entryDate;
            if ($day->toDateString() < (string) $switchOver) {
                $problems[] = "Opening bill {$id}'s void is reversed on {$day->toDateString()}, before the switch-over date.";
            }
        }

        return [...$problems, ...self::archivedSupplierProblems(), ...self::billPaymentProblems(), ...self::pettyCashProblems(), ...self::voucherNumberProblems()];
    }

    /**
     * Review I6 c: no archived supplier is owed anything or has a bill that is a draft or waiting (E2a: an archived
     * supplier has no open bill).
     *
     * @return list<string>
     */
    private static function archivedSupplierProblems(): array
    {
        $problems = [];
        $owed = BillReads::owedBySupplier();
        foreach (Supplier::query()->whereNotNull('archived_at')->orderBy('id')->get(['id']) as $supplier) {
            if (isset($owed[$supplier->id]) && ! $owed[$supplier->id]->isZero()) {
                $problems[] = "Archived supplier {$supplier->id} is owed {$owed[$supplier->id]->format()}.";
            }
            if (Bill::query()->where('supplier_id', $supplier->id)->whereIn('status', [BillStatus::Draft, BillStatus::Submitted])->exists()) {
                $problems[] = "Archived supplier {$supplier->id} has a bill waiting.";
            }
        }

        return $problems;
    }

    /**
     * The bill payments against their journals and their bills (E3), read from the payment rows: a payment that stands
     * has exactly one `recorded` journal, a voided one that and its `voided` reversal; every `payables.bill_payment`
     * journal has its payment; a payment's allocations add up to its amount and the tax deducted; and no bill is paid
     * beyond its total by the payments that stand (Review Focus 1), each allocation on an approved (or since voided,
     * never while paid) bill of the payment's supplier.
     *
     * @return list<string>
     */
    private static function billPaymentProblems(): array
    {
        $problems = [];
        $posted = app(SourceJournals::class)->counts(BillPaymentRecorded::SOURCE_TYPE);
        $payments = BillPayment::query()->with('allocations.bill')->orderBy('id')->get();
        $paid = [];
        $totals = [];
        foreach ($payments as $payment) {
            $expected = $payment->voided_at === null ? [BillPaymentRecorded::EVENT => 1] : [BillPaymentRecorded::EVENT => 1, VoidBillPayment::EVENT => 1];
            $events = $posted[$payment->id] ?? [];
            ksort($events);
            ksort($expected);
            if ($events !== $expected) {
                $problems[] = "Bill payment {$payment->id} has the journals ".json_encode($events).', not '.json_encode($expected).'.';
            }
            $allocated = Money::sum($payment->allocations->map(fn (BillPaymentAllocation $allocation): Money => $allocation->amount));
            if (! $allocated->equals($payment->settled())) {
                $problems[] = "Bill payment {$payment->id}'s allocations add up to {$allocated->format()}, not {$payment->settled()->format()}.";
            }
            foreach ($payment->allocations as $allocation) {
                $bill = $allocation->bill;
                if ($bill->supplier_id !== $payment->supplier_id) {
                    $problems[] = "Bill payment {$payment->id} pays bill {$bill->id} of another supplier.";
                }
                // Review I6 c: a supplier is never paid in the books before the bill is in them.
                if ($bill->entry_date !== null && $payment->entry_date->toDateString() < $bill->entry_date->toDateString()) {
                    $problems[] = "Bill payment {$payment->id} is entered on {$payment->entry_date->toDateString()}, before bill {$bill->id}'s {$bill->entry_date->toDateString()}.";
                }
                $totals[$bill->id] = $bill->total_amount;
                if ($payment->voided_at === null) {
                    $paid[$bill->id] = ($paid[$bill->id] ?? Money::zero())->plus($allocation->amount);
                    if ($bill->status !== BillStatus::Approved) {
                        $problems[] = "Bill {$bill->id} ({$bill->status->value}) has a payment that stands.";
                    }
                    // Review I1: an opening bill that needs confirming is paid only once someone else confirmed it.
                    if ($bill->confirmation_required && ($bill->confirmed_at === null || $bill->confirmed_at->greaterThan($payment->recorded_at))) {
                        $problems[] = "Opening bill {$bill->id} was paid by {$payment->id} before it was confirmed.";
                    }
                    if ($bill->confirmed_by_user_id !== null && in_array($bill->confirmed_by_user_id, $bill->makers(), true)) {
                        $problems[] = "Opening bill {$bill->id} was confirmed by one of its makers.";
                    }
                }
            }
        }
        foreach ($paid as $billId => $amount) {
            if ($amount->compare($totals[$billId]) > 0) {
                $problems[] = "Bill {$billId} is paid {$amount->format()}, beyond its total of {$totals[$billId]->format()}.";
            }
        }
        $known = array_flip(array_map(strval(...), $payments->modelKeys()));
        foreach (array_keys($posted) as $id) {
            if (! isset($known[$id])) {
                $problems[] = "A journal of payables.bill_payment {$id} has no payment.";
            }
        }

        return $problems;
    }

    /**
     * The petty cash vouchers against their journals (E4), read from the voucher rows: a voucher that stands has exactly
     * one `recorded` journal, a voided one that and its `voided` reversal; every `payables.petty_cash_voucher` journal has
     * its voucher; and no live petty cash float ends any day below nothing, from the switch-over date on (what spends
     * from the run's float is guarded: vouchers, and from F1 transfers out of it and voids of top-ups, under the float's
     * balance lock; the run never reverses its funding: Review Focus 8; E4 fix I1; the F1 ruling over M7).
     *
     * @return list<string>
     */
    private static function pettyCashProblems(): array
    {
        $problems = [];
        $posted = app(SourceJournals::class)->counts(PettyCashSpent::SOURCE_TYPE);
        $known = [];
        foreach (PettyCashVoucher::query()->orderBy('id')->get(['id', 'voided_at']) as $voucher) {
            $known[$voucher->id] = true;
            $expected = $voucher->voided_at === null ? [PettyCashSpent::EVENT => 1] : [PettyCashSpent::EVENT => 1, VoidPettyCashVoucher::EVENT => 1];
            $events = $posted[$voucher->id] ?? [];
            ksort($events);
            ksort($expected);
            if ($events !== $expected) {
                $problems[] = "Petty cash voucher {$voucher->id} has the journals ".json_encode($events).', not '.json_encode($expected).'.';
            }
        }
        foreach (array_keys($posted) as $id) {
            if (! isset($known[$id])) {
                $problems[] = "A journal of payables.petty_cash_voucher {$id} has no voucher.";
            }
        }
        $switchOver = app(BooksSetup::class)->switchOverDate() ?? throw new LogicException('The property school has no switch-over date.');
        foreach (app(MoneyAccounts::class)->list(MoneyKind::PettyCash) as $float) {
            $lowest = app(AccountTotals::class)->dailyMovements($float->id, $switchOver)->lowest();
            if ($lowest->compare(Money::zero()) < 0) {
                $problems[] = "The petty cash float {$float->code} ends a day at {$lowest->format()}, below nothing.";
            }
        }

        return $problems;
    }

    /**
     * Banking's transfers and adjustments against their journals (F1), read from their rows: one that stands has
     * exactly one `recorded` journal, a voided one that and its `voided` reversal; and every `banking.transfer` and
     * `banking.adjustment` journal has its document.
     *
     * @return list<string>
     */
    private static function bankingProblems(): array
    {
        $problems = [];
        foreach ([
            [TransferRecorded::SOURCE_TYPE, MoneyTransfer::query()->orderBy('id')->get(['id', 'voided_at'])->map(fn (MoneyTransfer $t): array => [$t->id, $t->voided_at !== null])->all(), VoidTransfer::EVENT],
            [BankAdjustmentRecorded::SOURCE_TYPE, BankAdjustment::query()->orderBy('id')->get(['id', 'voided_at'])->map(fn (BankAdjustment $a): array => [$a->id, $a->voided_at !== null])->all(), VoidBankAdjustment::EVENT],
        ] as [$type, $documents, $voidEvent]) {
            $posted = app(SourceJournals::class)->counts($type);
            $known = [];
            foreach ($documents as [$id, $voided]) {
                $known[$id] = true;
                $expected = $voided ? ['recorded' => 1, $voidEvent => 1] : ['recorded' => 1];
                $events = $posted[$id] ?? [];
                ksort($events);
                ksort($expected);
                if ($events !== $expected) {
                    $problems[] = "{$type} {$id} has the journals ".json_encode($events).', not '.json_encode($expected).'.';
                }
            }
            foreach (array_keys($posted) as $id) {
                if (! isset($known[$id])) {
                    $problems[] = "A journal of {$type} {$id} has no document.";
                }
            }
        }

        return $problems;
    }

    /**
     * The payment vouchers (PV-) and petty cash vouchers (PC-) have no gaps (design 10.2, property 6; plan G5): each
     * year's numbers are 1 to what its counter handed out, each once (FeeDocumentChecks::counted, as the refund
     * vouchers).
     *
     * @return list<string>
     */
    private static function voucherNumberProblems(): array
    {
        return [
            ...FeeDocumentChecks::counted('bill payment voucher', PayBills::COUNTER, PayBills::FORMAT, BillPayment::query()->pluck('voucher_no')->all()),
            ...FeeDocumentChecks::counted('petty cash voucher', RecordPettyCashVoucher::COUNTER, RecordPettyCashVoucher::FORMAT, PettyCashVoucher::query()->pluck('voucher_no')->all()),
        ];
    }

    /**
     * No line over-matched (plan G5; Review Focus 3): the matches that stand on a bank statement line add up to no more
     * than the line, and those on a journal line to no more than the journal line. The database already refuses both
     * (Banking's `bank_matches_within`, the Ledger's MoneyLineGuard); this reads it apart. The random run makes no
     * matches (statement import and matching post nothing and are not operations of design 10.2), so the read is
     * exercised by MoneyPropertyTest's own test of it.
     *
     * @return list<string>
     */
    public static function matchProblems(): array
    {
        $problems = [];
        foreach (DB::select('select l.id::text as id, (l.money_in_amount + l.money_out_amount)::bigint as amount, sum(m.amount)::bigint as matched
            from bank_statement_lines l join bank_matches m on m.bank_statement_line_id = l.id and m.voided_at is null
            group by l.id having sum(m.amount) > l.money_in_amount + l.money_out_amount') as $row) {
            /** @var object{id: string, amount: int, matched: int} $row */
            $problems[] = "Bank statement line {$row->id} of {$row->amount} is matched {$row->matched}.";
        }
        foreach (DB::select('select l.id::text as id, (l.debit_amount + l.credit_amount)::bigint as amount, sum(m.amount)::bigint as matched
            from journal_lines l join bank_matches m on m.journal_line_id = l.id and m.voided_at is null
            group by l.id having sum(m.amount) > l.debit_amount + l.credit_amount') as $row) {
            /** @var object{id: string, amount: int, matched: int} $row */
            $problems[] = "Journal line {$row->id} of {$row->amount} is matched {$row->matched}.";
        }

        return $problems;
    }

    /**
     * Every charge with a plan discount offer (pilot plan F2.3, F2.2 review M3): a discount the rule says is due is
     * given, and one it says is not due is not in force (PlanDiscountRule through PlanDiscountFacts, read as it stands).
     *
     * @return list<string>
     */
    private static function planDiscountProblems(): array
    {
        $problems = [];
        $offered = FeeCharge::query()->whereNotNull('plan_discount_amount')->orderBy('id')->get(['id'])->map(fn (FeeCharge $charge): string => $charge->id)->all();
        foreach (Outstanding::planDiscountFacts(array_values($offered)) as $id => $facts) {
            $due = $facts->shouldBeInForce();
            if ($facts->discounted !== $due) {
                $problems[] = "Charge {$id}'s plan discount is ".($facts->discounted ? 'in force' : 'not given').' though the rule says it is '.($due ? 'due' : 'not due')
                    ." (in time {$facts->inTimePaid->format()}, on it {$facts->allocated->format()}, other adjustments {$facts->otherAdjustments->format()}, amount {$facts->amount->format()}).";
            }
        }

        return $problems;
    }

    /**
     * The fee charges, checked on their own (not from the journals): no month of an enrolment and head charged twice
     * by a charge that covers months (of any source), at most one generated once charge per enrolment and head (a
     * charge added by hand is the office's own and may repeat a head), and no enrolment's tuition from the schedule
     * above twelve months at the dearest tuition price any published version holds (review M8).
     *
     * @return list<string>
     */
    private static function chargeProblems(): array
    {
        $problems = [];
        $months = [];
        $once = [];
        $tuition = [];
        foreach (FeeCharge::query()->with('head:id,code')->get() as $charge) {
            $key = "{$charge->enrolment_id} {$charge->head->code}";
            if ($charge->covers_from === null || $charge->covers_to === null || ($charge->months === null && $charge->source === ChargeSource::Schedule)) {
                $once[$key] = ($once[$key] ?? 0) + ($charge->source === ChargeSource::Schedule ? 1 : 0);
            } else {
                for ($month = $charge->covers_from; $month->lte($charge->covers_to); $month = $month->addMonth()) {
                    $months[$key][$month->format('Y-m')] = ($months[$key][$month->format('Y-m')] ?? 0) + 1;
                }
            }
            // The schedule's tuition only: a charge by hand (a dearer class correction, C12) comes on top of the year's.
            if ($charge->head->code === 'TUI' && $charge->source === ChargeSource::Schedule) {
                $tuition[$charge->enrolment_id] = ($tuition[$charge->enrolment_id] ?? 0) + $charge->amount->chhetrum;
            }
        }
        foreach ($months as $key => $counts) {
            foreach ($counts as $month => $count) {
                if ($count > 1) {
                    $problems[] = "{$key} is charged {$count} times for {$month}.";
                }
            }
        }
        foreach ($once as $key => $count) {
            if ($count > 1) {
                $problems[] = "{$key} has {$count} once charges.";
            }
        }
        $dearest = 0;
        foreach (FeeScheduleLine::query()->whereIn('fee_schedule_version_id', FeeScheduleVersion::query()->where('status', ScheduleStatus::Published)->select('id'))
            ->whereIn('fee_head_id', FeeHead::query()->where('code', 'TUI')->select('id'))->get(['amount']) as $line) {
            $dearest = max($dearest, $line->amount->chhetrum);
        }
        $year = 12 * $dearest;
        foreach ($tuition as $enrolmentId => $chhetrum) {
            if ($chhetrum > $year) {
                $problems[] = "Enrolment {$enrolmentId} is charged {$chhetrum} of tuition, more than a year's.";
            }
        }

        return $problems;
    }
}
