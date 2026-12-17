<?php

declare(strict_types=1);

namespace App\Modules\Fees\Documents;

use App\Modules\Fees\Calculation\AllocationResult;
use App\Modules\Fees\FeeBasis;
use App\Modules\Fees\Models\FeeHead;
use App\Modules\Fees\Posting\AdvanceApplied;
use App\Modules\Fees\Posting\AllocationReleased;
use App\Modules\Fees\Posting\ChargeCancelled;
use App\Modules\Fees\Posting\ChargeIssued;
use App\Modules\Fees\Posting\ChargeWrittenOff;
use App\Modules\Fees\Posting\ConcessionApplied;
use App\Modules\Fees\Posting\DepositKept;
use App\Modules\Fees\Posting\DepositReceived;
use App\Modules\Fees\Posting\DepositRefundPaid;
use App\Modules\Fees\Posting\DepositUsedForFees;
use App\Modules\Fees\Posting\OpeningArrears;
use App\Modules\Fees\Posting\OpeningCredit;
use App\Modules\Fees\Posting\OpeningDeposit;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\PlanDiscountGiven;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\ModulePostingExamples;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PostingExample;
use App\Modules\Ledger\Contracts\PostingExampleSheets;
use App\Platform\Money\Money;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The worked examples of the fee posting recipes (design 4.4, 10.5), as one A4 PDF for the school's accountant to
 * read and sign off before fees go live: P1 to P10, with P2 and P7 (the opening balances) and the cancellation of an
 * opening charge (ruling C14 M2), and P24, a security deposit received (pilot plan B2.2a), and P25, one held at the
 * switch-over (B2.3), and P21 and P22, a release's part kept for damages and part used for fees (B2.4b; P21 only
 * where the school maps `fees.deposit_kept`), and P20, its refund part paid (B2.5), where the school has the `fees.deposit` mapping (one whose 2400 had lines has none until ledger:security-deposits runs; ruling R88). Each example is the real recipe's request (the Posting class itself, so the
 * document cannot drift from what is posted), for a made-up student at the school's own accounts: the tuition head's
 * income and concession accounts, its first bank account, and the accounts its mappings point at. Amounts follow the
 * Nu. 14,000 monthly default. No real student or payment is read. Never stored.
 */
final readonly class PostingExamplesPdf extends ModulePostingExamples
{
    /** The made-up student of every example: the party shown as "the student". */
    private const string STUDENT = 'example-student';

    /** The day of the examples: the first fee month after a switch-over on 1 January 2027. */
    private const string ON = '2027-03-01';

    /** The switch-over date of the opening examples. */
    private const string SWITCH_OVER = '2027-01-01';

    public function __construct(PostingExampleSheets $sheets, private MoneyAccounts $money, private ChartAccounts $chart)
    {
        parent::__construct($sheets);
    }

    protected function texts(): string
    {
        return 'fees.posting_examples';
    }

    protected function party(): string
    {
        return (string) __('fees.posting_examples.the_student');
    }

    /**
     * Why the school's examples cannot be shown yet, as a translation key, or null: no live plan head (the examples
     * charge its month), or no money account (the payment's and the refund's other side).
     */
    public function refusal(): ?string
    {
        return match (true) {
            self::head() === null => 'fees.posting_examples.no_head',
            $this->moneyAccountId() === null => 'fees.posting_examples.no_money_account',
            default => null,
        };
    }

    /**
     * Each recipe's example, in order, with its code as printed and the key of its text: a month of tuition
     * (Nu. 14,000, D1) charged, a tenth of it conceded, cancelled, written off; Nu. 20,000 paid by mBoB for it
     * (Nu. 6,000 left in advance), that advance applied to the next month, an allocation released, the advance
     * refunded; the opening arrears and credit, and a month of opening arrears cancelled. Refused (refusal()) first.
     *
     * @return list<PostingExample>
     */
    protected function examples(): array
    {
        $head = self::head() ?? throw new LogicException('The school has no live plan head.');
        $moneyId = $this->moneyAccountId() ?? throw new LogicException('The school has no money account.');
        $on = CarbonImmutable::parse(self::ON);
        $switchOver = CarbonImmutable::parse(self::SWITCH_OVER);
        $month = Money::ngultrum(14_000);
        $tenth = $month->allocate([1, 9])[0];
        $advance = Money::ngultrum(6_000);

        return [
            $this->example('P1', 'p1', ChargeIssued::request('charge', self::STUDENT, $head->income_account_id, $month, $on, $this->description('p1'))),
            $this->example('P2', 'p2', OpeningArrears::request('opening-charge', self::STUDENT, $month->times(2), $switchOver, $this->description('p2'))),
            $this->example('P3', 'p3', ConcessionApplied::request('concession', self::STUDENT, $head->concession_account_id, $tenth, $on, $this->description('p3'))),
            // Pilot plan F2.2: the year's tuition paid in time, its 5% plan discount (of Nu. 1,68,000) given.
            $this->example('P23', 'p23', PlanDiscountGiven::request('plan-discount', self::STUDENT, $head->concession_account_id, Money::ngultrum(8_400), $on->addDays(30), $this->description('p23'))),
            $this->example('P4', 'p4', ChargeCancelled::request('cancellation', self::STUDENT, $head->income_account_id, $month, $on->addDays(19), $this->description('p4'))),
            $this->example('P4', 'p4_opening', ChargeCancelled::opening('opening-cancellation', self::STUDENT, $month, $on->addDays(19), $this->description('p4_opening'))),
            $this->example('P5', 'p5', ChargeWrittenOff::request('write-off', self::STUDENT, $month, $on->addDays(19), $this->description('p5'))),
            $this->example('P6', 'p6', PaymentRecorded::request('payment', $moneyId, Money::ngultrum(20_000), $on->addDays(11), $this->description('p6'), [self::STUDENT => new AllocationResult([['chargeId' => 'charge', 'amount' => $month]], $advance)])),
            $this->example('P7', 'p7', OpeningCredit::request('opening-credit', self::STUDENT, $advance, $switchOver, $this->description('p7'))),
            $this->example('P8', 'p8', AdvanceApplied::request('allocation', self::STUDENT, $advance, $on->addMonth(), $this->description('p8'))),
            $this->example('P9', 'p9', AllocationReleased::request('release', self::STUDENT, $month, $on->addDays(19), $this->description('p9'))),
            $this->example('P10', 'p10', RefundPaid::request('refund', self::STUDENT, $advance, $on->addDays(25), $moneyId, $this->description('p10'))),
            ...($this->chart->idForMapping(DepositReceived::HELD) === null ? [] : [
                $this->example('P24', 'p24', DepositReceived::request('deposit', self::STUDENT, $moneyId, Money::ngultrum(12_500), $on->addDays(11), $this->description('p24'))),
                $this->example('P25', 'p25', OpeningDeposit::request('opening-deposit', self::STUDENT, Money::ngultrum(12_500), $switchOver, $this->description('p25'))),
                // Pilot plan B2.4b: a release approved, its damages part kept (where the school maps fees.deposit_kept)
                // and its fees part used.
                ...($this->chart->idForMapping(DepositKept::INCOME) === null ? [] : [
                    $this->example('P21', 'p21', DepositKept::request('release', self::STUDENT, Money::ngultrum(2_500), $on->addMonths(3), $this->description('p21'))),
                ]),
                $this->example('P22', 'p22', DepositUsedForFees::request('deposit-payment', self::STUDENT, Money::ngultrum(2_000), $on->addMonths(3), $this->description('p22'))),
                // Pilot plan B2.5: its refund part paid back from the bank.
                $this->example('P20', 'p20', DepositRefundPaid::request('release', self::STUDENT, $moneyId, Money::ngultrum(8_000), $on->addMonths(3)->addDays(4), $this->description('p20'))),
            ]),
        ];
    }

    /** The head the examples charge: tuition when it is live, else the first live plan head (review N5). */
    private static function head(): ?FeeHead
    {
        $heads = FeeHead::query()->live()->where('basis', FeeBasis::Plan)->orderBy('position')->get();

        return $heads->firstWhere('code', 'TUI') ?? $heads->first();
    }

    /** The school's first bank account, else its first money account of any kind. */
    private function moneyAccountId(): ?string
    {
        return ($this->money->list(MoneyKind::Bank)[0] ?? $this->money->list()[0] ?? null)?->id;
    }
}
