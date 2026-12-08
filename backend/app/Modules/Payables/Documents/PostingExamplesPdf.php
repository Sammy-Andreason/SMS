<?php

declare(strict_types=1);

namespace App\Modules\Payables\Documents;

use App\Modules\Ledger\Contracts\AccountFilter;
use App\Modules\Ledger\Contracts\AccountOption;
use App\Modules\Ledger\Contracts\ChartAccounts;
use App\Modules\Ledger\Contracts\ModulePostingExamples;
use App\Modules\Ledger\Contracts\MoneyAccountOption;
use App\Modules\Ledger\Contracts\MoneyAccounts;
use App\Modules\Ledger\Contracts\MoneyKind;
use App\Modules\Ledger\Contracts\PostingExample;
use App\Modules\Ledger\Contracts\PostingExampleSheets;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Posting\BillPaymentRecorded;
use App\Modules\Payables\Posting\OpeningBill;
use App\Modules\Payables\Posting\PettyCashSpent;
use App\Platform\Money\Money;
use App\Platform\Settings\SchoolModules;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * The worked examples of the payables posting recipes (design 4.4, 10.5; plan G5), as one A4 PDF for the school's
 * accountant to sign off before Payables goes live: P11 (a bill of stationery and equipment approved), P12 (an opening
 * bill), P13 (that bill paid from the bank with tax deducted) and P14 (petty cash spent). Each is the real recipe's
 * request (the Posting class itself, so the sheet cannot drift from what is posted) for a made-up supplier at the
 * school's own accounts: its first bank and petty cash accounts, the stationery account (5120) and equipment (1510)
 * when a bill may be charged to them, else its first such account, and the accounts its mappings point at. No real
 * bill or supplier is read. Never stored.
 */
final readonly class PostingExamplesPdf extends ModulePostingExamples
{
    /** The made-up supplier of every example: the party shown as "the supplier". */
    private const string SUPPLIER = 'example-supplier';

    /** The day of the examples: March after a switch-over on 1 January 2027, as the fee examples. */
    private const string ON = '2027-03-10';

    /** The switch-over date of the opening example. */
    private const string SWITCH_OVER = '2027-01-01';

    /** The accounts the bill is charged to when the school has them: stationery, and equipment. */
    private const array CHARGED_TO = ['5120', '1510'];

    public function __construct(PostingExampleSheets $sheets, private ChartAccounts $chart, private MoneyAccounts $money, private SchoolModules $modules)
    {
        parent::__construct($sheets);
    }

    protected function texts(): string
    {
        return 'payables.posting_examples';
    }

    protected function party(): string
    {
        return (string) __('payables.posting_examples.the_supplier');
    }

    /**
     * Why the school's examples cannot be shown yet, as a translation key, or null: Payables not switched on, no
     * account a bill may be charged to, or no bank or petty cash account.
     */
    public function refusal(): ?string
    {
        return match (true) {
            ! $this->modules->isOn('payables') => 'payables.posting_examples.not_switched_on',
            $this->charged() === [] => 'payables.posting_examples.no_purchase_account',
            $this->bank() === null || $this->pettyCash() === null => 'payables.posting_examples.no_money_account',
            default => null,
        };
    }

    /**
     * P11: a bill of Nu. 12,000 of stationery and Nu. 30,000 of equipment (when the school has both); P12: Nu. 8,000
     * owed in the old books; P13: the bill paid from the bank, Nu. 840 (2%) of tax deducted; P14: Nu. 1,500 of
     * stationery from petty cash.
     *
     * @return list<PostingExample>
     */
    protected function examples(): array
    {
        $charged = $this->charged();
        $bank = $this->bank() ?? throw new LogicException('The school has no bank account.');
        $float = $this->pettyCash() ?? throw new LogicException('The school has no petty cash account.');
        $first = $charged[0] ?? throw new LogicException('The school has no account a bill may be charged to.');
        $on = CarbonImmutable::parse(self::ON);
        $amounts = [Money::ngultrum(12_000), Money::ngultrum(30_000)];
        $lines = [];
        foreach ($charged as $i => $account) {
            $lines[] = ['account_id' => $account->id, 'amount' => $amounts[$i]];
        }
        $total = Money::sum(array_column($lines, 'amount'));
        $withheld = Money::ngultrum(840);

        return [
            $this->example('P11', 'p11',
                BillApproved::request('bill', self::SUPPLIER, $lines, $on, $this->description('p11'))),
            $this->example('P12', 'p12',
                OpeningBill::request('opening-bill', self::SUPPLIER, Money::ngultrum(8_000), CarbonImmutable::parse(self::SWITCH_OVER), $this->description('p12'))),
            $this->example('P13', 'p13',
                BillPaymentRecorded::request('payment', self::SUPPLIER, $total->minus($withheld), $withheld, $bank->id, $on->addDays(15), $this->description('p13'))),
            $this->example('P14', 'p14',
                PettyCashSpent::request('voucher', $first->id, $float->id, Money::ngultrum(1_500), $on->addDays(18), $this->description('p14'))),
        ];
    }

    /**
     * The accounts the example bill is charged to: of CHARGED_TO, those a bill may be charged to here; else the first
     * account a bill may be charged to.
     *
     * @return list<AccountOption>
     */
    private function charged(): array
    {
        $accounts = $this->chart->postable(AccountFilter::purchase());
        $chosen = array_values(array_filter($accounts, fn (AccountOption $account): bool => in_array($account->code, self::CHARGED_TO, true)));
        usort($chosen, fn (AccountOption $a, AccountOption $b): int => array_search($a->code, self::CHARGED_TO, true) <=> array_search($b->code, self::CHARGED_TO, true));

        return $chosen !== [] ? $chosen : array_slice($accounts, 0, 1);
    }

    private function bank(): ?MoneyAccountOption
    {
        return $this->money->list(MoneyKind::Bank)[0] ?? null;
    }

    private function pettyCash(): ?MoneyAccountOption
    {
        return $this->money->list(MoneyKind::PettyCash)[0] ?? null;
    }
}
