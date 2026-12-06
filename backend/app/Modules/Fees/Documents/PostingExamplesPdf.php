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
use App\Modules\Fees\Posting\OpeningArrears;
use App\Modules\Fees\Posting\OpeningCredit;
use App\Modules\Fees\Posting\PaymentRecorded;
use App\Modules\Fees\Posting\RefundPaid;
use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountType;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PostingKind;
use App\Modules\Ledger\Contracts\PostingLine;
use App\Modules\Ledger\Contracts\PostingRequest;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;
use App\Platform\Reporting\PdfRenderer;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The worked examples of the fee posting recipes (design 4.4, 10.5), as one A4 PDF for the school's accountant to
 * read and sign off before fees go live: P1 to P10, with P2 and P7 (the opening balances) and the cancellation of an
 * opening charge (ruling C14 M2). Each example is the real recipe's request (the Posting class itself, so the
 * document cannot drift from what is posted), for a made-up student at the school's own accounts: the tuition head's
 * income and concession accounts, its first bank account, and the accounts its mappings point at. Amounts follow the
 * Nu. 14,000 monthly default. No real student or payment is read. Never stored.
 */
final readonly class PostingExamplesPdf
{
    public const string VIEW = 'fees::pdf.posting-examples';

    /** The made-up student of every example: the party shown as "the student". */
    private const string STUDENT = 'example-student';

    /** The day of the examples: the first fee month after a switch-over on 1 January 2027. */
    private const string ON = '2027-03-01';

    /** The switch-over date of the opening examples. */
    private const string SWITCH_OVER = '2027-01-01';

    public function __construct(private PdfRenderer $renderer, private ChartAccounts $chart, private MoneyAccounts $money) {}

    public function render(string $printedBy): string
    {
        return $this->renderer->render(self::VIEW, $this->contents($printedBy));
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
     * The view's data: the title, who printed it, and each example with its date, narration and lines as the
     * accountant reads them.
     *
     * @return array{title: string, printedBy: string, examples: list<array{code: string, title: string, explanation: string, on: string, description: string, source: string, opening: bool, lines: list<array{account: string, party: string, debit: string, credit: string}>}>}
     */
    public function contents(string $printedBy): array
    {
        $names = $this->accountNames();
        $examples = [];
        foreach ($this->examples() as ['code' => $code, 'key' => $key, 'request' => $request]) {
            $examples[] = [
                'code' => $code,
                'title' => (string) __("fees.posting_examples.{$key}.title"),
                'explanation' => (string) __("fees.posting_examples.{$key}.explanation"),
                'on' => $request->entryDate->translatedFormat(Column::DATE_FORMAT),
                'description' => $request->description,
                'source' => "{$request->sourceType}, {$request->sourceEvent}",
                'opening' => $request->kind === PostingKind::Opening,
                'lines' => array_map(fn (PostingLine $line): array => [
                    'account' => $this->account($line, $names),
                    'party' => $line->party === null ? '' : (string) __('fees.posting_examples.the_student'),
                    'debit' => $line->side === Side::Debit ? $line->amount->format() : '',
                    'credit' => $line->side === Side::Credit ? $line->amount->format() : '',
                ], $request->lines),
            ];
        }

        return ['title' => (string) __('fees.posting_examples.title'), 'printedBy' => $printedBy, 'examples' => $examples];
    }

    /**
     * Each recipe's example, in order, with its code as printed and the key of its text: a month of tuition
     * (Nu. 14,000, D1) charged, a tenth of it conceded, cancelled, written off; Nu. 20,000 paid by mBoB for it
     * (Nu. 6,000 left in advance), that advance applied to the next month, an allocation released, the advance
     * refunded; the opening arrears and credit, and a month of opening arrears cancelled. Refused (refusal()) first.
     *
     * @return list<array{code: string, key: string, request: PostingRequest}>
     */
    private function examples(): array
    {
        $head = self::head() ?? throw new LogicException('The school has no live plan head.');
        $moneyId = $this->moneyAccountId() ?? throw new LogicException('The school has no money account.');
        $on = CarbonImmutable::parse(self::ON);
        $switchOver = CarbonImmutable::parse(self::SWITCH_OVER);
        $month = Money::ngultrum(14_000);
        $tenth = $month->allocate([1, 9])[0];
        $advance = Money::ngultrum(6_000);
        $text = fn (string $key): string => (string) __("fees.posting_examples.{$key}.description");
        $example = fn (string $code, string $key, PostingRequest $request): array => ['code' => $code, 'key' => $key, 'request' => $request];

        return [
            $example('P1', 'p1', ChargeIssued::request('charge', self::STUDENT, $head->income_account_id, $month, $on, $text('p1'))),
            $example('P2', 'p2', OpeningArrears::request('opening-charge', self::STUDENT, $month->times(2), $switchOver, $text('p2'))),
            $example('P3', 'p3', ConcessionApplied::request('concession', self::STUDENT, $head->concession_account_id, $tenth, $on, $text('p3'))),
            $example('P4', 'p4', ChargeCancelled::request('cancellation', self::STUDENT, $head->income_account_id, $month, $on->addDays(19), $text('p4'))),
            $example('P4', 'p4_opening', ChargeCancelled::opening('opening-cancellation', self::STUDENT, $month, $on->addDays(19), $text('p4_opening'))),
            $example('P5', 'p5', ChargeWrittenOff::request('write-off', self::STUDENT, $month, $on->addDays(19), $text('p5'))),
            $example('P6', 'p6', PaymentRecorded::request('payment', $moneyId, Money::ngultrum(20_000), $on->addDays(11), $text('p6'), [self::STUDENT => new AllocationResult([['chargeId' => 'charge', 'amount' => $month]], $advance)])),
            $example('P7', 'p7', OpeningCredit::request('opening-credit', self::STUDENT, $advance, $switchOver, $text('p7'))),
            $example('P8', 'p8', AdvanceApplied::request('allocation', self::STUDENT, $advance, $on->addMonth(), $text('p8'))),
            $example('P9', 'p9', AllocationReleased::request('release', self::STUDENT, $month, $on->addDays(19), $text('p9'))),
            $example('P10', 'p10', RefundPaid::request('refund', self::STUDENT, $advance, $on->addDays(25), $moneyId, $text('p10'))),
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

    /**
     * The school's postable accounts as "code name", by id.
     *
     * @return array<string, string>
     */
    private function accountNames(): array
    {
        $names = [];
        foreach (AccountType::cases() as $type) {
            foreach ($this->chart->postable(AccountFilter::type($type)) as $option) {
                $names[$option->id] = "{$option->code} {$option->name}";
            }
        }

        return $names;
    }

    /**
     * A line's account as the chart names it, or its mapping key when the chart has no account for it.
     *
     * @param  array<string, string>  $names
     */
    private function account(PostingLine $line, array $names): string
    {
        $id = $line->account->isMapping ? $this->chart->idForMapping($line->account->value) : $line->account->value;

        return $names[$id ?? ''] ?? $line->account->value;
    }
}
