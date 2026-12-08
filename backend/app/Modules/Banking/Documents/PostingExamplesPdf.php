<?php

declare(strict_types=1);

namespace App\Modules\Banking\Documents;

use App\Modules\Banking\AdjustmentDirection;
use App\Modules\Banking\Posting\BankAdjustmentRecorded;
use App\Modules\Banking\Posting\TransferRecorded;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\ModulePostingExamples;
use App\Modules\Ledger\Contracts\MoneyAccountOption;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PostingExample;
use App\Modules\Ledger\Contracts\PostingExampleSheets;
use App\Platform\Money\Money;
use App\Platform\Settings\SchoolModules;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The worked examples of the banking posting recipes (design 4.4, 10.5; plan G5), as one A4 PDF for the school's
 * accountant to sign off before Banking goes live: P15 (cash banked), P16 (a bank charge) and P17 (bank interest).
 * Each is the real recipe's request (the Posting class itself) at the school's own accounts: its first bank and cash
 * accounts, and the accounts the charges and interest mappings point at (the defaults a bank adjustment takes). No real
 * transfer or adjustment is read. Never stored.
 */
final readonly class PostingExamplesPdf extends ModulePostingExamples
{
    /** The day of the examples: March after a switch-over on 1 January 2027, as the fee examples. */
    private const string ON = '2027-03-15';

    public function __construct(PostingExampleSheets $sheets, private ChartAccounts $chart, private MoneyAccounts $money, private SchoolModules $modules)
    {
        parent::__construct($sheets);
    }

    protected function texts(): string
    {
        return 'banking.posting_examples';
    }

    /**
     * Why the school's examples cannot be shown yet, as a translation key, or null: Banking not switched on, no bank or
     * cash account, or no account for bank charges or interest.
     */
    public function refusal(): ?string
    {
        return match (true) {
            ! $this->modules->isOn('banking') => 'banking.posting_examples.not_switched_on',
            $this->account(MoneyKind::Bank) === null || $this->account(MoneyKind::Cash) === null => 'banking.posting_examples.no_money_account',
            $this->counter(AdjustmentDirection::MoneyOut) === null || $this->counter(AdjustmentDirection::MoneyIn) === null => 'banking.posting_examples.no_counter_account',
            default => null,
        };
    }

    /**
     * P15: Nu. 25,000 of cash banked; P16: a bank charge of Nu. 150; P17: Nu. 420 of interest, both at the month's end.
     *
     * @return list<PostingExample>
     */
    protected function examples(): array
    {
        $bank = $this->account(MoneyKind::Bank)->id ?? throw new LogicException('The school has no bank account.');
        $cash = $this->account(MoneyKind::Cash)->id ?? throw new LogicException('The school has no cash account.');
        $charges = $this->counter(AdjustmentDirection::MoneyOut) ?? throw new LogicException('No account for bank charges.');
        $interest = $this->counter(AdjustmentDirection::MoneyIn) ?? throw new LogicException('No account for bank interest.');
        $on = CarbonImmutable::parse(self::ON);
        $monthEnd = $on->endOfMonth()->startOfDay();

        return [
            $this->example('P15', 'p15', TransferRecorded::request('transfer', $cash, $bank, Money::ngultrum(25_000), $on, $this->description('p15'))),
            $this->example('P16', 'p16', BankAdjustmentRecorded::request('charge', $bank, AdjustmentDirection::MoneyOut, $charges, Money::ngultrum(150), $monthEnd, $this->description('p16'))),
            $this->example('P17', 'p17', BankAdjustmentRecorded::request('interest', $bank, AdjustmentDirection::MoneyIn, $interest, Money::ngultrum(420), $monthEnd, $this->description('p17'))),
        ];
    }

    private function account(MoneyKind $kind): ?MoneyAccountOption
    {
        return $this->money->list($kind)[0] ?? null;
    }

    /** The account a bank adjustment in $direction takes by default (its mapping). */
    private function counter(AdjustmentDirection $direction): ?string
    {
        return $this->chart->idForMapping($direction->defaultMapping());
    }
}
