<?php

declare(strict_types=1);

use App\Modules\Ledger\Calculation\CashFlow;
use App\Modules\Ledger\Contracts\CashFlowActivity;
use App\Platform\Money\Money;

/*
 * The cash flow grouping (design 8.3; plan G2; D50): the non-money lines of the money journals, net per account as
 * credits less debits (money in is positive), grouped by the account's activity (none reads as operating) and labelled
 * by mapping key, else the account's name. A row that nets to nothing is left out.
 */

/**
 * @param  list<string>  $keys
 * @return array{account_id: string, mapping_keys: list<string>, name: string, activity: ?CashFlowActivity, debit: Money, credit: Money}
 */
function cfLine(string $name, ?CashFlowActivity $activity, int $debit, int $credit, array $keys = []): array
{
    return ['account_id' => 'id-'.$name, 'mapping_keys' => $keys, 'name' => $name, 'activity' => $activity, 'debit' => Money::ngultrum($debit), 'credit' => Money::ngultrum($credit)];
}

/**
 * A section's rows as [label => amount as text].
 *
 * @param  list<array{label: string, amount: Money}>  $rows
 * @return array<string, string>
 */
function cfText(array $rows): array
{
    $text = [];
    foreach ($rows as $row) {
        $text[$row['label']] = $row['amount']->formatShort();
    }

    return $text;
}

it('keeps an account named by digits as a text label', function (): void {
    // PHP reads a numeric array key as a number; the label stays text.
    $flow = CashFlow::statement([cfLine('2026', null, 0, 700)]);

    expect($flow['operating'])->toHaveCount(1)
        ->and($flow['operating'][0]['label'])->toBe('2026');
});

it('reads credits less debits as money in, and groups by activity with none as operating', function (): void {
    $flow = CashFlow::statement([
        cfLine('Tuition fees', null, 0, 5_000),
        cfLine('Salaries', CashFlowActivity::Operating, 3_000, 0),
        cfLine('Furniture and equipment', CashFlowActivity::Investing, 1_200, 0),
        cfLine("Owner's capital", CashFlowActivity::Financing, 0, 10_000),
    ]);

    expect(cfText($flow['operating']))->toBe(['Tuition fees' => '5,000', 'Salaries' => '-3,000'])
        ->and(cfText($flow['investing']))->toBe(['Furniture and equipment' => '-1,200'])
        ->and(cfText($flow['financing']))->toBe(["Owner's capital" => '10,000'])
        ->and($flow['net']->formatShort())->toBe('10,800');
});

it('labels by mapping key, falls back to the name, and puts receivable and advance together as fees received', function (): void {
    $flow = CashFlow::statement([
        cfLine('Fees receivable', CashFlowActivity::Operating, 0, 4_000, ['fees.receivable']),
        cfLine('Fees received in advance', CashFlowActivity::Operating, 0, 500, ['fees.advance']),
        cfLine('Accounts payable', CashFlowActivity::Operating, 2_000, 0, ['payables.payable']),
        cfLine('Tax deducted at source', CashFlowActivity::Operating, 0, 100, ['some.other', 'payables.tax_withheld']),
        cfLine('Electricity', null, 300, 0, ['some.other']),
    ]);

    expect(cfText($flow['operating']))->toBe([
        __('ledger.cash_flow.fees_received') => '4,500',
        __('ledger.cash_flow.paid_to_suppliers') => '-2,000',
        __('ledger.cash_flow.tax_withheld') => '100',
        'Electricity' => '-300',
    ])->and(__('ledger.cash_flow.fees_received'))->toBe('Fees received')
        ->and(__('ledger.cash_flow.paid_to_suppliers'))->toBe('Paid to suppliers')
        ->and(__('ledger.cash_flow.tax_withheld'))->toBe('Tax deducted, held');
});

it('nets several lines of one account and leaves out a row at nothing', function (): void {
    $flow = CashFlow::statement([
        cfLine('Accounts payable', CashFlowActivity::Operating, 2_000, 0, ['payables.payable']),
        cfLine('Accounts payable', CashFlowActivity::Operating, 0, 2_000, ['payables.payable']),
        cfLine('Tuition fees', null, 0, 700),
        cfLine('Tuition fees', null, 200, 0),
    ]);

    expect(cfText($flow['operating']))->toBe(['Tuition fees' => '500'])
        ->and($flow['investing'])->toBe([])
        ->and($flow['financing'])->toBe([])
        ->and($flow['net']->formatShort())->toBe('500');
});

it('gives nothing for no lines', function (): void {
    $flow = CashFlow::statement([]);

    expect($flow['operating'])->toBe([])->and($flow['net']->isZero())->toBeTrue();
});
