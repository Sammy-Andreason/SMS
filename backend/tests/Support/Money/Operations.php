<?php

declare(strict_types=1);

namespace Tests\Support\Money;

use App\Modules\Banking\Actions\RecordBankAdjustment;
use App\Modules\Banking\Actions\RecordTransfer;
use App\Modules\Banking\Actions\VoidBankAdjustment;
use App\Modules\Banking\Actions\VoidTransfer;
use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Models\BankAdjustment;
use App\Modules\Banking\Models\MoneyTransfer;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Fees\Actions\AddAdHocCharge;
use App\Modules\Fees\Actions\ApplyAdvance;
use App\Modules\Fees\Actions\ApproveAdjustmentRequest;
use App\Modules\Fees\Actions\ApproveConcession;
use App\Modules\Fees\Actions\ApproveDepositRelease;
use App\Modules\Fees\Actions\ApproveRefund;
use App\Modules\Fees\Actions\CancelCharge;
use App\Modules\Fees\Actions\ConfirmPaymentClaim;
use App\Modules\Fees\Actions\GenerateDues;
use App\Modules\Fees\Actions\Input\PaymentLineInput;
use App\Modules\Fees\Actions\Input\RecordDepositInput;
use App\Modules\Fees\Actions\Input\RecordPaymentInput;
use App\Modules\Fees\Actions\MarkDepositReleasePaid;
use App\Modules\Fees\Actions\MarkRefundPaid;
use App\Modules\Fees\Actions\ProposeConcession;
use App\Modules\Fees\Actions\PublishSchedule;
use App\Modules\Fees\Actions\RecordDeposit;
use App\Modules\Fees\Actions\RecordOpeningArrears;
use App\Modules\Fees\Actions\RecordOpeningCredit;
use App\Modules\Fees\Actions\RecordOpeningDeposit;
use App\Modules\Fees\Actions\RecordPayment;
use App\Modules\Fees\Actions\ReissueCancelledMonths;
use App\Modules\Fees\Actions\RejectDepositRelease;
use App\Modules\Fees\Actions\ReleaseAllocation;
use App\Modules\Fees\Actions\RequestDepositRelease;
use App\Modules\Fees\Actions\RequestRefund;
use App\Modules\Fees\Actions\RequestWriteOff;
use App\Modules\Fees\Actions\ReverseAdjustment;
use App\Modules\Fees\Actions\SetFeePlan;
use App\Modules\Fees\Actions\SetPlanForMany;
use App\Modules\Fees\Actions\SettleAwayMonths;
use App\Modules\Fees\Actions\SettleLeaver;
use App\Modules\Fees\Actions\SettlePlanDiscount;
use App\Modules\Fees\Actions\StartScheduleDraft;
use App\Modules\Fees\Actions\VoidDeposit;
use App\Modules\Fees\Actions\VoidDepositRelease;
use App\Modules\Fees\Actions\VoidPayment;
use App\Modules\Fees\Actions\VoidRefund;
use App\Modules\Fees\Actions\WriteOffCharge;
use App\Modules\Fees\AdjustmentKind;
use App\Modules\Fees\AdjustmentRequestStatus;
use App\Modules\Fees\Calculation\CalendarDay;
use App\Modules\Fees\Calculation\CancellationPlan;
use App\Modules\Fees\Calculation\Input\PlanDiscountFacts;
use App\Modules\Fees\Calculation\MonthRange;
use App\Modules\Fees\Calculation\PlanDiscountRule;
use App\Modules\Fees\ChargeSource;
use App\Modules\Fees\ConcessionMethod;
use App\Modules\Fees\ConcessionStatus;
use App\Modules\Fees\DepositReleaseStatus;
use App\Modules\Fees\FeePlan;
use App\Modules\Fees\LeaverChargedThrough;
use App\Modules\Fees\Models\FeeAdjustmentRequest;
use App\Modules\Fees\Models\FeeAllocation;
use App\Modules\Fees\Models\FeeCharge;
use App\Modules\Fees\Models\FeeChargeAdjustment;
use App\Modules\Fees\Models\FeeConcession;
use App\Modules\Fees\Models\FeeConcessionType;
use App\Modules\Fees\Models\FeeDeposit;
use App\Modules\Fees\Models\FeeDepositRelease;
use App\Modules\Fees\Models\FeeEnrolment;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Models\FeePayment;
use App\Modules\Fees\Models\FeePaymentClaim;
use App\Modules\Fees\Models\FeePaymentLine;
use App\Modules\Fees\Models\FeeRefund;
use App\Modules\Fees\Models\FeeScheduleVersion;
use App\Modules\Fees\PaymentMethod;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Queries\ChargeFactsReader;
use App\Modules\Fees\Queries\DepositsHeld;
use App\Modules\Fees\Queries\LeaverCharges;
use App\Modules\Fees\Queries\NeedsAttention;
use App\Modules\Fees\Queries\OpeningBalances;
use App\Modules\Fees\Queries\Outstanding;
use App\Modules\Fees\RefundMethod;
use App\Modules\Fees\RefundStatus;
use App\Modules\Ledger\Actions\ClosePeriod;
use App\Modules\Ledger\Actions\PostManualJournal;
use App\Modules\Ledger\Actions\PostOpeningJournal;
use App\Modules\Ledger\Actions\RecordOutstandingItems;
use App\Modules\Ledger\Actions\ReopenPeriod;
use App\Modules\Ledger\Actions\ReverseJournal;
use App\Modules\Ledger\Actions\SaveJournalDraft;
use App\Modules\Ledger\Actions\SaveOpeningFigures;
use App\Modules\Ledger\Actions\VoidOutstandingItems;
use App\Modules\Ledger\Contracts\Periods;
use App\Modules\Ledger\Contracts\Side;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\Models\Journal;
use App\Modules\Ledger\Models\JournalDraft;
use App\Modules\Ledger\Models\LedgerAccount;
use App\Modules\Ledger\Models\OpeningEntry;
use App\Modules\Ledger\Models\OpeningFigure;
use App\Modules\Ledger\Models\OutstandingItem;
use App\Modules\Ledger\Models\OutstandingList;
use App\Modules\Ledger\OutstandingDirection;
use App\Modules\Ledger\PeriodStatus;
use App\Modules\Ledger\Queries\OpeningReads;
use App\Modules\Ledger\Support\CloseChecklist;
use App\Modules\Payables\Actions\ApproveBill;
use App\Modules\Payables\Actions\ConfirmOpeningBill;
use App\Modules\Payables\Actions\PayBills;
use App\Modules\Payables\Actions\RecordOpeningBill;
use App\Modules\Payables\Actions\RecordPettyCashVoucher;
use App\Modules\Payables\Actions\RejectBill;
use App\Modules\Payables\Actions\SaveBill;
use App\Modules\Payables\Actions\SubmitBill;
use App\Modules\Payables\Actions\VoidBill;
use App\Modules\Payables\Actions\VoidBillPayment;
use App\Modules\Payables\Actions\VoidPettyCashVoucher;
use App\Modules\Payables\BillApprovalTier;
use App\Modules\Payables\BillStatus;
use App\Modules\Payables\Models\Bill;
use App\Modules\Payables\Models\BillPayment;
use App\Modules\Payables\Models\PettyCashVoucher;
use App\Modules\Payables\PayMethod;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Modules\Payables\Queries\BillReads;
use App\Modules\People\Actions\ReadmitStudent;
use App\Modules\People\Actions\SaveStudent;
use App\Modules\People\EnrolmentStatus;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\EnrolmentPlacement;
use App\Modules\People\Models\Student;
use App\Modules\People\StudentStatus;
use App\Modules\School\Models\AcademicYear;
use App\Modules\School\Models\Section;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Money\Money;
use App\Platform\Settings\Settings;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Assert;
use Tests\Support\Pdf;

/**
 * The registry of the money property generator (design 10.2, ARCHITECTURE 1.5 step 6): every operation the harness
 * picks from. Every Action that calls the Poster adds its operation here in the task that adds the Action
 * (PosterOperationsTest), and every posting recipe is reached from one of them (PostingCoverageTest). Besides the fee
 * operations: the ledger's own close and reopen and "replay the previous operation" (the fixture module's post and
 * reverse ran alongside until C16, which dropped them). C5b adds dues generation on a moving date,
 * C6 a concession proposed and approved, C7a a payment recorded (one student, siblings, overpaid), C7b a payment for a
 * closed month posted on today's date and advance applied (dues generation applies it too), C9 a payment voided, an
 * allocation released and an ad hoc charge added, C10a a charge cancelled (one with a concession too) and written
 * off, each approved by the principal where it needs to be, C10b a refund of advance asked (and approved, or left
 * waiting), paid, and voided; C11 an ad hoc charge written with a concession (fix round 3), a student leaving, settled (each request approved), coming back and re-issued;
 * C15 a student's opening arrears and opening credit, valid only while the switch-over month (January 2027) is open;
 * C16 a schedule published from a later fee month, a plan set (for one student or two), an opening charge cancelled,
 * and returns in the month left, the month after or later; L3 a manual journal posted and reversed; L4 the opening
 * journal posted from typed figures and reversed, valid only while the switch-over month is open (with a bank's
 * outstanding items at switch-over recorded and voided, Phase F review I-3); E2a a supplier's bill
 * added (saved and submitted: at, below or above the approval limit), approved by the principal or rejected (by the
 * director instead above the principal's limit, pilot plan B1.1); E2b a bill voided (an approved one by its tier's
 * decider, its journal reversed; one waiting by the accountant who made it) and a
 * supplier's opening bill (P12), valid only while the switch-over month is open; E3 bills paid (one, several, a part,
 * with tax deducted, by transfer, cheque or cash, a closed month posted on today) and a bill payment voided (a paid
 * bill's void is then a valid refusal until its payment is voided); E4 petty cash spent (up to a little above the voucher
 * limit, from a float the run funds once and never tops up, so over the limit and overdrawn are valid refusals; a
 * closed month posted on today) and a petty cash voucher voided; F1 money moved between the bank, cash on hand and the
 * petty cash float (out of the float refused when it would take any day below nothing, as a voucher is), a transfer
 * voided (a top-up already spent refused), a bank charge or interest (the default counter account or one chosen) and
 * its void; pilot plan B2.2a and B2.2b a security deposit taken and voided, and B2.3 an opening deposit, valid only
 * while the switch-over month is open; Stage 2 part 3 F5 a parent's payment claim confirmed through RecordPayment.
 */
final class Operations
{
    /** The refusals of an opening balance: the switch-over month closed, or the student's entry made already. */
    public const array OPENING_REFUSED = ['form|fees.opening.locked', 'student_id|fees.opening.already_entered'];

    /** The run's switch-over date (MoneyProperty::setUp()). */
    private const string SWITCH_OVER = '2027-01-01';

    /** The warnings of the close checklist the run's accountant closes over with a reason (G4). */
    private const array CLOSE_WARNINGS = ['ledger.cash_counted', 'fees.approvals_waiting', 'fees.claims_waiting', 'payables.bills_waiting', 'payables.petty_cash_counted', 'banking.reconciled'];

    /** A posting dated in a closed month: a valid refusal of every posting operation. */
    public const string PERIOD_CLOSED = 'entry_date|ledger.period_closed';

    /**
     * The accounts a manual journal posts between (L3), as [debit, credit]: never a control account; a money account
     * in some (the bank, cash on hand), none in others (equipment bought on a loan, depreciation).
     */
    private const array MANUAL_PAIRS = [['5120', '1100'], ['5110', '1010'], ['1510', '2500'], ['5130', '1590']];

    /** The accounts a bill's lines are charged to (E2a): expenses, and equipment (an asset, ruling 6). */
    private const array BILL_ACCOUNTS = ['5120', '5230', '5410', '1510'];

    /** The accounts a bank adjustment may be made against when one is chosen (F1): neither money nor control. */
    private const array COUNTER_ACCOUNTS = ['5490', '4290'];

    /** The tuition prices a schedule published later may set: cheaper or dearer than the template's (review M8). */
    private const array TUITION = [12_000, 14_000, 16_000];

    /** A payment's bank date in a closed month, without "post on today's date instead" (D19). */
    public const string PAYMENT_PERIOD_CLOSED = 'received_on|'.RecordPayment::PERIOD_CLOSED;

    /** A deposit's bank date in a closed month, without "post on today's date instead" (pilot plan B2.2a). */
    public const string DEPOSIT_PERIOD_CLOSED = 'received_on|'.RecordDeposit::PERIOD_CLOSED;

    /**
     * Each module's share of the steps, out of 100 (review I6 d): a step first draws its module by these shares, then an
     * operation of that module by the operations' weights, so adding operations to one module never starves another
     * (the fee operations were picked less often with each phase). Banking's share was held back until its operations
     * came (F1), so adding them moved the other modules' draws no more than it must. The replay of the previous
     * operation is the Ledger's (the books' own check).
     */
    public const array SHARES = ['Fees' => 50, 'Ledger' => 15, 'Payables' => 20, 'Banking' => 15];

    /** @return list<Operation> */
    public static function all(): array
    {
        return array_merge(...array_values(self::byModule()));
    }

    /**
     * The operations of each module of SHARES, in a fixed order.
     *
     * @return array<string, list<Operation>>
     */
    public static function byModule(): array
    {
        return [
            'Fees' => [
                new Operation('publish a schedule', PublishSchedule::class, 1, self::publish(...)),
                new Operation('set a plan', SetFeePlan::class, 1, self::setPlan(...)),
                new Operation('generate dues', GenerateDues::class, 5, self::generate(...)),
                new Operation('propose and approve a concession', ApproveConcession::class, 2, self::concession(...)),
                new Operation('record a payment', RecordPayment::class, 3, self::payment(...)),
                new Operation('record a payment for a closed month on today\'s date', RecordPayment::class, 2, self::paymentOnToday(...)),
                new Operation('confirm a payment claim', ConfirmPaymentClaim::class, 2, self::claim(...)),
                new Operation('apply advance', ApplyAdvance::class, 2, self::applyAdvance(...)),
                new Operation('pay a pay-by charge in time', SettlePlanDiscount::class, 2, self::payInTime(...)),
                new Operation('void a payment', VoidPayment::class, 2, self::voidPayment(...)),
                new Operation('release an allocation', ReleaseAllocation::class, 1, self::release(...)),
                new Operation('add an ad hoc charge', AddAdHocCharge::class, 2, self::adHoc(...)),
                new Operation('add an ad hoc charge with a concession', AddAdHocCharge::class, 1, self::adHocConceded(...)),
                new Operation('cancel a charge', CancelCharge::class, 2, self::cancel(...)),
                new Operation('cancel a charge with a concession', ReverseAdjustment::class, 1, self::cancelConceded(...)),
                new Operation('cancel an opening charge', CancelCharge::class, 1, self::cancelOpening(...)),
                new Operation('write off a charge', WriteOffCharge::class, 1, self::writeOff(...)),
                new Operation('ask for a refund', RequestRefund::class, 2, self::askRefund(...)),
                new Operation('pay a refund', MarkRefundPaid::class, 2, self::payRefund(...)),
                new Operation('void a refund', VoidRefund::class, 1, self::voidRefund(...)),
                new Operation('a student leaves', SaveStudent::class, 2, self::leave(...)),
                new Operation('settle a leaver', SettleLeaver::class, 3, self::settle(...)),
                new Operation('a student comes back', ReadmitStudent::class, 2, self::readmit(...)),
                new Operation('re-issue a returned student\'s months', ReissueCancelledMonths::class, 3, self::reissue(...)),
                new Operation('settle a returned student\'s months away', SettleAwayMonths::class, 3, self::settleAway(...)),
                new Operation('record opening arrears', RecordOpeningArrears::class, 1, self::openingArrears(...)),
                new Operation('record an opening credit', RecordOpeningCredit::class, 1, self::openingCredit(...)),
                new Operation('take a deposit', RecordDeposit::class, 2, self::deposit(...)),
                new Operation('void a deposit', VoidDeposit::class, 1, self::voidDeposit(...)),
                new Operation('record an opening deposit', RecordOpeningDeposit::class, 1, self::openingDeposit(...)),
                new Operation('ask to release a deposit', RequestDepositRelease::class, 1, self::askDepositRelease(...)),
                new Operation('approve a deposit release', ApproveDepositRelease::class, 2, self::approveDepositRelease(...)),
                new Operation('reject a deposit release', RejectDepositRelease::class, 1, self::rejectDepositRelease(...)),
                new Operation('pay a deposit release', MarkDepositReleasePaid::class, 2, self::payDepositRelease(...)),
                new Operation('void a deposit release', VoidDepositRelease::class, 1, self::voidDepositRelease(...)),
            ],
            'Ledger' => [
                new Operation('post a manual journal', PostManualJournal::class, 2, self::manualJournal(...)),
                new Operation('reverse a manual journal', ReverseJournal::class, 1, self::reverseManual(...)),
                new Operation('post the opening journal', PostOpeningJournal::class, 1, self::openingJournal(...)),
                new Operation('reverse the opening journal', ReverseJournal::class, 1, self::reverseOpening(...)),
                new Operation('record outstanding items at switch-over', RecordOutstandingItems::class, 1, self::outstandingItems(...)),
                new Operation('void outstanding items', VoidOutstandingItems::class, 1, self::voidOutstanding(...)),
                new Operation('close a month', ClosePeriod::class, 1, self::close(...)),
                new Operation('reopen a month', ReopenPeriod::class, 1, self::reopen(...)),
                new Operation('replay the previous operation', null, 2, fn (MoneyProperty $run): ?Step => $run->last === null ? null
                    : new Step('replay the previous operation', "replay: {$run->last->description}", $run->last->apply, $run->last->refusals, $run->last->month, isReplay: true)),
            ],
            'Payables' => [
                new Operation('add a bill', SubmitBill::class, 3, self::addBill(...)),
                new Operation('approve a bill', ApproveBill::class, 2, self::approveBill(...)),
                new Operation('reject a bill', RejectBill::class, 1, self::rejectBill(...)),
                new Operation('void a bill', VoidBill::class, 2, self::voidBill(...)),
                new Operation('add an opening bill', RecordOpeningBill::class, 1, self::openingBill(...)),
                new Operation('confirm an opening bill', ConfirmOpeningBill::class, 1, self::confirmOpeningBill(...)),
                new Operation('pay bills', PayBills::class, 3, self::payBills(...)),
                new Operation('void a bill payment', VoidBillPayment::class, 2, self::voidBillPayment(...)),
                new Operation('spend petty cash', RecordPettyCashVoucher::class, 2, self::spendPettyCash(...)),
                new Operation('void a petty cash voucher', VoidPettyCashVoucher::class, 1, self::voidPettyCash(...)),
            ],
            'Banking' => [
                new Operation('transfer money', RecordTransfer::class, 4, self::transfer(...)),
                new Operation('void a transfer', VoidTransfer::class, 2, self::voidTransfer(...)),
                new Operation('record a bank adjustment', RecordBankAdjustment::class, 3, self::bankAdjustment(...)),
                new Operation('void a bank adjustment', VoidBankAdjustment::class, 1, self::voidBankAdjustment(...)),
            ],
        ];
    }

    /**
     * The Action classes the operations drive.
     *
     * @return list<string>
     */
    public static function actions(): array
    {
        return array_values(array_unique(array_filter(array_map(fn (Operation $operation): ?string => $operation->action, self::all()), is_string(...))));
    }

    /**
     * One of the real school's students' opening arrears, entered by the accountant (C15): up to Nu. 50,000, due on a
     * day of the old books' last months, issued on the switch-over date (P2, an opening journal; recorded by
     * addedCharge(), so the cancellations and write-offs pick it, and P4 of it takes opening equity back). Valid
     * only while January 2027 is open. Picks a student with no opening entry yet, and alternates with the credit
     * (review M9: so a seed can do both); none when it is the credit's turn or every student has one. A replay is
     * refused as entered already.
     */
    private static function openingArrears(MoneyProperty $run): ?Step
    {
        $enrolment = self::withoutOpening($run, $run->counts['opening arrears'] > $run->counts['opening credits']);
        if ($enrolment === null) {
            return null;
        }
        $amount = Money::chhetrum($run->rng->getInt(1, 5_000_000));
        $due = CarbonImmutable::parse('2026-09-01')->addDays($run->rng->getInt(0, 122));

        return new Step('record opening arrears', "opening arrears of {$amount->format()} for {$enrolment->student_id}, due {$due->toDateString()}", function () use ($run, $enrolment, $amount, $due): void {
            $run->signInAccountant();
            $run->addedCharge(app(RecordOpeningArrears::class)->handle($enrolment->student_id, null, $amount, $due, 'Owed in the old books'));
            $run->counts['opening arrears']++;
        }, self::OPENING_REFUSED, $run->monthOf(CarbonImmutable::parse('2027-01-01')));
    }

    /**
     * One of the real school's students' opening credit, entered by the accountant (C15): up to Nu. 50,000, held in
     * advance from the switch-over date (P7, an opening journal; recorded by paid(), so the voids and refunds pick
     * it). Valid only while January 2027 is open; picks and alternates as openingArrears() does.
     */
    private static function openingCredit(MoneyProperty $run): ?Step
    {
        $enrolment = self::withoutOpening($run, $run->counts['opening credits'] > $run->counts['opening arrears']);
        if ($enrolment === null) {
            return null;
        }
        $amount = Money::chhetrum($run->rng->getInt(1, 5_000_000));

        return new Step('record an opening credit', "opening credit of {$amount->format()} for {$enrolment->student_id}", function () use ($run, $enrolment, $amount): void {
            $run->signInAccountant();
            $run->paid(app(RecordOpeningCredit::class)->handle($enrolment->student_id, $amount));
            $run->counts['opening credits']++;
        }, self::OPENING_REFUSED, $run->monthOf(CarbonImmutable::parse('2027-01-01')));
    }

    /**
     * One of the real school's students' opening deposit, entered by the accountant (pilot plan B2.3): up to
     * Nu. 25,000 held for them from the switch-over date (P25, an opening journal; recorded by deposited(), so the
     * tie of Security deposits held and the deposit voids pick it). Valid only while January 2027 is open. Picks a
     * student with no standing opening deposit, whatever their arrears or credit; none when every student has one. A
     * replay is refused as entered already.
     */
    private static function openingDeposit(MoneyProperty $run): ?Step
    {
        $held = OpeningBalances::depositsEnteredAmong(array_map(fn (Enrolment $enrolment): string => $enrolment->student_id, $run->enrolments));
        $free = array_values(array_filter($run->enrolments, fn (Enrolment $enrolment): bool => ! isset($held[$enrolment->student_id])));
        if ($free === []) {
            return null;
        }
        $enrolment = $run->pick($free);
        $amount = Money::chhetrum($run->rng->getInt(1, 2_500_000));

        return new Step('record an opening deposit', "opening deposit of {$amount->format()} for {$enrolment->student_id}", function () use ($run, $enrolment, $amount): void {
            $run->signInAccountant();
            $run->deposited(app(RecordOpeningDeposit::class)->handle($enrolment->student_id, $amount));
            $run->counts['opening deposits']++;
        }, ['form|fees.opening.locked', 'student_id|fees.deposit.opening.already_entered'], $run->monthOf(CarbonImmutable::parse('2027-01-01')));
    }

    /** One of the real school's enrolments whose student has no opening entry yet, or none (also when $notMyTurn). */
    private static function withoutOpening(MoneyProperty $run, bool $notMyTurn): ?Enrolment
    {
        if ($notMyTurn) {
            return null;
        }
        $entered = OpeningBalances::enteredAmong(array_map(fn (Enrolment $enrolment): string => $enrolment->student_id, $run->enrolments));
        $free = array_values(array_filter($run->enrolments, fn (Enrolment $enrolment): bool => ! isset($entered[$enrolment->student_id])));

        return $free === [] ? null : $run->pick($free);
    }

    /**
     * A new version of the year's schedule published by the accountant from a later fee month (March 2027 to January
     * 2028; ruling M3: a published month's prices are never replaced): the draft started from the latest published
     * version, tuition set to one of TUITION for every class, the plans' rates kept. It posts nothing; the charges made
     * from that month on are priced by it (a plan charge made before at the old price is the class price worklist's,
     * C12). A month another version has is a valid refusal; so is publishing the same draft again (a replay).
     */
    private static function publish(MoneyProperty $run): Step
    {
        $from = CarbonImmutable::parse('2027-03-01')->addMonths($run->rng->getInt(0, 10));
        $tuition = Money::ngultrum($run->pick(self::TUITION));
        // The draft is started on the first apply and kept: a replay publishes the same draft again, the screen's
        // double submit (review I2), refused as published already.
        $draftId = null;

        return new Step('publish a schedule', "publish tuition at {$tuition->format()} from {$from->format('M Y')}", function () use ($run, $from, $tuition, &$draftId): void {
            $run->signInAccountant();
            $draft = $draftId === null
                ? app(StartScheduleDraft::class)->handle(AcademicYear::query()->where('name', '2027')->sole())
                : FeeScheduleVersion::query()->findOrFail($draftId);
            $draftId = $draft->id;
            $draft->load(['lines', 'terms']);
            $tui = FeeHead::query()->where('code', 'TUI')->sole()->id;
            $lines = array_map(fn (array $line): array => ['head_id' => $line['head_id'], 'class_id' => $line['class_id'], 'amount' => $line['head_id'] === $tui ? $tuition : $line['amount']], $draft->priceLines());
            app(PublishSchedule::class)->handle($draft, $from, $lines, $draft->rates(), $draft->payBy());
            $run->counts['schedules published']++;
        }, ['effective_from|fees.schedule.month_taken', 'form|fees.schedule.not_draft'], null);
    }

    /**
     * One of the real school's students put on a plan by the accountant (SetFeePlan), or two at once (SetPlanForMany),
     * from a fee month of the year: the months not charged yet are charged under it, at once for the months due by
     * today (GenerateDues after commit, P1, recorded by generated()). A month charged already for a plan head, or after
     * the billing period, is a valid refusal (D6); a replay sets the same plan again, and generates nothing new.
     */
    private static function setPlan(MoneyProperty $run): Step
    {
        $plan = $run->pick(FeePlan::cases());
        $from = CarbonImmutable::parse('2027-02-01')->addMonths($run->rng->getInt(0, 11));
        $first = $run->pick($run->enrolments);
        $second = $run->pick($run->enrolments);
        $enrolments = $run->rng->getInt(0, 2) === 0 && $second->id !== $first->id ? [$first, $second] : [$first];
        $who = implode(' and ', array_map(fn (Enrolment $enrolment): string => $enrolment->student_id, $enrolments));

        return new Step('set a plan', "put {$who} on {$plan->value} from {$from->format('M Y')}", function () use ($run, $plan, $from, $enrolments): void {
            $run->signInAccountant();
            if (count($enrolments) === 1) {
                app(SetFeePlan::class)->handle($enrolments[0], $plan, $from);
            } else {
                app(SetPlanForMany::class)->handle(array_map(fn (Enrolment $enrolment): string => $enrolment->id, $enrolments), $plan, $from);
            }
            foreach ($enrolments as $enrolment) {
                $run->generated($enrolment);
            }
            $run->counts['plans set']++;
            $run->counts['plans set for two'] += count($enrolments) > 1 ? 1 : 0;
            $run->counts['quarterly plans set'] += $plan === FeePlan::Quarterly ? 1 : 0;
        }, ['from_month|fees.enrolment.month_charged', 'from_month|fees.enrolment.month_after_period', 'from_month|fees.setup.month_charged_for', 'from_month|fees.setup.month_after_period_for'], null);
    }

    /**
     * Dues generated for one of the real school's enrolments, as of a moving date: the run's dues date steps on up to
     * three weeks (never past today), so later instalments fall due as the run goes on; a replay generates again as
     * of the same date. A charge's day in a closed month writes nothing (GenerateDues' "no open month", a result,
     * not a refusal); every other outcome posts each new charge (P1).
     */
    private static function generate(MoneyProperty $run): Step
    {
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $run->duesDate = min($run->duesDate->addDays($run->rng->getInt(0, 21)), $today);
        $enrolment = $run->pick($run->enrolments);
        $asOf = $run->duesDate;

        return new Step('generate dues', "generate dues for {$enrolment->student_id} as of {$asOf->toDateString()}", function () use ($run, $enrolment, $asOf): void {
            app(GenerateDues::class)->handle($enrolment->id, $asOf);
            $run->generated($enrolment);
        }, [], null);
    }

    /**
     * A concession for one of the real school's enrolments, proposed by the accountant and approved by the principal:
     * of a random type, on tuition, a percent or an amount a month, from a random fee month, open or for a few months.
     * It posts nothing itself; the charges made after it carry it (P3, recorded by generated()). The same type over
     * months it already has, or a start outside the billing period, is a valid refusal.
     */
    private static function concession(MoneyProperty $run): Step
    {
        $enrolment = $run->pick($run->enrolments);
        $type = $run->pick(['Scholarship', 'Staff child', 'Sibling', 'Hardship']);
        $fixed = $run->rng->getInt(0, 2) === 0;
        $rate = $run->pick(['0.1', '0.25', '0.5', '1']);
        $amount = Money::ngultrum($run->rng->getInt(1, 16) * 1_000);
        $from = CarbonImmutable::parse('2027-02-01')->addMonths($run->rng->getInt(0, 11));
        $to = $run->rng->getInt(0, 1) === 0 ? null : $from->addMonths($run->rng->getInt(0, 3));
        $terms = $fixed ? "{$amount->format()} a month" : "{$rate}";

        return new Step('propose and approve a concession', "{$type} of {$terms} for {$enrolment->student_id} from {$from->toDateString()}".($to === null ? '' : " to {$to->toDateString()}"),
            function () use ($run, $enrolment, $type, $fixed, $rate, $amount, $from, $to): void {
                $run->signInAccountant();
                $concession = app(ProposeConcession::class)->handle(
                    $enrolment,
                    FeeConcessionType::query()->where('name', $type)->sole(),
                    FeeHead::query()->where('code', 'TUI')->sole(),
                    $fixed ? ConcessionMethod::FixedPerMonth : ConcessionMethod::Percent,
                    $fixed ? null : $rate,
                    $fixed ? $amount : null,
                    $from,
                    $to,
                    'A scholarship',
                );
                $run->signInPrincipal();
                app(ApproveConcession::class)->handle($concession);
            }, ['from_month|fees.concession.overlaps', 'from_month|fees.enrolment.month_not_billed'], null);
    }

    /**
     * A payment recorded by the accountant for the real school's students, made up as the step is picked (so a
     * replay submits the same form again and must change nothing): for one student, part or all of what they owe;
     * for two siblings at once, each part of it; or overpaid, what one owes and up to Nu. 20,000 more (advance). By
     * mBoB into the bank, or in cash, on a day of the run's months up to today, each with its own journal number. Its
     * day in a closed month is a valid refusal; every other outcome posts P6.
     */
    private static function payment(MoneyProperty $run): Step
    {
        return self::paymentOn($run, $run->date(), false);
    }

    /**
     * A payment as payment() makes them, its bank date in a month the run has closed, with "post on today's date
     * instead" (D19): entered on today's date, the bank's date kept. None while no month of the run is closed. Today's
     * month closed too is a valid refusal (only reopening helps then).
     */
    private static function paymentOnToday(MoneyProperty $run): ?Step
    {
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $closed = array_values(array_filter($run->months, fn (FiscalPeriod $month): bool => $month->fresh()?->status === PeriodStatus::Closed && $month->starts_on->lte($today)));
        if ($closed === []) {
            return null;
        }
        $on = $run->pick($closed)->starts_on->addDays($run->rng->getInt(0, 27));

        return self::paymentOn($run, $on, true);
    }

    /** A payment made up as the step is picked, on $on (never after today), with or without "post on today's date instead". */
    private static function paymentOn(MoneyProperty $run, CarbonImmutable $on, bool $postOnToday): Step
    {
        $on = min($on, CalendarDay::of(app(SchoolClock::class)->today()));
        $kind = $run->pick(['one student', 'siblings', 'overpaid']);
        $students = array_map(fn ($enrolment): string => $enrolment->student_id, $run->enrolments);
        $owed = Outstanding::perStudent();
        $pay = fn (string $student, bool $over): int => $over
            ? ($owed[$student]->chhetrum ?? 0) + $run->rng->getInt(1, 2_000_000)
            : max(1, intdiv(($owed[$student]->chhetrum ?? 0) * $run->rng->getInt(1, 100), 100));
        $lines = match ($kind) {
            'siblings' => array_map(fn (string $student): PaymentLineInput => new PaymentLineInput($student, Money::chhetrum($pay($student, false))), [$students[0], $students[1]]),
            default => [new PaymentLineInput($student = $run->pick($students), Money::chhetrum($pay($student, $kind === 'overpaid')))],
        };
        $cash = $run->rng->getInt(0, 3) === 0;
        $id = (string) Str::uuid7();
        $in = new RecordPaymentInput($id, $on, $cash ? PaymentMethod::Cash : PaymentMethod::Mbob, $cash ? $run->cashAccountId : $run->bankAccountId,
            $cash ? null : 'MB-'.strtoupper(substr(str_replace('-', '', $id), -12)), null, null, $lines, $postOnToday);
        $total = Money::sum(array_map(fn (PaymentLineInput $line): Money => $line->amount, $lines))->format();

        return new Step($postOnToday ? 'record a payment for a closed month on today\'s date' : 'record a payment', "{$kind} payment of {$total} on {$on->toDateString()}".($postOnToday ? ", posted on today's date" : ''),
            function () use ($run, $in): void {
                $run->signInAccountant();
                $run->paid(app(RecordPayment::class)->handle($in));
            },
            // The bank's month closed (without the clerk's ask); with it, today's month closed too (the books' own
            // refusal). Posted on today's date, the step touches today's month, not the bank date's: the whole school
            // is checked.
            $postOnToday ? [self::PERIOD_CLOSED] : [self::PAYMENT_PERIOD_CLOSED],
            $postOnToday ? null : $run->monthOf($on));
    }

    /**
     * What one of the run's charges with a live plan discount offer still needs to earn it, paid by the accountant
     * for its student on a day up to a fortnight before its last day (never after today), split to that charge alone
     * (pilot plan F2.2): its in-time room, capped at what is owed, so the payment's P6 is followed by P23 when nothing
     * late stands in the way (recorded by paid()). None while no offer is live (an odd seed publishes no pay-by days).
     * Its day in a closed month is a valid refusal; a replay sends the same form again and changes nothing.
     */
    private static function payInTime(MoneyProperty $run): ?Step
    {
        $live = array_values(array_filter(Outstanding::planDiscountFacts(array_keys($run->charges)), fn (PlanDiscountFacts $facts): bool => $facts->live()));
        if ($live === []) {
            return null;
        }
        $facts = $run->pick($live);
        $by = $facts->offerBy ?? throw new LogicException('A live offer has its last day.');
        $on = min($by->subDays($run->rng->getInt(0, 14)), CalendarDay::of(app(SchoolClock::class)->today()));
        $owed = Outstanding::of(FeeCharge::query()->whereKey($facts->chargeId)->get())[$facts->chargeId] ?? Money::zero();
        $pay = PlanDiscountRule::inTimeRoom($facts->amount, $facts->concessions, $facts->offer ?? Money::zero(), $facts->inTimePaid)->min($owed);
        if (! $pay->isPositive()) {
            return null;
        }
        $id = (string) Str::uuid7();
        $in = new RecordPaymentInput($id, $on, PaymentMethod::Mbob, $run->bankAccountId, 'MB-'.strtoupper(substr(str_replace('-', '', $id), -12)), null, null,
            [new PaymentLineInput($facts->studentId, $pay, [['chargeId' => $facts->chargeId, 'amount' => $pay]])], false);

        return new Step('pay a pay-by charge in time', "pay {$pay->format()} on charge {$facts->chargeId} on {$on->toDateString()}, its offer by {$by->toDateString()}", function () use ($run, $in): void {
            $run->signInAccountant();
            $run->paid(app(RecordPayment::class)->handle($in));
        }, [self::PAYMENT_PERIOD_CLOSED], $run->monthOf($on));
    }

    /**
     * A security deposit taken by the accountant for one of the real school's students (pilot plan B2.2a, P24, recorded
     * by deposited()), made up as the step is picked: up to Nu. 25,000, by transfer into the bank with its own journal
     * number, or in cash; one time in four on the journal number of a standing fee payment into the bank, as "the same
     * transfer" (R22), when there is one. On a day of the run's months up to today; its day in a closed month is a
     * valid refusal. A replay sends the same form again and changes nothing.
     */
    private static function deposit(MoneyProperty $run): Step
    {
        $on = min($run->date(), CalendarDay::of(app(SchoolClock::class)->today()));
        $student = $run->pick($run->enrolments)->student_id;
        $amount = Money::chhetrum($run->rng->getInt(1, 2_500_000));
        $id = (string) Str::uuid7();
        $cash = $run->rng->getInt(0, 3) === 0;
        $shared = null;
        if (! $cash && $run->rng->getInt(1, 4) === 1) {
            $shared = FeePayment::query()->whereKey(array_keys($run->payments))->whereNull('voided_at')->where('deposit_account_id', $run->bankAccountId)
                ->where('method', '<>', PaymentMethod::Cheque->value)->whereNotNull('bank_ref')->orderBy('id')->value('bank_ref');
        }
        $ref = $cash ? null : (is_string($shared) ? $shared : 'BT-'.strtoupper(substr(str_replace('-', '', $id), -12)));
        $in = new RecordDepositInput($id, $student, $amount, $on, $cash ? PaymentMethod::Cash : PaymentMethod::BankTransfer, $cash ? $run->cashAccountId : $run->bankAccountId, $ref, sameTransfer: is_string($shared));

        return new Step('take a deposit', "deposit of {$amount->format()} for {$student} on {$on->toDateString()}".(is_string($shared) ? ", the same transfer as {$shared}" : ''), function () use ($run, $in): void {
            $run->signInAccountant();
            $run->deposited(app(RecordDeposit::class)->handle($in));
            // On a fee payment's transfer, the student may hold a deposit of that transfer already.
        }, is_string($shared) ? [self::DEPOSIT_PERIOD_CLOSED, 'bank_ref|fees.deposit.reference_used'] : [self::DEPOSIT_PERIOD_CLOSED], $run->monthOf($on));
    }

    /**
     * One of the run's security deposits voided by the principal (pilot plan B2.2b; D20: any day), with a reason: its
     * P24 reversed under `voided`, on its entry date while that month is open, else today, checked here (recorded by
     * depositVoided()). Voided already (a replay, or picked again) is a valid refusal; so is today's month closed when
     * the deposit's is too.
     */
    private static function voidDeposit(MoneyProperty $run): ?Step
    {
        if ($run->deposits === []) {
            return null;
        }
        $depositId = $run->pick(array_keys($run->deposits));

        return new Step('void a deposit', "void deposit {$depositId}", function () use ($run, $depositId): void {
            $run->signInPrincipal();
            $deposit = FeeDeposit::query()->findOrFail($depositId);
            $expected = app(Periods::class)->isOpen($deposit->entry_date) ? $deposit->entry_date->toDateString() : app(SchoolClock::class)->today()->toDateString();
            app(VoidDeposit::class)->handle($deposit, 'Entered twice');
            $on = Journal::query()->where('source_type', DepositReceived::SOURCE_TYPE)->where('source_id', $depositId)->where('source_event', VoidDeposit::EVENT)->sole()->entry_date->toDateString();
            if ($on !== $expected) {
                throw new LogicException("Deposit {$depositId}'s void was reversed on {$on}, not {$expected}.");
            }
            $run->depositVoided($deposit);
        }, [self::PERIOD_CLOSED, 'deposit|fees.deposit.void.already_voided', 'deposit|fees.deposit.void.released'], null);
    }

    /**
     * A release of one of the run's students' security deposits asked by the accountant (pilot plan B2.4b), today,
     * under the form's id: of what is free of the deposits, a refund, a part kept for damages and a part used for fees
     * (up to what the student owes), each picked or left at nothing. It posts nothing and holds its parts until
     * decided. None while no student has anything free. A replay sends the same form again and changes nothing; one
     * already waiting for the student, or the deposit or what is owed changed meanwhile, are valid refusals.
     */
    private static function askDepositRelease(MoneyProperty $run): ?Step
    {
        $free = [];
        foreach (array_keys(array_filter($run->subledger->held, fn (int $held): bool => $held > 0)) as $studentId) {
            $available = DepositsHeld::available((string) $studentId)->chhetrum;
            if ($available > 0) {
                $free[(string) $studentId] = $available;
            }
        }
        if ($free === []) {
            return null;
        }
        ksort($free);
        $studentId = $run->pick(array_keys($free));
        $owed = max(0, (Outstanding::perStudent()[$studentId] ?? Money::zero())->chhetrum - (Outstanding::advancePerStudent()[$studentId] ?? Money::zero())->chhetrum);
        $left = $run->rng->getInt(1, $free[$studentId]);
        $fees = $owed > 0 && $run->rng->getInt(0, 1) === 1 ? $run->rng->getInt(1, min($left, $owed)) : 0;
        $damages = $left > $fees && $run->rng->getInt(0, 1) === 1 ? $run->rng->getInt(1, $left - $fees) : 0;
        $refund = $left - $fees - $damages;
        $id = (string) Str::uuid7();
        [$refundM, $damagesM, $feesM] = [Money::chhetrum($refund), Money::chhetrum($damages), Money::chhetrum($fees)];

        return new Step('ask to release a deposit', "ask to release {$refundM->format()} refund, {$damagesM->format()} damages, {$feesM->format()} fees of {$studentId}'s deposit", function () use ($run, $studentId, $refundM, $damagesM, $feesM, $id): void {
            $run->signInAccountant();
            $run->depositReleases[app(RequestDepositRelease::class)->handle($studentId, $refundM, $damagesM, $feesM, 'The student has left', $id)->id] = true;
        }, ['form|fees.deposit.release.open_request', 'form|fees.deposit.release.more_than_held', 'fees_amount|fees.deposit.release.more_than_owed'], null);
    }

    /**
     * One of the run's deposit releases still waiting approved by the principal, today (pilot plan B2.4b): its damages
     * part kept (P21), its fees part a payment from the deposit (P22) whose advance pays the oldest charges at once (P8),
     * all recorded by depositReleaseApproved(). A replay, or one decided meanwhile, is a valid refusal; so is today's
     * month closed, and a fees part now more than the student owes.
     */
    private static function approveDepositRelease(MoneyProperty $run): ?Step
    {
        $waiting = self::depositReleasesWaiting($run);
        if ($waiting === []) {
            return null;
        }
        $releaseId = $run->pick($waiting);
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('approve a deposit release', "approve deposit release {$releaseId}", function () use ($run, $releaseId): void {
            $run->signInPrincipal();
            $run->depositReleaseApproved(app(ApproveDepositRelease::class)->handle(FeeDepositRelease::query()->findOrFail($releaseId)));
        }, [self::PERIOD_CLOSED, 'decision|fees.deposit.release.not_requested', 'decision|fees.deposit.release.more_than_owed_now'], $run->monthOf($today));
    }

    /**
     * One of the run's deposit releases still waiting rejected by the principal, with a reason (pilot plan B2.4b): it
     * posts nothing and frees its parts. A replay, or one decided meanwhile, is a valid refusal.
     */
    private static function rejectDepositRelease(MoneyProperty $run): ?Step
    {
        $waiting = self::depositReleasesWaiting($run);
        if ($waiting === []) {
            return null;
        }
        $releaseId = $run->pick($waiting);

        return new Step('reject a deposit release', "reject deposit release {$releaseId}", function () use ($run, $releaseId): void {
            $run->signInPrincipal();
            app(RejectDepositRelease::class)->handle(FeeDepositRelease::query()->findOrFail($releaseId), 'Damages not yet assessed');
            $run->counts['deposit releases rejected']++;
        }, ['decision|fees.deposit.release.not_requested'], null);
    }

    /**
     * The refund part of one of the run's approved deposit releases paid by the accountant, today (pilot plan B2.5):
     * by transfer from the bank or in cash, under the next RF- number, P20 posted (recorded by depositReleasePaid()). A
     * replay sends the same details and changes nothing; one voided meanwhile is a valid refusal, and so is today's
     * month closed.
     */
    private static function payDepositRelease(MoneyProperty $run): ?Step
    {
        $approved = array_values(FeeDepositRelease::query()->whereKey(array_keys($run->depositReleases))->where('status', DepositReleaseStatus::Approved)
            ->where('refund_amount', '>', 0)->orderBy('id')->get(['id'])->map(fn (FeeDepositRelease $release): string => $release->id)->all());
        if ($approved === []) {
            return null;
        }
        $releaseId = $run->pick($approved);
        $cash = $run->rng->getInt(0, 2) === 0;
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('pay a deposit release', "pay deposit release {$releaseId}".($cash ? ' in cash' : ' by transfer'), function () use ($run, $releaseId, $cash, $today): void {
            $run->signInAccountant();
            $release = FeeDepositRelease::query()->findOrFail($releaseId);
            app(MarkDepositReleasePaid::class)->handle($release, $cash ? RefundMethod::Cash : RefundMethod::BankTransfer, $cash ? $run->cashAccountId : $run->bankAccountId,
                $cash ? null : 'TR-'.strtoupper(substr(str_replace('-', '', $releaseId), -10)), $today);
            $run->depositReleasePaid($release, $cash);
        }, ['paid_on|fees.deposit.release.period_closed', 'release|fees.deposit.release.not_approved', 'paid_from_account_id|fees.deposit.release.cash_overdrawn'], $run->monthOf($today));
    }

    /**
     * One of the run's deposit releases not yet rejected or void, voided (pilot plan B2.5, R37): a waiting one by the
     * accountant, an approved or paid one by the accountant where the same-day rule lets her and by the principal
     * otherwise (any day). One waiting posts nothing; one approved or paid has P20 and P21
     * reversed (`refund_voided`, `kept_voided`) and its payment from the deposit voided (P22 and each P8 reversed, its
     * allocations released), recorded by depositReleaseVoided(). Voided already (a replay), a fee refund holding part of
     * its payment (R120), and today's month closed when a reversal's own month is closed too, are valid refusals.
     */
    private static function voidDepositRelease(MoneyProperty $run): ?Step
    {
        $live = array_values(FeeDepositRelease::query()->whereKey(array_keys($run->depositReleases))->whereIn('status', DepositReleaseStatus::holdingValues())
            ->orderBy('id')->get(['id'])->map(fn (FeeDepositRelease $release): string => $release->id)->all());
        if ($live === []) {
            return null;
        }
        $releaseId = $run->pick($live);

        return new Step('void a deposit release', "void deposit release {$releaseId}", function () use ($run, $releaseId): void {
            $release = FeeDepositRelease::query()->findOrFail($releaseId);
            // The accountant wherever the same-day rule lets her (a waiting release; an approved one on the day it was
            // decided; a paid one when it was also marked paid that day: C-8, C-15), so her path runs too (final review
            // A, m27); the principal otherwise, on any day. A replay finds it void and is refused as voided already
            // before any permission is asked (ruling C-9), whoever retries it. No draw is taken here.
            $run->signInAccountant();
            if (! app(VoidDepositRelease::class)->allows($release)) {
                $run->signInPrincipal();
            }
            $status = $release->status;
            $payment = $release->fee_payment_id === null ? null : FeePayment::query()->findOrFail($release->fee_payment_id);
            $before = $payment === null || $payment->voided_at !== null ? null : $run->beforeVoid($payment);
            app(VoidDepositRelease::class)->handle($release, 'Entered by mistake');
            $run->depositReleaseVoided($release, $status, $before);
        }, [self::PERIOD_CLOSED, 'release|fees.deposit.release.void.already_voided', 'release|fees.deposit.release.void.refund_held'], null);
    }

    /** @return list<string> the run's deposit releases still waiting for a decision, by id */
    private static function depositReleasesWaiting(MoneyProperty $run): array
    {
        return array_values(FeeDepositRelease::query()->whereKey(array_keys($run->depositReleases))->where('status', DepositReleaseStatus::Requested)->orderBy('id')->get(['id'])->map(fn (FeeDepositRelease $release): string => $release->id)->all());
    }

    /**
     * A parent's payment proof (F5): a waiting claim made by factory for one of the real school's students, by mBoB or
     * MPay, on a day of the run's months up to today, for part of what they owe or up to half as much again (advance),
     * with a journal number of its own (all digits, so never one of payment()'s), then confirmed by the accountant into
     * the run's bank account through RecordPayment (P6). A replay confirms the same claim again and is refused as
     * checked already; its paid date in a closed month is a valid refusal, the claim left waiting.
     */
    private static function claim(MoneyProperty $run): Step
    {
        $on = min($run->date(), CalendarDay::of(app(SchoolClock::class)->today()));
        $student = $run->pick($run->enrolments)->student_id;
        $amount = Money::chhetrum(max(1, intdiv((Outstanding::perStudent()[$student]->chhetrum ?? 0) * $run->rng->getInt(1, 150), 100)));
        $journal = (string) (70_000_000 + FeePaymentClaim::query()->count() + 1);
        $claim = FeePaymentClaim::factory()->create([
            'student_id' => $student, 'amount' => $amount, 'method' => $run->pick([PaymentMethod::Mbob, PaymentMethod::Mpay]),
            'journal_number' => $journal, 'journal_key' => $journal, 'paid_on' => $on->toDateString(),
        ]);

        return new Step('confirm a payment claim', "claim {$claim->id} of {$amount->format()} paid on {$on->toDateString()}, confirmed", function () use ($run, $claim): void {
            $run->signInAccountant();
            $run->paid(app(ConfirmPaymentClaim::class)->handle($claim, $run->bankAccountId));
        }, [self::PAYMENT_PERIOD_CLOSED, 'form|fees.claim.not_waiting'], $run->monthOf($on));
    }

    /**
     * One of the real school's students' advance applied to their open charges as of today (C11's Needs attention
     * does this; dues generation does it for new charges), each allocation posted (P8, recorded by recordApplied()). Nothing
     * held or nothing open is done with nothing made; today's month closed, with something to apply, is a valid
     * refusal.
     */
    private static function applyAdvance(MoneyProperty $run): Step
    {
        $enrolment = $run->pick($run->enrolments);
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('apply advance', "apply advance for {$enrolment->student_id} as of {$today->toDateString()}", function () use ($run, $enrolment, $today): void {
            $run->counts['advance applied alone'] += app(ApplyAdvance::class)->handle($enrolment->student_id, $today);
            $run->recordApplied();
        }, [self::PERIOD_CLOSED], $run->monthOf($today));
    }

    /**
     * One of the payments the run has recorded voided by the principal (any day), as of today: each allocation still in
     * force released (owed again), and every journal of the payment reversed (P6, each P8 of its lines, each P9 of a
     * release made while it stood: recorded by voided()). Voided already (a replay, or picked again) is a valid
     * refusal; so is today's month closed when a journal's own month is closed too.
     */
    private static function voidPayment(MoneyProperty $run): ?Step
    {
        if ($run->payments === []) {
            return null;
        }
        $paymentId = $run->pick(array_keys($run->payments));

        return new Step('void a payment', "void payment {$paymentId}", function () use ($run, $paymentId): void {
            $run->signInPrincipal();
            $payment = FeePayment::query()->findOrFail($paymentId);
            $before = $run->beforeVoid($payment);
            app(VoidPayment::class)->handle($payment, 'The transfer was reversed');
            $run->voided($before);
        }, [self::PERIOD_CLOSED, 'payment|fees.payment.void.already_voided', 'payment|fees.payment.void.refund_held', 'payment|fees.payment.void.from_deposit'], null);
    }

    /**
     * One allocation in force of a standing payment released to advance by the accountant, today (P9, recorded by
     * released()). None while there is none. Released already (a replay) is a valid refusal; so is today's month
     * closed.
     */
    private static function release(MoneyProperty $run): ?Step
    {
        $inForce = Outstanding::allocationsInForce()->join('fee_payment_lines', 'fee_payment_lines.id', '=', 'fee_allocations.fee_payment_line_id')
            ->join('fee_payments', 'fee_payments.id', '=', 'fee_payment_lines.fee_payment_id')->whereRaw(Outstanding::STANDING)
            ->orderBy('fee_allocations.id')->get(['fee_allocations.id'])->map(fn (FeeAllocation $allocation): string => $allocation->id)->all();
        if ($inForce === []) {
            return null;
        }
        $allocationId = $run->pick(array_values($inForce));
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('release an allocation', "release allocation {$allocationId}", function () use ($run, $allocationId): void {
            $run->signInAccountant();
            app(ReleaseAllocation::class)->handle(FeeAllocation::query()->findOrFail($allocationId), 'The charge was cancelled');
            $run->released($allocationId);
            // Its plan discount made right (pilot plan F2.3): surplus in-time money moved back, then the discount taken
            // back, or given when late money went.
            $run->afterUndo([]);
        }, [self::PERIOD_CLOSED, 'allocation|fees.allocation.release.not_in_force', 'allocation|fees.allocation.release.payment_voided'], $run->monthOf($today));
    }

    /**
     * A charge added by hand by the accountant for one of the real school's enrolments, today: Miscellaneous or
     * Enrichment, up to Nu. 5,000, due within a month, under the form's id (P1, and the student's advance applied to
     * it: recorded by addedCharge()); a replay sends the same form again and must change nothing. Today's month
     * closed is a valid refusal.
     */
    private static function adHoc(MoneyProperty $run): Step
    {
        $enrolment = $run->pick($run->enrolments);
        $code = $run->pick(['MIS', 'ENR']);
        $amount = Money::ngultrum($run->rng->getInt(1, 5_000));
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $due = $today->addDays($run->rng->getInt(0, 30));
        $id = (string) Str::uuid7();

        return new Step('add an ad hoc charge', "{$code} of {$amount->format()} for {$enrolment->student_id}, due {$due->toDateString()}", function () use ($run, $enrolment, $code, $amount, $due, $id): void {
            $run->signInAccountant();
            $charge = app(AddAdHocCharge::class)->handle($enrolment->student_id, $enrolment->id, FeeHead::query()->where('code', $code)->sole()->id, $amount, $due, 'A charge by hand', id: $id);
            $run->addedCharge($charge);
        }, [self::PERIOD_CLOSED], $run->monthOf($today));
    }

    /**
     * A charge by hand on tuition for a student with a concession approved, written with a tenth of it off under that
     * concession (P3), before advance is applied: the shape of a dearer class correction (CorrectClassPrice, re-review
     * P5). None while no concession is approved. A replay sends the same id again and must change nothing.
     */
    private static function adHocConceded(MoneyProperty $run): ?Step
    {
        $conceded = FeeConcession::query()->where('status', ConcessionStatus::Approved)->orderBy('id')->get();
        if ($conceded->isEmpty()) {
            return null;
        }
        $concession = $run->pick(array_values($conceded->all()));
        $enrolment = FeeEnrolment::query()->findOrFail($concession->fee_enrolment_id)->enrolment;
        $amount = Money::ngultrum($run->rng->getInt(10, 5_000));
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $id = (string) Str::uuid7();

        return new Step('add an ad hoc charge with a concession', "tuition of {$amount->format()} for {$enrolment->student_id} less a tenth", function () use ($run, $enrolment, $concession, $amount, $today, $id): void {
            $run->signInAccountant();
            $charge = Transactions::run(fn (): FeeCharge => app(AddAdHocCharge::class)->write($enrolment->student_id, $enrolment->id, FeeHead::query()->whereKey($concession->fee_head_id), $amount, $today,
                'A charge by hand with a concession', id: $id, concessions: [$concession->id => $amount->allocate([1, 9])[0]]));
            $run->addedCharge($charge);
            $run->adjusted($charge->id, []);
        }, [self::PERIOD_CLOSED], $run->monthOf($today));
    }

    /**
     * One of the charges the run has seen with something left to cancel, cancelled by the accountant under the form's
     * id: all of what is left, or a part of it (a gross amount); at once (unpaid, in its issue month) or asked of the
     * principal, who approves it at once (recorded by adjusted(): P9 for each release, the concessions reversed, P4,
     * a concession written again). A replay sends the same form again and must change nothing. Today's month closed,
     * a charge cancelled meanwhile (by a replay of another), and the request found stale are valid refusals.
     */
    private static function cancel(MoneyProperty $run): ?Step
    {
        $open = self::chargesWith($run, 'open');
        if ($open === []) {
            return null;
        }
        $how = $run->rng->getInt(0, 2);
        // By month: one of the charges of several months (the half-yearly student's), when there is one.
        $byMonth = $how === 2 ? array_values(array_filter(array_keys($open), fn (string $id): bool => self::laterMonths($id) !== [])) : [];
        if ($byMonth !== []) {
            $chargeId = $run->pick($byMonth);

            return self::cancelStep($run, 'cancel a charge', $chargeId, null, $run->pick(self::laterMonths($chargeId)));
        }
        $chargeId = $run->pick(array_keys($open));
        $part = $how === 0 ? null : Money::chhetrum($run->rng->getInt(1, $open[$chargeId]->chhetrum));

        return self::cancelStep($run, 'cancel a charge', $chargeId, $part);
    }

    /**
     * The months after its first a charge may be cancelled from (a plan charge of several months not part cancelled
     * already: review C1); none otherwise.
     *
     * @return list<CarbonImmutable>
     */
    private static function laterMonths(string $chargeId): array
    {
        $charge = FeeCharge::query()->findOrFail($chargeId);
        if ($charge->covers_from === null || $charge->covers_to === null || ($charge->months ?? 0) < 2 || CancellationPlan::partCancelled(ChargeFactsReader::facts($charge))) {
            return [];
        }

        return array_slice(MonthRange::monthsBetween($charge->covers_from, $charge->covers_to), 1);
    }

    /**
     * One of the opening charges (C15's opening arrears) with something left to cancel, cancelled as cancel() does, all
     * of it or a part: P4 of an opening charge takes Opening balance equity back, never income (ruling C14 M2).
     */
    private static function cancelOpening(MoneyProperty $run): ?Step
    {
        $open = self::chargesWith($run, 'open', ChargeSource::Opening);
        if ($open === []) {
            return null;
        }
        $chargeId = $run->pick(array_keys($open));
        $part = $run->rng->getInt(0, 1) === 0 ? null : Money::chhetrum($run->rng->getInt(1, $open[$chargeId]->chhetrum));

        return self::cancelStep($run, 'cancel an opening charge', $chargeId, $part);
    }

    /** One of the charges carrying a concession in force, cancelled whole as cancel() does: the concession is reversed first (design 4.4). */
    private static function cancelConceded(MoneyProperty $run): ?Step
    {
        $conceded = array_values(array_unique(Outstanding::inForce()->where('fee_charge_adjustments.kind', AdjustmentKind::Concession)->whereIn('fee_charge_adjustments.fee_charge_id', array_keys($run->charges))
            ->orderBy('fee_charge_adjustments.fee_charge_id')->get()->map(fn (FeeChargeAdjustment $adjustment): string => $adjustment->fee_charge_id)->all()));
        if ($conceded === []) {
            return null;
        }

        return self::cancelStep($run, 'cancel a charge with a concession', $run->pick($conceded), null);
    }

    private static function cancelStep(MoneyProperty $run, string $operation, string $chargeId, ?Money $part, ?CarbonImmutable $fromMonth = null): Step
    {
        $id = (string) Str::uuid7();
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $what = $fromMonth !== null ? 'the months from '.$fromMonth->format('M Y') : ($part?->format() ?? 'all that is left');

        return new Step($operation, "cancel {$what} of charge {$chargeId}", function () use ($run, $chargeId, $part, $fromMonth, $id): void {
            $run->signInAccountant();
            $charge = FeeCharge::query()->findOrFail($chargeId);
            $before = self::inForce($chargeId);
            $done = app(CancelCharge::class)->handle($charge, $part, $fromMonth, 'The charge was made in error', $id);
            if ($done instanceof FeeAdjustmentRequest && $done->status === AdjustmentRequestStatus::Submitted) {
                $run->signInPrincipal();
                app(ApproveAdjustmentRequest::class)->handle($done);
            }
            $run->counts['cancellations by month'] += $fromMonth !== null ? 1 : 0;
            $run->counts['opening charges cancelled'] += $charge->source === ChargeSource::Opening ? 1 : 0;
            $run->adjusted($chargeId, $before);
        }, [self::PERIOD_CLOSED, 'charge|fees.cancel.nothing_open', 'amount|fees.cancel.more_than_open', 'from_month|fees.cancel.already_part_cancelled', 'charge|fees.adjustment.open_request', 'decision|fees.adjustment.stale'], $run->monthOf($today));
    }

    /**
     * Part or all of what is still owed on one of the run's charges, asked to be written off by the accountant under
     * the form's id and approved by the principal (P5, recorded by adjusted()). A replay sends the same form again and
     * must change nothing. Today's month closed, more than is owed by then, a request waiting, and stale are valid
     * refusals.
     */
    private static function writeOff(MoneyProperty $run): ?Step
    {
        $owed = self::chargesWith($run, 'owed');
        if ($owed === []) {
            return null;
        }
        $chargeId = $run->pick(array_keys($owed));
        $amount = Money::chhetrum($run->rng->getInt(1, $owed[$chargeId]->chhetrum));
        $id = (string) Str::uuid7();
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('write off a charge', "write off {$amount->format()} of charge {$chargeId}", function () use ($run, $chargeId, $amount, $id): void {
            $run->signInAccountant();
            $request = app(RequestWriteOff::class)->handle(FeeCharge::query()->findOrFail($chargeId), $amount, 'The family cannot pay', $id);
            if ($request->status === AdjustmentRequestStatus::Submitted) {
                $run->signInPrincipal();
                app(ApproveAdjustmentRequest::class)->handle($request);
            }
            $run->adjusted($chargeId, []);
        }, [self::PERIOD_CLOSED, 'amount|fees.writeoff.more_than_owed', 'charge|fees.adjustment.open_request', 'decision|fees.adjustment.stale'], $run->monthOf($today));
    }

    /**
     * Part or all of what one of the run's standing payment lines holds in advance, asked back by the accountant under
     * the form's id (C10b, D25); half the time the principal approves it at once. It stays waiting or approved (posting
     * nothing: the books keep the advance, and ledger:verify ties them to the advance less refunds paid only) until
     * "pay a refund" or "void a refund" picks it. None while no line holds any. A replay sends the same form again
     * and must change nothing (it approves only one still waiting). The line used meanwhile (a replay of a payment's
     * void, say) is a valid refusal.
     */
    private static function askRefund(MoneyProperty $run): ?Step
    {
        $held = [];
        foreach (FeePaymentLine::query()->whereIn('fee_payment_id', array_keys($run->payments))->orderBy('id')->get() as $line) {
            $amount = Outstanding::heldOnLine($line);
            if ($amount->isPositive()) {
                $held[$line->id] = $amount;
            }
        }
        if ($held === []) {
            return null;
        }
        $lineId = $run->pick(array_keys($held));
        $amount = Money::chhetrum($run->rng->getInt(1, $held[$lineId]->chhetrum));
        $approve = $run->rng->getInt(0, 1) === 1;
        $id = (string) Str::uuid7();

        return new Step('ask for a refund', "ask for {$amount->format()} of line {$lineId} back".($approve ? ', approved' : ''), function () use ($run, $lineId, $amount, $approve, $id): void {
            $run->signInAccountant();
            $refund = app(RequestRefund::class)->handle(FeePaymentLine::query()->findOrFail($lineId), $amount, 'Paid twice by mistake', $id);
            if ($approve && $refund->status === RefundStatus::Submitted) {
                $run->signInPrincipal();
                app(ApproveRefund::class)->handle($refund);
            }
            $run->refunds[$refund->id] = true;
        }, ['amount|fees.refund.more_than_advance', 'line|fees.refund.payment_voided'], null);
    }

    /**
     * One of the run's refunds waiting or approved, approved by the principal if it still waits, then marked paid by
     * the accountant today, by transfer from the bank or in cash from cash on hand (P10, its voucher number, recorded
     * by refundPaid()). A replay sends the same form again: the refund is paid with these details already, so
     * nothing changes (FormId). Today's month closed, and one voided meanwhile, are valid refusals.
     */
    private static function payRefund(MoneyProperty $run): ?Step
    {
        $open = FeeRefund::query()->whereIn('id', array_keys($run->refunds))->whereIn('status', [RefundStatus::Submitted, RefundStatus::Approved])->orderBy('id')->get(['id'])->map(fn (FeeRefund $refund): string => $refund->id)->all();
        if ($open === []) {
            return null;
        }
        $refundId = $run->pick(array_values($open));
        $cash = $run->rng->getInt(0, 2) === 0;
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('pay a refund', "pay refund {$refundId}".($cash ? ' in cash' : ' by transfer'), function () use ($run, $refundId, $cash, $today): void {
            $refund = FeeRefund::query()->findOrFail($refundId);
            if ($refund->status === RefundStatus::Submitted) {
                $run->signInPrincipal();
                app(ApproveRefund::class)->handle($refund);
            }
            $run->signInAccountant();
            app(MarkRefundPaid::class)->handle($refund, $cash ? RefundMethod::Cash : RefundMethod::BankTransfer, $cash ? $run->cashAccountId : $run->bankAccountId,
                $cash ? null : 'TR-'.strtoupper(substr(str_replace('-', '', $refundId), -10)), $today);
            $run->refundPaid($refundId, $cash);
        }, ['paid_on|fees.refund.period_closed', 'refund|fees.refund.not_approved', 'paid_from_account_id|fees.refund.cash_overdrawn'], $run->monthOf($today));
    }

    /**
     * One of the run's refunds not yet void or rejected, voided by the accountant: one waiting or approved posts
     * nothing; a paid one has its P10 reversed (`voided`, recorded by refundVoided()). Voided already (a replay) is a
     * valid refusal; so is today's month closed when the reversal's own month is closed too.
     */
    private static function voidRefund(MoneyProperty $run): ?Step
    {
        $live = FeeRefund::query()->whereIn('id', array_keys($run->refunds))->whereIn('status', RefundStatus::holding())->orderBy('id')->get(['id'])->map(fn (FeeRefund $refund): string => $refund->id)->all();
        if ($live === []) {
            return null;
        }
        $refundId = $run->pick(array_values($live));

        return new Step('void a refund', "void refund {$refundId}", function () use ($run, $refundId): void {
            $run->signInAccountant();
            $refund = FeeRefund::query()->findOrFail($refundId);
            $paid = $refund->status === RefundStatus::Paid;
            app(VoidRefund::class)->handle($refund, 'The family asked to keep it as credit');
            $run->refundVoided($refundId, $paid);
        }, [self::PERIOD_CLOSED, 'refund|fees.refund.void.already_voided'], null);
    }

    /**
     * One of the run's students still in the school leaves (SaveStudent), their dues first generated to today (P1, as
     * the generate operation does), on a day in the first half of the time from the start of their current placement to
     * the end of last month: dues stop at the leaving month (or, on a seed charging leavers through the half-year, pilot
     * plan F3.1, at its end); the leave itself posts nothing. None while every one has left.
     */
    private static function leave(MoneyProperty $run): ?Step
    {
        $active = array_values(array_filter(array_map(fn (Enrolment $e): Enrolment => Enrolment::query()->with('currentPlacement')->findOrFail($e->id), $run->enrolments), fn (Enrolment $e): bool => $e->status === EnrolmentStatus::Active && $e->currentPlacement !== null));
        if ($active === []) {
            return null;
        }
        $enrolment = $run->pick($active);
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $from = CalendarDay::of(CarbonImmutable::parse((string) $enrolment->currentPlacement?->starts_on->toDateString()));
        if ($from->greaterThan($today)) {
            return null;
        }
        // By the end of last month, in the first half of that time: their dues are generated to today first, so later
        // months are charged to settle, and there is time to come back.
        $until = $today->startOfMonth()->subDay();
        if ($until->lessThan($from)) {
            return null;
        }
        $on = $from->addDays($run->rng->getInt(0, intdiv((int) $from->diffInDays($until), 2)));

        return new Step('a student leaves', "student {$enrolment->student_id} leaves on {$on->toDateString()}", function () use ($run, $enrolment, $on): void {
            $student = Student::query()->findOrFail($enrolment->student_id);
            // Left already (a replay): nothing to do.
            if ($student->status !== StudentStatus::Left) {
                $run->signInAccountant();
                app(GenerateDues::class)->handle($enrolment->id, CalendarDay::of(app(SchoolClock::class)->today()));
                $run->generated($enrolment);
                app(SaveStudent::class)->handle(['status' => 'left', 'left_on' => $on->toDateString()], $student);
            }
        }, [self::PERIOD_CLOSED], null);
    }

    /**
     * One of the run's leavers settled by the accountant (SettleLeaver), each request it writes approved by the principal
     * (stale when paid since: a valid refusal), every adjustment recorded (adjusted()). Settling again does nothing.
     * Never the run's away student (MoneyProperty::$awayStudent, C16): a leaver this step settles comes back to months
     * to re-issue, and one it never settles comes back to months away to settle (settleAway()), so a run can do both.
     */
    private static function settle(MoneyProperty $run): ?Step
    {
        $settled = array_values(array_filter($run->enrolments, fn (Enrolment $e): bool => $e->id !== $run->awayStudent->id));
        $left = array_values(array_filter(array_map(fn (Enrolment $e): Enrolment => Enrolment::query()->findOrFail($e->id), $settled), fn (Enrolment $e): bool => $e->status === EnrolmentStatus::Left
            && FeeEnrolment::query()->where('enrolment_id', $e->id)->exists()));
        if ($left === []) {
            return null;
        }
        $enrolment = $run->pick($left);
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('settle a leaver', "settle the leaver {$enrolment->student_id}", function () use ($run, $enrolment): void {
            $before = self::inForceOf($enrolment);
            // A charge with a plan discount in force and no concession is paid in time less the discount, which is less
            // than any month's share, so nothing on it is owed and no month of it can go without releasing money paid: a
            // settlement never cancels, asks or takes back anything there (F2.3 review I2, pilot plan R198), under either
            // rule. (With a large concession a month's net can be under the discount, and R31's take-back may apply.)
            $discounted = self::discountedOf(array_keys($before));
            $touched = fn (): int => FeeChargeAdjustment::query()->whereIn('fee_charge_id', $discounted)->where('kind', AdjustmentKind::Cancellation)->count()
                + FeeAdjustmentRequest::query()->whereIn('fee_charge_id', $discounted)->count();
            $untouched = $touched();
            // Of those, the ones the settlement reads (a month after the one charged through): only these test R198.
            $read = array_values(array_intersect($discounted, LeaverCharges::toSettle(Enrolment::query()->findOrFail($enrolment->id))->get()->map(fn (FeeCharge $charge): string => $charge->id)->all()));
            try {
                $run->signInAccountant();
                $made = app(SettleLeaver::class)->handle(FeeEnrolment::query()->where('enrolment_id', $enrolment->id)->sole(), 'Left the school');
                $run->signInPrincipal();
                // This student's requests only: another's left waiting (stale when it was asked) is not this step's to approve.
                foreach (FeeAdjustmentRequest::query()->whereNotNull('leaving_from')->whereIn('fee_charge_id', array_keys($before))->where('status', AdjustmentRequestStatus::Submitted)->orderBy('id')->get() as $request) {
                    app(ApproveAdjustmentRequest::class)->handle($request);
                }
                Assert::assertSame($untouched, $touched(), 'A leaver\'s settlement cancelled or asked to cancel on a charge whose plan discount was in force.');
                Assert::assertSame($discounted, self::discountedOf($discounted), 'A leaver\'s settlement took back a plan discount.');
                // Pilot plan F3.1: a settlement under the half-year rule, and a half-year leaver who keeps a discount.
                if (app(Settings::class)->string(LeaverChargedThrough::SETTING) === LeaverChargedThrough::HalfYear->value) {
                    $run->counts['leavers settled under the half-year rule'] += $made > 0 ? 1 : 0;
                    $run->counts['plan discounts kept by a half-year leaver'] += $read === [] ? 0 : 1;
                }
            } finally {
                foreach ($before as $chargeId => $allocations) {
                    $run->adjusted($chargeId, $allocations);
                }
            }
        }, [self::PERIOD_CLOSED, 'decision|fees.adjustment.stale'], $run->monthOf($today));
    }

    /**
     * One of the run's students who left comes back (ReadmitStudent) into the section they were last in, on a day after
     * their last placement ended, to today: in the month left, the month after or later (the away student, never
     * settled, later three times in four). Nothing posts; the months cancelled are re-issued by reissue(), the months away
     * of a student not settled first are settled by settleAway().
     */
    private static function readmit(MoneyProperty $run): ?Step
    {
        $left = array_values(array_filter(array_map(fn (Enrolment $e): Enrolment => Enrolment::query()->with('placements')->findOrFail($e->id), $run->enrolments), fn (Enrolment $e): bool => $e->status === EnrolmentStatus::Left));
        if ($left === []) {
            return null;
        }
        $enrolment = $run->pick($left);
        $last = $enrolment->placements->sortBy(fn (EnrolmentPlacement $p): string => $p->starts_on->toDateString())->last();
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        if ($last === null || $last->ends_on === null) {
            return null;
        }
        $from = CalendarDay::of(CarbonImmutable::parse($last->ends_on->toDateString()))->addDay();
        if ($from->greaterThan($today)) {
            return null;
        }
        // In the month they left, the month after, or after a whole month away at least (so a student re-admitted
        // before being settled has months away to settle, C12 review I2), each as the calendar allows (C16 carry 4,
        // C12 N1: a return always late left the re-issue of a month just cancelled untried); any day to today when the
        // one drawn is not possible yet or any more, counted by the month it lands in.
        $leftIn = $from->subDay()->startOfMonth();
        // The away student, whom settle() never settles, comes back later three times in four (ruling C16 M7): months
        // away to settle; the fourth time as any other.
        $late = $enrolment->id === $run->awayStudent->id && $run->rng->getInt(1, 4) <= 3;
        [$earliest, $latest] = match ($late ? 2 : $run->rng->getInt(0, 2)) {
            0 => [$from, $leftIn->endOfMonth()->startOfDay()],
            1 => [max($from, $leftIn->addMonth()), $leftIn->addMonth()->endOfMonth()->startOfDay()],
            default => [max($from, $leftIn->addMonths(2)), $today],
        };
        $latest = min($latest, $today);
        if ($earliest->greaterThan($latest)) {
            [$earliest, $latest] = [$from, $today];
        }
        $on = $earliest->addDays($run->rng->getInt(0, (int) $earliest->diffInDays($latest)));
        $when = match (true) {
            $on->lessThan($leftIn->addMonth()) => 'returns in the month left',
            $on->lessThan($leftIn->addMonths(2)) => 'returns the month after',
            default => 'returns later',
        };

        return new Step('a student comes back', "student {$enrolment->student_id} comes back on {$on->toDateString()} ({$when})", function () use ($run, $enrolment, $last, $on, $when): void {
            $student = Student::query()->findOrFail($enrolment->student_id);
            // Back already (a replay): nothing to do.
            if ($student->status === StudentStatus::Left) {
                $run->signInAccountant();
                app(ReadmitStudent::class)->handle($student, Section::query()->findOrFail($last->section_id), $on);
                $run->counts[$when]++;
            }
        }, [], null);
    }

    /**
     * A returned student's cancelled months charged again from the month they came back (ReissueCancelledMonths), the
     * months away cancelled again, the concessions given back; every adjustment recorded. Again: nothing to re-issue,
     * a valid refusal (a replay).
     */
    private static function reissue(MoneyProperty $run): ?Step
    {
        $listed = NeedsAttention::readmitted();
        if ($listed === []) {
            return null;
        }
        $feId = $run->pick(array_keys($listed));
        $back = $listed[$feId]['back'];
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('re-issue a returned student\'s months', "re-issue fee enrolment {$feId} from {$back->toDateString()}", function () use ($run, $feId, $back): void {
            $fe = FeeEnrolment::query()->findOrFail($feId);
            $before = self::inForceOf(Enrolment::query()->findOrFail($fe->enrolment_id));
            try {
                $run->signInAccountant();
                app(ReissueCancelledMonths::class)->handle($fe, $back, 'Came back');
            } finally {
                foreach ($before as $chargeId => $allocations) {
                    $run->adjusted($chargeId, $allocations);
                }
            }
        }, [self::PERIOD_CLOSED, 'from_month|fees.reissue.nothing', 'enrolment|fees.reissue.not_active'], $run->monthOf($today));
    }

    /**
     * A student who came back before being settled has the months away settled (SettleAwayMonths, C11 M6, C12 review
     * I2), each request it writes approved by the principal (stale when paid since: a valid refusal), every adjustment
     * recorded. Again: nothing more (a replay).
     */
    private static function settleAway(MoneyProperty $run): ?Step
    {
        $listed = NeedsAttention::away();
        if ($listed === []) {
            return null;
        }
        $feId = $run->pick(array_keys($listed));
        $today = CalendarDay::of(app(SchoolClock::class)->today());

        return new Step('settle a returned student\'s months away', "settle the months away of fee enrolment {$feId}", function () use ($run, $feId): void {
            $fe = FeeEnrolment::query()->findOrFail($feId);
            $before = self::inForceOf(Enrolment::query()->findOrFail($fe->enrolment_id));
            try {
                $run->signInAccountant();
                app(SettleAwayMonths::class)->handle($fe, 'Away and back');
                $run->signInPrincipal();
                // This student's requests only: another's left waiting (stale when it was asked) is not this step's to approve.
                foreach (FeeAdjustmentRequest::query()->whereNotNull('leaving_to')->whereIn('fee_charge_id', array_keys($before))->where('status', AdjustmentRequestStatus::Submitted)->orderBy('id')->get() as $request) {
                    app(ApproveAdjustmentRequest::class)->handle($request);
                }
            } finally {
                foreach ($before as $chargeId => $allocations) {
                    $run->adjusted($chargeId, $allocations);
                }
            }
        }, [self::PERIOD_CLOSED, 'decision|fees.adjustment.stale', 'enrolment|fees.away.none'], $run->monthOf($today));
    }

    /**
     * Of $chargeIds, those with a plan discount in force and no concession in force, in id order.
     *
     * @param  list<string>  $chargeIds
     * @return list<string>
     */
    private static function discountedOf(array $chargeIds): array
    {
        $ofKind = fn (AdjustmentKind $kind): array => array_values(array_unique(Outstanding::inForce()->where('fee_charge_adjustments.kind', $kind)
            ->whereIn('fee_charge_adjustments.fee_charge_id', $chargeIds)->orderBy('fee_charge_adjustments.fee_charge_id')->get()
            ->map(fn (FeeChargeAdjustment $adjustment): string => $adjustment->fee_charge_id)->all()));

        return array_values(array_diff($ofKind(AdjustmentKind::PlanDiscount), $ofKind(AdjustmentKind::Concession)));
    }

    /**
     * Each of $enrolment's charges the run has seen, with its allocations in force (what adjusted() is given).
     *
     * @return array<string, list<string>>
     */
    private static function inForceOf(Enrolment $enrolment): array
    {
        $before = [];
        foreach (FeeCharge::query()->where('enrolment_id', $enrolment->id)->orderBy('id')->get(['id']) as $charge) {
            $before[$charge->id] = self::inForce($charge->id);
        }

        return $before;
    }

    /**
     * The run's charges (of $source only, when given) with something left, by id: `open` (not cancelled or written off:
     * CancellationPlan::open) or `owed` (Queries\Outstanding); those at nothing left out. In the charges' id order
     * either way, so a pick by position is the same every run: Outstanding::of() answers in no order (its read has no
     * ORDER BY), which let seed 143 write off a different charge from one run to the next.
     *
     * @return array<string, Money>
     */
    private static function chargesWith(MoneyProperty $run, string $what, ?ChargeSource $source = null): array
    {
        $charges = FeeCharge::query()->whereIn('id', array_keys($run->charges))->when($source !== null, fn ($query) => $query->where('source', $source))->orderBy('id')->get();
        $left = [];
        if ($what === 'owed') {
            $owed = Outstanding::of($charges);
            foreach ($charges as $charge) {
                $left[$charge->id] = $owed[$charge->id] ?? Money::zero();
            }
        } else {
            foreach ($charges as $charge) {
                $left[$charge->id] = CancellationPlan::open(ChargeFactsReader::facts($charge));
            }
        }

        return array_filter($left, fn (Money $amount): bool => $amount->isPositive());
    }

    /**
     * The ids of $chargeId's allocations in force.
     *
     * @return list<string>
     */
    private static function inForce(string $chargeId): array
    {
        return array_values(Outstanding::allocationsInForce()->where('fee_allocations.fee_charge_id', $chargeId)->orderBy('fee_allocations.id')->get()->map(fn (FeeAllocation $allocation): string => $allocation->id)->all());
    }

    /**
     * A month closed by the accountant through the checklist (G4): mostly the next one in order (the earliest open month
     * of the run), now and then any of the seven, which is refused as out of order or closed already when it is not
     * the next. One draw, as before G4. Every warning is given a reason (kept only for those that fail); a blocking
     * check that fails (dues still to generate, a draft left waiting, months away to settle) is a valid refusal. Before
     * closing the switch-over month the accountant settles the opening check when it is not (settleOpening()), as the
     * close requires; the run's own opening operations rarely leave it settled. CLOSE_WARNINGS is the run's list of the
     * warnings: a new warning would be refused as needing a reason, an unlisted refusal, and fail the run loudly. A month
     * whose last day has not passed (July, today's month, or one picked after it) is refused as not ended, a valid
     * refusal only for such a month, and a month that closes must have ended (G fix wave A: a month closes only after
     * its last day; both directions, wave A re-review m5); the draw is unchanged, so
     * the run still asks for July now and then and is refused.
     */
    private static function close(MoneyProperty $run): Step
    {
        $count = count($run->months);
        $roll = $run->rng->getInt(0, 3 * $count - 1);
        $next = array_values(array_filter($run->months, fn (FiscalPeriod $month): bool => $month->fresh()?->status === PeriodStatus::Open))[0] ?? null;
        $month = $roll < $count || $next === null ? $run->months[$roll % $count] : $next;

        return new Step('close a month', "close {$month->starts_on->format('M Y')}", function () use ($run, $month): void {
            $run->signInAccountant();
            if ($month->starts_on->toDateString() === self::SWITCH_OVER && $month->fresh()?->status === PeriodStatus::Open && ! OpeningReads::settled()) {
                self::settleOpening($run);
            }
            $run->counts['month closes tried']++;
            try {
                app(ClosePeriod::class)->handle($month, array_fill_keys(self::CLOSE_WARNINGS, 'Checked by the accountant at the close'));
            } catch (FieldError $refused) {
                self::closeBlocked($run, $month, $refused);

                throw $refused;
            }
            // The other direction of the not-ended rule (wave A re-review m5): a month that closed had ended.
            Assert::assertTrue($month->ends_on->toDateString() < app(SchoolClock::class)->today()->toDateString(), "{$month->starts_on->format('M Y')} closed before its last day had passed.");
            $run->counts['months closed']++;
        }, ['period|ledger.period.already_closed', 'form|ledger.close.blocked', 'form|ledger.close.not_ended'], $month);
    }

    /**
     * Why a close was refused as blocked (G4 review minor 1), counted, so a seed that never closes a month says why:
     * by each blocking check that failed, read again from the checklist (which writes nothing): the opening check not
     * settled (and settleOpening() counts when it gave up on it), an earlier month still open (a month picked out of
     * order), or another check (dues still to generate, a draft waiting, months away to settle).
     */
    private static function closeBlocked(MoneyProperty $run, FiscalPeriod $month, FieldError $refused): void
    {
        if ($refused->messageKey === 'ledger.close.not_ended') {
            // Valid only for a month whose last day is today or later.
            Assert::assertTrue($month->ends_on->toDateString() >= app(SchoolClock::class)->today()->toDateString(), "{$month->starts_on->format('M Y')} has ended, yet its close was refused as not ended.");
            $run->counts['closes refused as not ended']++;

            return;
        }
        if ($refused->messageKey !== 'ledger.close.blocked') {
            return;
        }
        foreach (app(CloseChecklist::class)->run($month) as $result) {
            if ($result->blocks && ! $result->passed) {
                $run->counts[match ($result->name) {
                    'ledger.opening_settled' => 'closes blocked by the opening',
                    'ledger.earlier_closed' => 'closes blocked by an earlier month open',
                    default => 'closes blocked by another check',
                }]++;
            }
        }
    }

    /**
     * A manual journal by the accountant (L3, P18): a draft of up to Nu. 20,000 between two of MANUAL_PAIRS' accounts,
     * dated in one of the run's months, saved and posted. The draft is made once: a replay posts the same one again,
     * which is refused as posted already. A closed month is a valid refusal (the draft then stays a draft), and so is a
     * date after today (late in the run's last month: phase L ruling m1).
     */
    private static function manualJournal(MoneyProperty $run): Step
    {
        [$debit, $credit] = $run->pick(self::MANUAL_PAIRS);
        $amount = Money::chhetrum($run->rng->getInt(1, 2_000_000));
        $date = $run->date();
        $draftId = null;

        return new Step('post a manual journal', "manual journal of {$amount->format()}, {$debit} from {$credit}, on {$date->toDateString()}", function () use ($run, $debit, $credit, $amount, $date, &$draftId): void {
            $run->signInAccountant();
            $draft = $draftId === null
                ? app(SaveJournalDraft::class)->handle(null, $date, 'A correction', [
                    ['account_id' => LedgerAccount::query()->where('code', $debit)->sole()->id, 'side' => Side::Debit, 'amount' => $amount, 'party' => null, 'memo' => null],
                    ['account_id' => LedgerAccount::query()->where('code', $credit)->sole()->id, 'side' => Side::Credit, 'amount' => $amount, 'party' => null, 'memo' => null],
                ], null)
                : JournalDraft::query()->findOrFail($draftId);
            $draftId = $draft->id;
            $ref = app(PostManualJournal::class)->handle($draft);
            $run->expectedJournals[PostManualJournal::SOURCE_TYPE." {$draft->id} ".PostManualJournal::EVENT] = 1;
            $run->manualJournals[$ref->id] = $draft->id;
        }, [self::PERIOD_CLOSED, 'form|ledger.manual.not_a_draft', 'entry_date|ledger.manual.date_future'], $run->monthOf($date));
    }

    /**
     * One of the run's manual journals not yet reversed, reversed by the accountant with a reason (L3): dated the
     * original's day while its month is open, else today. None while there is none. Reversed already (a replay) is a
     * valid refusal; so is a closed month.
     */
    private static function reverseManual(MoneyProperty $run): ?Step
    {
        if ($run->manualJournals === []) {
            return null;
        }
        $journalId = $run->pick(array_keys($run->manualJournals));
        $draftId = $run->manualJournals[$journalId];

        return new Step('reverse a manual journal', "reverse manual journal {$journalId}", function () use ($run, $journalId, $draftId): void {
            $run->signInAccountant();
            app(ReverseJournal::class)->handle($journalId, 'Entered twice');
            $run->expectedJournals[PostManualJournal::SOURCE_TYPE." {$draftId} ".ReverseJournal::EVENT] = 1;
            unset($run->manualJournals[$journalId]);
            $run->counts['manual journals reversed']++;
        }, [self::PERIOD_CLOSED, 'journal|ledger.reverse.already_reversed'], null);
    }

    /**
     * The opening journal by the accountant (L4, P19): the old books' figures typed (the bank, equipment, a loan and
     * accumulated surplus, each up to Nu. 50,000, so they rarely balance; and a receivable figure, compared only), then
     * posted, dated 1 January 2027 with what they differ by on opening equity. Valid only while January is open, and
     * while no opening journal is in force (the figures are then refused, review 5a); so is a replay.
     */
    private static function openingJournal(MoneyProperty $run): Step
    {
        $figure = fn (string $code, Side $side): array => ['account_id' => LedgerAccount::query()->where('code', $code)->sole()->id, 'side' => $side, 'amount' => Money::chhetrum($run->rng->getInt(1, 5_000_000))];
        $figures = [$figure('1100', Side::Debit), $figure('1510', Side::Debit), $figure('2500', Side::Credit), $figure('3100', Side::Credit), $figure('1200', Side::Debit)];
        $total = Money::sum(array_map(fn (array $typed): Money => $typed['amount'], $figures));

        return new Step('post the opening journal', "opening journal from figures of {$total->format()} in all", function () use ($run, $figures): void {
            $run->signInAccountant();
            app(SaveOpeningFigures::class)->handle($figures);
            $ref = app(PostOpeningJournal::class)->handle();
            $entryId = Journal::query()->findOrFail($ref->id)->source_id;
            $run->expectedJournals[OpeningEntry::SOURCE_TYPE." {$entryId} ".OpeningEntry::EVENT] = 1;
            $run->openingJournals[$ref->id] = $entryId;
        }, ['form|ledger.opening.month_closed', 'form|ledger.opening.posted_locked', 'form|ledger.opening.already_posted', 'figures|ledger.outstanding.figure_fixed'], $run->monthOf(CarbonImmutable::parse('2027-01-01')));
    }

    /**
     * The bank's (1100) outstanding items at switch-over recorded by the accountant (Phase F review I-3): one to three
     * cheques not yet presented and deposits not yet credited, up to Nu. 5,000 each, dated before the switch-over,
     * with the statement balance worked out from the bank's typed figure as it then stands, so the list ties. Each item
     * posts its own journal and, when they do not net to nothing, the list one more (kind opening). Valid only while the
     * switch-over month is open, and once while a list stands on the bank (a replay is refused so).
     */
    private static function outstandingItems(MoneyProperty $run): Step
    {
        $items = [];
        foreach (range(1, $run->rng->getInt(1, 3)) as $n) {
            $items[] = [
                'date' => CarbonImmutable::parse('2026-12-31')->subDays($run->rng->getInt(0, 20)),
                'reference' => "CHQ-{$n}",
                'description' => 'Outstanding at switch-over',
                'direction' => $run->pick(OutstandingDirection::cases()),
                'amount' => Money::chhetrum($run->rng->getInt(1, 500_000)),
            ];
        }

        return new Step('record outstanding items at switch-over', count($items).' items outstanding on the bank', function () use ($run, $items): void {
            $run->signInAccountant();
            $bank = LedgerAccount::query()->where('code', '1100')->sole();
            $figure = OpeningFigure::query()->where('account_id', $bank->id)->first();
            $statement = $figure === null ? Money::zero() : $figure->debit_amount->minusAllowingNegative($figure->credit_amount);
            foreach ($items as $item) {
                $statement = $item['direction'] === OutstandingDirection::In ? $statement->minusAllowingNegative($item['amount']) : $statement->plus($item['amount']);
            }
            $list = app(RecordOutstandingItems::class)->handle($bank->id, $statement, $items);
            foreach (self::outstandingSources($list) as $source) {
                $run->expectedJournals["{$source} ".RecordOutstandingItems::EVENT] = 1;
            }
            $run->outstandingLists[$list->id] = true;
        }, ['form|ledger.opening.month_closed', 'account|ledger.outstanding.already'], $run->monthOf(CarbonImmutable::parse('2027-01-01')));
    }

    /**
     * A standing list of outstanding items voided by the accountant with a reason (Phase F review I-3): every journal
     * it posted reversed, on the switch-over date, so valid only while that month is open. Voided already (a replay) is
     * a valid refusal.
     */
    private static function voidOutstanding(MoneyProperty $run): ?Step
    {
        if ($run->outstandingLists === []) {
            return null;
        }
        $listId = $run->pick(array_keys($run->outstandingLists));

        return new Step('void outstanding items', "void outstanding list {$listId}", function () use ($run, $listId): void {
            $run->signInAccountant();
            $list = OutstandingList::query()->findOrFail($listId);
            app(VoidOutstandingItems::class)->handle($list, 'Recorded wrong');
            foreach (self::outstandingSources($list) as $source) {
                $run->expectedJournals["{$source} ".VoidOutstandingItems::EVENT] = 1;
            }
            unset($run->outstandingLists[$listId]);
        }, ['form|ledger.opening.month_closed', 'list|ledger.outstanding.void.already_voided'], $run->monthOf(CarbonImmutable::parse('2027-01-01')));
    }

    /**
     * The sources a list posted under, as "source type source id": each item's, and the list's own when its items do
     * not net to nothing.
     *
     * @return list<string>
     */
    private static function outstandingSources(OutstandingList $list): array
    {
        $sources = [];
        $net = 0;
        foreach (OutstandingItem::query()->where('outstanding_list_id', $list->id)->get() as $item) {
            $sources[] = OutstandingItem::SOURCE_TYPE." {$item->id}";
            $net += $item->direction === OutstandingDirection::In ? $item->amount->chhetrum : -$item->amount->chhetrum;
        }

        return $net === 0 ? $sources : [...$sources, OutstandingList::SOURCE_TYPE." {$list->id}"];
    }

    /**
     * The opening journal in force reversed by the accountant with a reason (L4): dated the switch-over date, so valid
     * only while January is open. None while there is none. Reversed already (a replay) is a valid refusal.
     */
    private static function reverseOpening(MoneyProperty $run): ?Step
    {
        if ($run->openingJournals === []) {
            return null;
        }
        $journalId = $run->pick(array_keys($run->openingJournals));
        $entryId = $run->openingJournals[$journalId];

        return new Step('reverse the opening journal', "reverse opening journal {$journalId}", function () use ($run, $journalId, $entryId): void {
            $run->signInAccountant();
            app(ReverseJournal::class)->handle($journalId, 'The figures were typed wrong');
            $run->expectedJournals[OpeningEntry::SOURCE_TYPE." {$entryId} ".ReverseJournal::EVENT] = 1;
            unset($run->openingJournals[$journalId]);
        }, ['journal|ledger.opening.month_closed', 'journal|ledger.reverse.already_reversed'], $run->monthOf(CarbonImmutable::parse('2027-01-01')));
    }

    /**
     * A supplier's bill by the accountant (E2a): one or two lines on BILL_ACCOUNTS, at the approval limit, below it or
     * above it (each a third of the time), dated in one of the run's months, with its photo; saved, then submitted. At
     * or below the limit it is approved at once (P11, on its bill date while that month is open, else today); above it,
     * it waits for the principal, or above the principal's limit (three times the approval limit in the property school,
     * pilot plan B1.1) for the director. The bill is made once: a replay submits it again, refused as no longer a draft. A date
     * after today is a valid refusal (it then stays a draft), and so is a closed month for today too.
     */
    private static function addBill(MoneyProperty $run): Step
    {
        // D40: the school's approval limit, as the property school keeps it (the setting's default).
        $limit = app(Settings::class)->money(Bill::APPROVAL_LIMIT_SETTING)->chhetrum;
        $kind = $run->rng->getInt(1, 3);
        $total = match ($kind) {
            1 => Money::chhetrum($limit),
            2 => Money::chhetrum($run->rng->getInt(100, $limit - 1)),
            default => Money::chhetrum($run->rng->getInt($limit + 1, 4 * $limit)),
        };
        $split = $total->chhetrum > 1 && $run->rng->getInt(0, 1) === 1 ? $run->rng->getInt(1, $total->chhetrum - 1) : null;
        $amounts = $split === null ? [$total] : [Money::chhetrum($split), $total->minus(Money::chhetrum($split))];
        $parts = array_map(fn (Money $amount): array => [$run->pick(self::BILL_ACCOUNTS), $amount], $amounts);
        $supplierId = $run->pick($run->suppliers);
        $date = $run->date();
        $billId = null;

        return new Step('add a bill', "bill of {$total->format()} dated {$date->toDateString()}", function () use ($run, $parts, $supplierId, $date, $kind, &$billId): void {
            $run->signInAccountant();
            $bill = $billId === null ? null : Bill::query()->findOrFail($billId);
            if ($bill === null) {
                $lines = [];
                foreach ($parts as [$code, $amount]) {
                    $lines[] = ['expense_account_id' => LedgerAccount::query()->where('code', $code)->sole()->id, 'description' => 'Supplies', 'amount' => $amount];
                }
                $bill = app(SaveBill::class)->handle(null, $supplierId, null, $date, null, 'Supplies for the school', $lines, UploadedFile::fake()->createWithContent('bill.pdf', Pdf::bytes('bill')));
                $billId = $bill->id;
                $run->bills[$bill->id] = true;
            }
            app(SubmitBill::class)->handle($bill);
            // At or below the limit, submitting approves it (D40): a bill at the limit that waits is a failure.
            if ($kind !== 3 && $bill->status !== BillStatus::Approved) {
                throw new LogicException("A bill of {$bill->total_amount->format()}, not above the limit, was not approved when it was submitted.");
            }
            $run->counts['bills at the limit'] += $kind === 1 ? 1 : 0;
            if ($bill->status === BillStatus::Approved) {
                $run->counts['bills approved on submit']++;
                self::billApproved($run, $bill);
            } else {
                $run->counts[$bill->approval_tier === BillApprovalTier::High ? 'bills sent to a director' : 'bills sent to the principal']++;
            }
        }, [self::PERIOD_CLOSED, 'form|payables.bill.not_a_draft', 'bill_date|payables.bill.date_future'], null);
    }

    /**
     * One of the run's bills waiting for a decision, approved by the decider of its tier (E2a; pilot plan B1.1): P11, on its bill date while that month
     * is open, else today. None while none waits. Decided already (a replay) is a valid refusal; so is a closed month
     * for today too.
     */
    private static function approveBill(MoneyProperty $run): ?Step
    {
        $billId = self::billWaiting($run);
        if ($billId === null) {
            return null;
        }

        return new Step('approve a bill', "approve bill {$billId}", function () use ($run, $billId): void {
            $bill = Bill::query()->findOrFail($billId);
            $run->signInDeciderOf($bill);
            self::billApproved($run, app(ApproveBill::class)->handle($bill));
        }, [self::PERIOD_CLOSED, 'decision|payables.bill.not_submitted'], null);
    }

    /** One of the run's bills waiting for a decision, rejected by the decider of its tier with a reason (E2a). Nothing posts. */
    private static function rejectBill(MoneyProperty $run): ?Step
    {
        $billId = self::billWaiting($run);
        if ($billId === null) {
            return null;
        }
        $month = $run->monthOf(Bill::query()->findOrFail($billId)->bill_date);

        return new Step('reject a bill', "reject bill {$billId}", function () use ($run, $billId): void {
            $bill = Bill::query()->findOrFail($billId);
            $run->signInDeciderOf($bill);
            app(RejectBill::class)->handle($bill, 'Not what was ordered');
        }, ['decision|payables.bill.not_submitted'], $month);
    }

    /**
     * One of the run's bills voided (E2b), with a reason: an approved one (an opening bill too) by its tier's decider, none
     * of its makers, its journal reversed under `voided`, on its day while that month is open, else today (ruling I1:
     * an opening bill's too), checked here; a draft or one waiting withdrawn by the accountant who made it, posting
     * nothing (review m3). None while no bill is approved, waiting or a draft. Void already (a replay) is a valid
     * refusal, and so is a closed month for today too.
     */
    private static function voidBill(MoneyProperty $run): ?Step
    {
        $open = self::billIds($run, BillStatus::Approved, BillStatus::Submitted, BillStatus::Draft);
        if ($open === []) {
            return null;
        }
        $billId = $run->pick($open);

        return new Step('void a bill', "void bill {$billId}", function () use ($run, $billId): void {
            $bill = Bill::query()->findOrFail($billId);
            $approved = $bill->status === BillStatus::Approved;
            $approved ? $run->signInDeciderOf($bill) : $run->signInAccountant();
            // Design 3.14: the reversal lands on the journal's day while its month is open, else on today.
            $original = $bill->entry_date;
            $expected = $original !== null && app(Periods::class)->isOpen($original) ? $original->toDateString() : app(SchoolClock::class)->today()->toDateString();
            app(VoidBill::class)->handle($bill, 'Entered by mistake');
            if ($approved) {
                $run->payables->billVoided($bill);
                $on = Journal::query()->where('source_type', BillApproved::SOURCE_TYPE)->where('source_id', $billId)->where('source_event', VoidBill::EVENT)->sole()->entry_date->toDateString();
                if ($on !== $expected) {
                    throw new LogicException("Bill {$billId}'s void was reversed on {$on}, not {$expected}.");
                }
                $run->expectedJournals[BillApproved::SOURCE_TYPE." {$billId} ".VoidBill::EVENT] = 1;
                $run->counts['approved bills voided']++;
                $run->counts['opening bills voided'] += $bill->is_opening ? 1 : 0;
            } else {
                $run->counts['bills withdrawn']++;
            }
        }, [self::PERIOD_CLOSED, 'form|payables.bill.not_voidable', 'bill|payables.bill.void.paid'], null);
    }

    /**
     * A supplier's opening bill by the accountant (E2b, P12): up to Nu. 50,000, dated in the old books' last months and
     * due up to two months later, posted on the switch-over date (1 January 2027) against opening balance equity. Valid
     * only while January is open. Its form id is fixed when the step is made, so a replay returns the same bill.
     */
    private static function openingBill(MoneyProperty $run): Step
    {
        $amount = Money::chhetrum($run->rng->getInt(1, 5_000_000));
        $billDate = CarbonImmutable::parse('2026-09-01')->addDays($run->rng->getInt(0, 121));
        $dueOn = $billDate->addDays($run->rng->getInt(0, 60));
        $supplierId = $run->pick($run->suppliers);
        $id = (string) Str::uuid7();

        return new Step('add an opening bill', "opening bill of {$amount->format()} dated {$billDate->toDateString()}", function () use ($run, $amount, $billDate, $dueOn, $supplierId, $id): void {
            $run->signInAccountant();
            $bill = app(RecordOpeningBill::class)->handle($supplierId, null, $billDate, $dueOn, $amount, 'Owed in the old books', $id);
            $run->bills[$bill->id] = true;
            $run->payables->billPosted($bill);
            $run->expectedJournals[BillApproved::SOURCE_TYPE." {$bill->id} ".BillApproved::EVENT] = 1;
            $run->counts['opening bills']++;
        }, ['form|payables.opening.locked', 'form|payables.opening.id_voided'], $run->monthOf(CarbonImmutable::parse('2027-01-01')));
    }

    /**
     * A supplier's bills paid by the accountant (E3, P13), made up as the step is picked (so a replay submits the same
     * form again, the same form id, and must change nothing): one bill in full, several in full, or part of one, now and
     * then with tax deducted (below what is paid); by transfer or cheque from the bank, or in cash from cash on hand; on a
     * day of the run's months, not before the latest day its bills were entered, nor after today. A day in a closed month
     * is refused, or (half the time; a quarter before pilot plan B2.4b, whose operations left it unreached in 360 seeds)
     * posted on today's date instead, whose month closed too is the books' own refusal. None while no supplier is owed
     * anything.
     */
    private static function payBills(MoneyProperty $run): ?Step
    {
        $owing = [];
        foreach ($run->suppliers as $supplierId) {
            $rows = BillReads::owingOf($supplierId);
            if ($rows !== []) {
                $owing[$supplierId] = $rows;
            }
        }
        if ($owing === []) {
            return null;
        }
        $supplierId = $run->pick(array_keys($owing));
        $rows = $owing[$supplierId];
        $kind = count($rows) > 1 ? $run->pick(['one', 'several', 'part']) : $run->pick(['one', 'part']);
        $chosen = $kind === 'several' ? array_slice($rows, 0, $run->rng->getInt(2, count($rows))) : [$run->pick($rows)];
        $amounts = [];
        foreach ($chosen as $row) {
            $owed = $row['owed']->chhetrum;
            $amounts[$row['bill']->id] = Money::chhetrum($kind === 'part' && $owed > 1 ? $run->rng->getInt(1, $owed - 1) : $owed);
        }
        $settled = Money::sum($amounts);
        $withheld = $settled->chhetrum > 1 && $run->rng->getInt(0, 2) === 0 ? Money::chhetrum($run->rng->getInt(1, max(1, intdiv($settled->chhetrum, 50)))) : Money::zero();
        $method = $run->pick(PayMethod::cases());
        $today = CalendarDay::of(app(SchoolClock::class)->today());
        $latest = max(array_map(fn (array $row): string => (string) $row['bill']->entry_date?->toDateString(), $chosen));
        $on = max(min($run->date(), $today), CarbonImmutable::parse($latest));
        $postToday = $run->rng->getInt(0, 1) === 0;
        $id = (string) Str::uuid7();
        $reference = $method === PayMethod::Cash ? null : ($method === PayMethod::Cheque ? 'CHQ ' : 'FT-').strtoupper(substr(str_replace('-', '', $id), -8));
        $account = $method === PayMethod::Cash ? $run->cashAccountId : $run->bankAccountId;

        return new Step('pay bills', "{$kind} payment of {$settled->format()} less {$withheld->format()} to {$supplierId} on {$on->toDateString()} by {$method->value}".($postToday ? ', posted on today if closed' : ''),
            function () use ($run, $id, $supplierId, $amounts, $method, $account, $reference, $on, $withheld, $postToday, $kind): void {
                $run->signInAccountant();
                $payment = app(PayBills::class)->handle($id, $supplierId, $amounts, $method, $account, $reference, $on, $withheld, $postToday);
                $run->billPayments[$payment->id] = true;
                $run->payables->paid($payment);
                $run->expectedJournals[BillPaymentRecorded::SOURCE_TYPE." {$payment->id} ".BillPaymentRecorded::EVENT] = 1;
                if ($payment->voucher_file_id === null) {
                    throw new LogicException("Bill payment {$payment->id} has no stored voucher.");
                }
                $run->counts['bill payments of one bill'] += count($amounts) === 1 ? 1 : 0;
                $run->counts['bill payments of several bills'] += count($amounts) > 1 ? 1 : 0;
                $run->counts['bill part payments'] += $kind === 'part' ? 1 : 0;
                $run->counts['bill payments with tax deducted'] += $withheld->isPositive() ? 1 : 0;
                $run->counts['bill payments in cash'] += $method === PayMethod::Cash ? 1 : 0;
                $run->counts['bill payments by cheque'] += $method === PayMethod::Cheque ? 1 : 0;
                $run->counts['bill payments posted on today'] += $payment->entry_date->equalTo($payment->paid_on) ? 0 : 1;
            },
            // The paid day's month closed (without the ask); with it, today's month closed too (the books' own refusal).
            // Posted on today's date, the step touches today's month, not the paid day's: the whole school is checked.
            // An opening bill above the limit not yet confirmed (review I1) is refused until the principal confirms it.
            // Paid in cash beyond what cash on hand holds (the cash guard: full test walk 2, Major 1).
            [self::PERIOD_CLOSED, 'paid_on|'.PayBills::PERIOD_CLOSED, 'bills|payables.payment.opening_unconfirmed', 'paid_from_account_id|payables.payment.cash_overdrawn'],
            $postToday ? null : $run->monthOf($on));
    }

    /**
     * One of the run's opening bills waiting to be confirmed (review I1: above the limit, recorded by the accountant),
     * confirmed by the decider of its tier (the principal, or the director above the principal's limit), none of its makers: it posts nothing, and it can be paid from then on. None while no
     * opening bill waits. Confirmed already (a replay) or voided meanwhile is a valid refusal.
     */
    private static function confirmOpeningBill(MoneyProperty $run): ?Step
    {
        $waiting = array_values(Bill::query()->whereKey(array_keys($run->bills))->where('is_opening', true)->where('status', BillStatus::Approved)
            ->where('confirmation_required', true)->whereNull('confirmed_at')->orderBy('id')->get(['id'])->map(fn (Bill $bill): string => $bill->id)->all());
        if ($waiting === []) {
            return null;
        }
        $billId = $run->pick($waiting);

        return new Step('confirm an opening bill', "confirm opening bill {$billId}", function () use ($run, $billId): void {
            $bill = Bill::query()->findOrFail($billId);
            $run->signInDeciderOf($bill);
            app(ConfirmOpeningBill::class)->handle($bill);
            $run->counts['opening bills confirmed']++;
        }, ['form|payables.opening.not_awaiting_confirmation'], null);
    }

    /**
     * One of the run's bill payments voided by the principal (E3; D20: any day), with a reason: its P13 journal reversed
     * under `voided`, on its entry date while that month is open, else today, checked here; its bills owed again. Voided
     * already (a replay, or picked again) is a valid refusal, and so is today's month closed when the payment's is too.
     */
    private static function voidBillPayment(MoneyProperty $run): ?Step
    {
        if ($run->billPayments === []) {
            return null;
        }
        $paymentId = $run->pick(array_keys($run->billPayments));

        return new Step('void a bill payment', "void bill payment {$paymentId}", function () use ($run, $paymentId): void {
            $run->signInPrincipal();
            $payment = BillPayment::query()->findOrFail($paymentId);
            // Design 3.14: the reversal lands on the journal's day while its month is open, else on today.
            $today = app(SchoolClock::class)->today()->toDateString();
            $expected = app(Periods::class)->isOpen($payment->entry_date) ? $payment->entry_date->toDateString() : $today;
            app(VoidBillPayment::class)->handle($payment, 'Paid to the wrong account');
            $run->payables->paymentVoided($payment);
            $on = Journal::query()->where('source_type', BillPaymentRecorded::SOURCE_TYPE)->where('source_id', $paymentId)->where('source_event', VoidBillPayment::EVENT)->sole()->entry_date->toDateString();
            if ($on !== $expected) {
                throw new LogicException("Bill payment {$paymentId}'s void was reversed on {$on}, not {$expected}.");
            }
            $run->expectedJournals[BillPaymentRecorded::SOURCE_TYPE." {$paymentId} ".VoidBillPayment::EVENT] = 1;
            $run->counts['bill payments voided']++;
            $run->counts['bill payment voids reversed on today'] += $on === $payment->entry_date->toDateString() ? 0 : 1;
        }, [self::PERIOD_CLOSED, 'payment|payables.payment.void.already_voided'], null);
    }

    /**
     * Money spent from the petty cash float by the accountant (E4, P14), made up as the step is picked (so a replay
     * submits the same form again and must change nothing): up to a fifth above the voucher limit, on an account a bill
     * may be charged to, on a day of the run's months not after today. Above the limit is refused (D41), and so is more
     * than the float holds, now or on the voucher's day (M7). A day in a closed month is refused, or (a quarter of the
     * time) posted on today's date instead, whose month closed too is the books' own refusal.
     */
    private static function spendPettyCash(MoneyProperty $run): Step
    {
        $limit = app(Settings::class)->money(RecordPettyCashVoucher::LIMIT)->chhetrum;
        $amount = Money::chhetrum($run->rng->getInt(1, intdiv($limit * 6, 5)));
        $on = min($run->date(), CalendarDay::of(app(SchoolClock::class)->today()));
        $postToday = $run->rng->getInt(0, 3) === 0;
        $expense = $run->pick(self::BILL_ACCOUNTS);
        $id = (string) Str::uuid7();

        return new Step('spend petty cash', "petty cash of {$amount->format()} on {$expense}, {$on->toDateString()}".($postToday ? ', posted on today if closed' : ''),
            function () use ($run, $id, $amount, $on, $expense, $postToday): void {
                $run->signInAccountant();
                $voucher = app(RecordPettyCashVoucher::class)->handle($id, $run->pettyCashAccountId, $on, 'Norbu Traders', 'Office supplies',
                    LedgerAccount::query()->where('code', $expense)->sole()->id, $amount, null, $postToday);
                $run->pettyCashVouchers[$voucher->id] = true;
                $run->expectedJournals[PettyCashSpent::SOURCE_TYPE." {$voucher->id} ".PettyCashSpent::EVENT] = 1;
                $run->counts['petty cash vouchers']++;
                $run->counts['petty cash vouchers posted on today'] += $voucher->entry_date->equalTo($voucher->spent_on) ? 0 : 1;
            },
            [self::PERIOD_CLOSED, 'spent_on|'.RecordPettyCashVoucher::PERIOD_CLOSED, 'amount|payables.petty_cash.over_limit', 'amount|payables.petty_cash.overdrawn'],
            $postToday ? null : $run->monthOf($on));
    }

    /**
     * One of the run's petty cash vouchers voided by the principal (E4; D20: any day), with a reason: its P14 journal
     * reversed under `voided`, on its entry date while that month is open, else today, checked here; the money back in
     * the float. Voided already (a replay, or picked again) is a valid refusal, and so is today's month closed when the
     * voucher's is too.
     */
    private static function voidPettyCash(MoneyProperty $run): ?Step
    {
        if ($run->pettyCashVouchers === []) {
            return null;
        }
        $voucherId = $run->pick(array_keys($run->pettyCashVouchers));

        return new Step('void a petty cash voucher', "void petty cash voucher {$voucherId}", function () use ($run, $voucherId): void {
            $run->signInPrincipal();
            $voucher = PettyCashVoucher::query()->findOrFail($voucherId);
            $today = app(SchoolClock::class)->today()->toDateString();
            $expected = app(Periods::class)->isOpen($voucher->entry_date) ? $voucher->entry_date->toDateString() : $today;
            app(VoidPettyCashVoucher::class)->handle($voucher, 'Bought twice');
            $on = Journal::query()->where('source_type', PettyCashSpent::SOURCE_TYPE)->where('source_id', $voucherId)->where('source_event', VoidPettyCashVoucher::EVENT)->sole()->entry_date->toDateString();
            if ($on !== $expected) {
                throw new LogicException("Petty cash voucher {$voucherId}'s void was reversed on {$on}, not {$expected}.");
            }
            $run->expectedJournals[PettyCashSpent::SOURCE_TYPE." {$voucherId} ".VoidPettyCashVoucher::EVENT] = 1;
            $run->counts['petty cash vouchers voided']++;
            $run->counts['petty cash voids reversed on today'] += $on === $voucher->entry_date->toDateString() ? 0 : 1;
        }, [self::PERIOD_CLOSED, 'voucher|payables.petty_cash.void.already_voided'], null);
    }

    /**
     * Money moved by the accountant between two of the run's money accounts, the bank, cash on hand and the petty cash
     * float (F1, P15), made up as the step is picked: up to Nu. 3,000, on a day of the run's months not after today. Out
     * of the float is refused when it would take any day from its entry date on below nothing (the ruling over plan
     * note M7); a day in a closed month is refused, or (a quarter of the time) posted on today's date instead, whose
     * month closed too is the books' own refusal.
     */
    private static function transfer(MoneyProperty $run): Step
    {
        $accounts = [$run->bankAccountId, $run->cashAccountId, $run->pettyCashAccountId];
        $from = $run->pick($accounts);
        $to = $run->pick(array_values(array_diff($accounts, [$from])));
        $amount = Money::chhetrum($run->rng->getInt(1, 3_000_00));
        $on = min($run->date(), CalendarDay::of(app(SchoolClock::class)->today()));
        $postToday = $run->rng->getInt(0, 3) === 0;
        $id = (string) Str::uuid7();

        return new Step('transfer money', "transfer of {$amount->format()} from {$from} to {$to}, {$on->toDateString()}".($postToday ? ', posted on today if closed' : ''),
            function () use ($run, $id, $from, $to, $amount, $on, $postToday): void {
                $run->signInAccountant();
                $transfer = app(RecordTransfer::class)->handle($id, $from, $to, $on, $amount, null, 'Moved between accounts', $postToday);
                $run->transfers[$transfer->id] = true;
                $run->counts['transfers']++;
                $run->expectedJournals[TransferRecorded::SOURCE_TYPE." {$transfer->id} ".TransferRecorded::EVENT] = 1;
                $run->counts['petty cash top-ups'] += $to === $run->pettyCashAccountId ? 1 : 0;
                $run->counts['transfers out of petty cash'] += $from === $run->pettyCashAccountId ? 1 : 0;
                $run->counts['transfers out of cash on hand'] += $from === $run->cashAccountId ? 1 : 0;
            },
            [self::PERIOD_CLOSED, 'transferred_on|'.RecordTransfer::PERIOD_CLOSED, 'amount|banking.transfer.float_overdrawn', 'amount|banking.transfer.cash_overdrawn'],
            $postToday ? null : $run->monthOf($on));
    }

    /**
     * One of the run's transfers voided by the principal (F1; D20: any day), with a reason: its P15 journal reversed under
     * `voided`, on its entry date while that month is open, else today, checked here. A top-up the float has spent since
     * is a valid refusal, and so is voided already and today's month closed when the transfer's is too.
     */
    private static function voidTransfer(MoneyProperty $run): ?Step
    {
        if ($run->transfers === []) {
            return null;
        }
        $transferId = $run->pick(array_keys($run->transfers));

        return new Step('void a transfer', "void transfer {$transferId}", function () use ($run, $transferId): void {
            $run->signInPrincipal();
            $transfer = MoneyTransfer::query()->findOrFail($transferId);
            $expected = app(Periods::class)->isOpen($transfer->entry_date) ? $transfer->entry_date->toDateString() : app(SchoolClock::class)->today()->toDateString();
            app(VoidTransfer::class)->handle($transfer, 'Entered twice');
            $on = Journal::query()->where('source_type', TransferRecorded::SOURCE_TYPE)->where('source_id', $transferId)->where('source_event', VoidTransfer::EVENT)->sole()->entry_date->toDateString();
            if ($on !== $expected) {
                throw new LogicException("Transfer {$transferId}'s void was reversed on {$on}, not {$expected}.");
            }
            $run->expectedJournals[TransferRecorded::SOURCE_TYPE." {$transferId} ".VoidTransfer::EVENT] = 1;
        }, [self::PERIOD_CLOSED, 'transfer|banking.transfer.void.already_voided', 'transfer|banking.transfer.void.float_overdrawn', 'transfer|banking.transfer.void.cash_overdrawn'], null);
    }

    /**
     * A bank charge or bank interest the accountant records (F1, P16 and P17): up to Nu. 2,000 on the bank, on a day of
     * the run's months not after today, against the default account of its direction or (a third of the time) one
     * chosen. A day in a closed month is refused, or (a quarter of the time) posted on today's date instead (F1 fix
     * round 1), whose month closed too is the books' own refusal.
     */
    private static function bankAdjustment(MoneyProperty $run): Step
    {
        $direction = $run->pick(AdjustmentDirection::cases());
        $counter = $run->rng->getInt(0, 2) === 0 ? $run->pick(self::COUNTER_ACCOUNTS) : null;
        $amount = Money::chhetrum($run->rng->getInt(1, 2_000_00));
        $on = min($run->date(), CalendarDay::of(app(SchoolClock::class)->today()));
        $postToday = $run->rng->getInt(0, 3) === 0;
        $id = (string) Str::uuid7();

        return new Step('record a bank adjustment', "{$direction->value} of {$amount->format()} against ".($counter ?? 'the default').", {$on->toDateString()}".($postToday ? ', posted on today if closed' : ''),
            function () use ($run, $id, $direction, $counter, $amount, $on, $postToday): void {
                $run->signInAccountant();
                $adjustment = app(RecordBankAdjustment::class)->handle($id, $run->bankAccountId, $on, $direction,
                    $counter === null ? null : LedgerAccount::query()->where('code', $counter)->sole()->id, $amount, 'As the statement shows', $postToday);
                $run->bankAdjustments[$adjustment->id] = true;
                $run->counts['bank adjustments']++;
                $run->expectedJournals[BankAdjustmentRecorded::SOURCE_TYPE." {$adjustment->id} ".BankAdjustmentRecorded::EVENT] = 1;
                $run->counts[$direction === AdjustmentDirection::MoneyOut ? 'bank charges' : 'bank interest']++;
                // Required of the fixed seeds from G5 (the Phase F carry: F1 re-review m4).
                $run->counts['bank adjustments posted on today'] += $adjustment->entry_date->equalTo($adjustment->adjusted_on) ? 0 : 1;
            },
            [self::PERIOD_CLOSED, 'adjusted_on|'.RecordBankAdjustment::PERIOD_CLOSED],
            $postToday ? null : $run->monthOf($on));
    }

    /**
     * One of the run's bank adjustments voided by the principal (F1), with a reason: its journal reversed under `voided`
     * (on its entry date while that month is open, else today). Voided already, and today's month closed when its is
     * too, are valid refusals.
     */
    private static function voidBankAdjustment(MoneyProperty $run): ?Step
    {
        if ($run->bankAdjustments === []) {
            return null;
        }
        $adjustmentId = $run->pick(array_keys($run->bankAdjustments));

        return new Step('void a bank adjustment', "void bank adjustment {$adjustmentId}", function () use ($run, $adjustmentId): void {
            $run->signInPrincipal();
            app(VoidBankAdjustment::class)->handle(BankAdjustment::query()->findOrFail($adjustmentId), 'The bank refunded it');
            $run->expectedJournals[BankAdjustmentRecorded::SOURCE_TYPE." {$adjustmentId} ".VoidBankAdjustment::EVENT] = 1;
        }, [self::PERIOD_CLOSED, 'adjustment|banking.adjustment.void.already_voided'], null);
    }

    /** One of the run's bills waiting for the principal, or null when none waits. */
    private static function billWaiting(MoneyProperty $run): ?string
    {
        $waiting = self::billIds($run, BillStatus::Submitted);

        return $waiting === [] ? null : $run->pick($waiting);
    }

    /**
     * The run's bills now in one of $statuses, by id.
     *
     * @return list<string>
     */
    private static function billIds(MoneyProperty $run, BillStatus ...$statuses): array
    {
        // Typed through the model: modelKeys() and pluck() give mixed ids under PHPStan max.
        return array_values(Bill::query()->whereKey(array_keys($run->bills))->whereIn('status', $statuses)->orderBy('id')->get(['id'])->map(fn (Bill $bill): string => $bill->id)->all());
    }

    /** $bill was approved: its P11 journal is expected; one posted on another day than its bill date is counted. */
    private static function billApproved(MoneyProperty $run, Bill $bill): void
    {
        $run->payables->billPosted($bill);
        $run->expectedJournals[BillApproved::SOURCE_TYPE." {$bill->id} ".BillApproved::EVENT] = 1;
        $run->counts['bills posted on today'] += $bill->entry_date?->equalTo($bill->bill_date) === false ? 1 : 0;
        $run->counts['bills approved']++;
    }

    /**
     * The opening check settled by the accountant before the switch-over month is closed (G4), through the real Actions:
     * the opening journal in force reversed; then the figures saved again, each control account's at what the books
     * hold of it (receivable, advance and payable come in through their modules' opening documents) and each other
     * account's as typed, with Accumulated surplus (3100) typed at what leaves nothing on Opening balance equity once
     * they post; and the opening journal posted. Left as it is when another account already holds an opening amount the
     * figures cannot agree with (the close is then refused as blocked).
     */
    private static function settleOpening(MoneyProperty $run): void
    {
        $inForce = OpeningReads::inForce();
        if ($inForce !== null) {
            app(ReverseJournal::class)->handle($inForce['journal_id'], 'Settling the opening before the close');
            $run->expectedJournals[OpeningEntry::SOURCE_TYPE." {$inForce['entry_id']} ".ReverseJournal::EVENT] = 1;
            unset($run->openingJournals[$inForce['journal_id']]);
        }

        $surplus = LedgerAccount::query()->where('code', '3100')->sole();
        $typed = OpeningReads::figures();
        $system = OpeningReads::system();
        $figures = [];
        $net = 0;
        $posted = false;
        foreach (LedgerAccount::query()->whereKey([...array_keys($typed), ...array_keys($system)])->get() as $account) {
            if ($account->id === $surplus->id) {
                continue;
            }
            $held = isset($system[$account->id]) ? self::openingBalance($system[$account->id]) : 0;
            if (! $account->is_control && $held !== 0) {
                $run->counts['opening settles given up']++;

                return;
            }
            $amount = $account->is_control ? $held : (isset($typed[$account->id]) ? self::openingBalance($typed[$account->id]) : 0);
            if ($amount !== 0) {
                $figures[] = ['account_id' => $account->id, 'side' => $amount > 0 ? Side::Debit : Side::Credit, 'amount' => Money::chhetrum(abs($amount))];
                $net += $account->is_control ? 0 : $amount;
                $posted = $posted || ! $account->is_control;
            }
        }
        // The journal puts what its figures differ by on Opening balance equity: they must differ by minus what it holds.
        $rest = -OpeningReads::openingEquity()->chhetrum - $net;
        if ($rest !== 0) {
            $figures[] = ['account_id' => $surplus->id, 'side' => $rest > 0 ? Side::Debit : Side::Credit, 'amount' => Money::chhetrum(abs($rest))];
        }

        app(SaveOpeningFigures::class)->handle($figures);
        // Posted when a figure is on an account that is not a control account (only those post).
        if ($rest !== 0 || $posted) {
            $ref = app(PostOpeningJournal::class)->handle();
            $entryId = Journal::query()->findOrFail($ref->id)->source_id;
            $run->expectedJournals[OpeningEntry::SOURCE_TYPE." {$entryId} ".OpeningEntry::EVENT] = 1;
            $run->openingJournals[$ref->id] = $entryId;
        }
        $run->counts['openings settled at the close']++;
    }

    /**
     * Debits less credits, in chhetrum.
     *
     * @param  array{debit: Money, credit: Money}  $sides
     */
    private static function openingBalance(array $sides): int
    {
        return $sides['debit']->chhetrum - $sides['credit']->chhetrum;
    }

    /**
     * The latest closed month reopened by the principal, mostly (G4: months reopen in reverse order); now and then any of
     * the seven, which is refused when it is open or a later month is closed.
     */
    private static function reopen(MoneyProperty $run): Step
    {
        $closed = array_values(array_filter($run->months, fn (FiscalPeriod $month): bool => $month->fresh()?->status === PeriodStatus::Closed));
        $month = $closed === [] || $run->rng->getInt(1, 4) === 1 ? $run->pick($run->months) : $closed[count($closed) - 1];

        return new Step('reopen a month', "reopen {$month->starts_on->format('M Y')}", function () use ($run, $month): void {
            $run->signInPrincipal();
            app(ReopenPeriod::class)->handle($month, 'A late entry');
            $run->counts['months reopened']++;
        }, ['period|ledger.period.not_closed', 'form|ledger.reopen.not_latest'], $month);
    }
}
