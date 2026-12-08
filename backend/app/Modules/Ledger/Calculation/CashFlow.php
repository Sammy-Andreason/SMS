<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Calculation;

use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Platform\Money\Money;

/**
 * The direct-method cash flow grouping (design 8.3; plan G2; D50, T11). Given the non-money lines of the money journals
 * of a period (CashFlowReads::nonMoneyLines), each account's net is its credits less its debits, so money in is
 * positive; the rows fall under the account's activity (an account with none reads as operating) and are labelled by
 * the first of the account's mapping keys found in LABELS (Fees received, Paid to suppliers, Tax deducted, held), else
 * by the account's name. Rows with one label in one section are one row (fees receivable and fees in advance are both
 * "Fees received"); a row that nets to nothing is left out. `net` is the sum of every row: the change in the money
 * accounts, because each journal balances.
 *
 * @phpstan-type CashFlowLine array{account_id: string, mapping_keys: list<string>, name: string, activity: ?CashFlowActivity, debit: Money, credit: Money}
 * @phpstan-type CashFlowRow array{label: string, amount: Money}
 */
final class CashFlow
{
    /** The label of an account by mapping key (translation keys in lang/en.json), before its own name. */
    public const array LABELS = [
        'fees.receivable' => 'ledger.cash_flow.fees_received',
        'fees.advance' => 'ledger.cash_flow.fees_received',
        'payables.payable' => 'ledger.cash_flow.paid_to_suppliers',
        'payables.tax_withheld' => 'ledger.cash_flow.tax_withheld',
    ];

    /**
     * @param  list<CashFlowLine>  $lines
     * @return array{operating: list<CashFlowRow>, investing: list<CashFlowRow>, financing: list<CashFlowRow>, net: Money}
     */
    public static function statement(array $lines): array
    {
        /** @var array<string, array<string, Money>> $sections activity => label => net, in the order first seen */
        $sections = [CashFlowActivity::Operating->value => [], CashFlowActivity::Investing->value => [], CashFlowActivity::Financing->value => []];
        $net = Money::zero();
        foreach ($lines as $line) {
            $amount = $line['credit']->minusAllowingNegative($line['debit']);
            $section = ($line['activity'] ?? CashFlowActivity::Operating)->value;
            $label = self::label($line);
            $sections[$section][$label] = isset($sections[$section][$label]) ? $sections[$section][$label]->plus($amount) : $amount;
            $net = $net->plus($amount);
        }

        return [
            'operating' => self::rows($sections[CashFlowActivity::Operating->value]),
            'investing' => self::rows($sections[CashFlowActivity::Investing->value]),
            'financing' => self::rows($sections[CashFlowActivity::Financing->value]),
            'net' => $net,
        ];
    }

    /** @param  CashFlowLine  $line */
    private static function label(array $line): string
    {
        // The cast is an equivalent mutant (marked): a key of LABELS always translates to text.
        foreach ($line['mapping_keys'] as $key) {
            if (isset(self::LABELS[$key])) {
                return (string) __(self::LABELS[$key]); // @pest-mutate-ignore: RemoveStringCast
            }
        }

        return $line['name'];
    }

    /**
     * @param  array<string, Money>  $nets
     * @return list<CashFlowRow>
     */
    private static function rows(array $nets): array
    {
        $rows = [];
        foreach ($nets as $label => $amount) {
            if (! $amount->isZero()) {
                $rows[] = ['label' => (string) $label, 'amount' => $amount];
            }
        }

        return $rows;
    }
}
