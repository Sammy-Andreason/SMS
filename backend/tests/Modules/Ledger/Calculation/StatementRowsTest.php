<?php

declare(strict_types=1);

use App\Modules\Ledger\Calculation\StatementRows;
use App\Modules\Ledger\Contracts\AccountType;
use App\Platform\Money\Money;

/*
 * A statement's rows (plan G1, M14): accounts under their groups, a total per group and per type, an account at nothing
 * in every column left out; a contra account (4100) reads as a deduction because its normal-side figure is negative.
 */

/**
 * @return array{id: string, code: string, name: string, parent_id: string|null, type: AccountType}
 */
function srAccount(string $code, string $name, AccountType $type, ?string $parent = null): array
{
    return ['id' => 'id-'.$code, 'code' => $code, 'name' => $name, 'parent_id' => $parent === null ? null : 'id-'.$parent, 'type' => $type];
}

/**
 * The rows as [row_kind, code, label, amounts as text] for a short comparison.
 *
 * @param  list<array{row_kind: string, code: string|null, label: string, amounts: list<Money|null>}>  $rows
 * @return list<array{string, string|null, string, list<string|null>}>
 */
function srText(array $rows): array
{
    return array_map(fn (array $row): array => [$row['row_kind'], $row['code'], $row['label'], array_map(fn (?Money $m): ?string => $m?->formatShort(), $row['amounts'])], $rows);
}

it('groups 5110 and 5120 under teaching and learning with a subtotal', function (): void {
    $accounts = [
        srAccount('5100', 'Teaching and learning', AccountType::Expense),
        srAccount('5110', 'Books and learning materials', AccountType::Expense, '5100'),
        srAccount('5120', 'Stationery and printing', AccountType::Expense, '5100'),
        srAccount('5130', 'Activities and events', AccountType::Expense, '5100'),
        srAccount('5600', 'Depreciation', AccountType::Expense),
    ];
    $amounts = ['id-5110' => Money::ngultrum(1_000), 'id-5120' => Money::ngultrum(250), 'id-5130' => Money::zero(), 'id-5600' => Money::ngultrum(40)];

    expect(srText(StatementRows::grouped($accounts, $amounts)))->toBe([
        ['heading', null, __('ledger.statement.heading.expense'), [null]],
        ['heading', '5100', 'Teaching and learning', [null]],
        ['line', '5110', 'Books and learning materials', ['1,000']],
        ['line', '5120', 'Stationery and printing', ['250']],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Teaching and learning']), ['1,250']],
        ['line', '5600', 'Depreciation', ['40']],
        ['total', null, __('ledger.statement.total.expense'), ['1,290']],
    ]);
});

it('reads a contra income account as a deduction inside income', function (): void {
    $accounts = [
        srAccount('4000', 'Fee income', AccountType::Income),
        srAccount('4010', 'Tuition fees', AccountType::Income, '4000'),
        srAccount('4100', 'Fee concessions and scholarships', AccountType::Income),
    ];

    expect(srText(StatementRows::grouped($accounts, ['id-4010' => Money::ngultrum(10_000), 'id-4100' => Money::ngultrum(-1_500)])))->toBe([
        ['heading', null, __('ledger.statement.heading.income'), [null]],
        ['heading', '4000', 'Fee income', [null]],
        ['line', '4010', 'Tuition fees', ['10,000']],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Fee income']), ['10,000']],
        ['line', '4100', 'Fee concessions and scholarships', ['-1,500']],
        ['total', null, __('ledger.statement.total.income'), ['8,500']],
    ]);
});

it('keeps an account with a figure in any column, by type in the chart order, and leaves out a group with nothing', function (): void {
    $accounts = [
        srAccount('5100', 'Teaching and learning', AccountType::Expense),
        srAccount('5110', 'Books and learning materials', AccountType::Expense, '5100'),
        srAccount('5200', 'Premises', AccountType::Expense),
        srAccount('5210', 'Rent', AccountType::Expense, '5200'),
        srAccount('4210', 'Bank interest', AccountType::Income),
    ];
    $now = ['id-4210' => Money::ngultrum(5)];
    $before = ['id-5110' => Money::ngultrum(70), 'id-4210' => Money::ngultrum(3)];

    expect(srText(StatementRows::grouped($accounts, $now, $before)))->toBe([
        ['heading', null, __('ledger.statement.heading.income'), [null, null]],
        ['line', '4210', 'Bank interest', ['5', '3']],
        ['total', null, __('ledger.statement.total.income'), ['5', '3']],
        ['heading', null, __('ledger.statement.heading.expense'), [null, null]],
        ['heading', '5100', 'Teaching and learning', [null, null]],
        ['line', '5110', 'Books and learning materials', ['0', '70']],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Teaching and learning']), ['0', '70']],
        ['total', null, __('ledger.statement.total.expense'), ['0', '70']],
    ]);
});

it('nests a group inside a group, shows a group\'s own figure, and lists an account whose parent is not given at the top level, by code', function (): void {
    $accounts = [
        srAccount('1500', 'Fixed assets', AccountType::Asset),
        srAccount('1510', 'Furniture and equipment', AccountType::Asset, '1500'),
        srAccount('1550', 'Vehicles group', AccountType::Asset, '1500'),
        srAccount('1551', 'Bus', AccountType::Asset, '1550'),
        srAccount('1590', 'Accumulated depreciation', AccountType::Asset, '1500'),
        srAccount('1100', 'Bank account 1', AccountType::Asset, '1000'),
    ];
    $amounts = ['id-1500' => Money::ngultrum(1), 'id-1510' => Money::ngultrum(200), 'id-1551' => Money::ngultrum(900), 'id-1590' => Money::ngultrum(-100), 'id-1100' => Money::ngultrum(50)];

    expect(srText(StatementRows::grouped($accounts, $amounts)))->toBe([
        ['heading', null, __('ledger.statement.heading.asset'), [null]],
        ['line', '1100', 'Bank account 1', ['50']],
        ['heading', '1500', 'Fixed assets', [null]],
        ['line', '1500', 'Fixed assets', ['1']],
        ['line', '1510', 'Furniture and equipment', ['200']],
        ['heading', '1550', 'Vehicles group', [null]],
        ['line', '1551', 'Bus', ['900']],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Vehicles group']), ['900']],
        ['line', '1590', 'Accumulated depreciation', ['-100']],
        ['total', null, __('ledger.statement.group_total', ['name' => 'Fixed assets']), ['1,001']],
        ['total', null, __('ledger.statement.total.asset'), ['1,051']],
    ]);
});

it('adds lines worked out by the report at the end of their type, always shown and counted in its total', function (): void {
    $accounts = [srAccount('3000', 'Owner\'s capital', AccountType::Equity), srAccount('3900', 'Opening balance equity', AccountType::Equity)];
    $lines = [AccountType::Equity->value => [
        ['label' => 'Accumulated surplus', 'amounts' => [Money::ngultrum(300)]],
        ['label' => 'Surplus for the year to date', 'amounts' => [Money::zero()]],
    ]];

    expect(srText(StatementRows::withLines($accounts, $lines, ['id-3000' => Money::ngultrum(1_000)])))->toBe([
        ['heading', null, __('ledger.statement.heading.equity'), [null]],
        ['line', '3000', 'Owner\'s capital', ['1,000']],
        ['line', null, 'Accumulated surplus', ['300']],
        ['line', null, 'Surplus for the year to date', ['0']],
        ['total', null, __('ledger.statement.total.equity'), ['1,300']],
    ])
        ->and(StatementRows::grouped($accounts, []))->toBe([]);
});

it('gives every row its amounts as a list, even when the columns come by name', function (): void {
    $accounts = [srAccount('5100', 'Teaching and learning', AccountType::Expense), srAccount('5110', 'Books and learning materials', AccountType::Expense, '5100')];
    // A spread of named columns arrives keyed by name (PHP collects named arguments under their names).
    $rows = StatementRows::grouped($accounts, ...['actual' => ['id-5110' => Money::ngultrum(70)], 'budget' => ['id-5110' => Money::ngultrum(100)]]);

    expect(array_map(fn (array $row): array => array_keys($row['amounts']), $rows))->toBe(array_fill(0, 5, [0, 1]))
        ->and(srText($rows))->toBe([
            ['heading', null, __('ledger.statement.heading.expense'), [null, null]],
            ['heading', '5100', 'Teaching and learning', [null, null]],
            ['line', '5110', 'Books and learning materials', ['70', '100']],
            ['total', null, __('ledger.statement.group_total', ['name' => 'Teaching and learning']), ['70', '100']],
            ['total', null, __('ledger.statement.total.expense'), ['70', '100']],
        ]);
});

it('totals a column\'s accounts of one type, leaving out the others and accounts of no known type', function (): void {
    $types = ['id-4010' => AccountType::Income, 'id-4100' => AccountType::Income, 'id-5110' => AccountType::Expense];
    $column = ['id-4010' => Money::ngultrum(1_000), 'id-4100' => Money::ngultrum(-100), 'id-5110' => Money::ngultrum(300), 'id-9999' => Money::ngultrum(7)];

    expect(StatementRows::ofType($column, $types, AccountType::Income)->formatShort())->toBe(Money::ngultrum(900)->formatShort())
        ->and(StatementRows::ofType($column, $types, AccountType::Expense)->formatShort())->toBe(Money::ngultrum(300)->formatShort())
        ->and(StatementRows::ofType($column, $types, AccountType::Asset)->isZero())->toBeTrue();
});

it('works out the variance, actual less budget, for every account in either', function (): void {
    $variance = StatementRows::variance(
        ['id-a' => Money::ngultrum(500), 'id-b' => Money::ngultrum(200)],
        ['id-b' => Money::ngultrum(350), 'id-c' => Money::ngultrum(40)],
    );

    expect(array_map(fn (Money $m): string => $m->formatShort(), $variance))->toBe([
        'id-a' => Money::ngultrum(500)->formatShort(),
        'id-b' => Money::ngultrum(-150)->formatShort(),
        'id-c' => Money::ngultrum(-40)->formatShort(),
    ]);
});

it('works out the surplus, income less expenditure, of each column in order', function (): void {
    $types = ['id-4010' => AccountType::Income, 'id-5110' => AccountType::Expense, 'id-1100' => AccountType::Asset];
    $surplus = StatementRows::surplus([
        'first' => ['id-4010' => Money::ngultrum(1_000), 'id-5110' => Money::ngultrum(300), 'id-1100' => Money::ngultrum(50)],
        'second' => ['id-5110' => Money::ngultrum(80)],
    ], $types);

    expect(array_map(fn (Money $m): string => $m->formatShort(), $surplus))->toBe([Money::ngultrum(700)->formatShort(), Money::ngultrum(-80)->formatShort()]);
});
