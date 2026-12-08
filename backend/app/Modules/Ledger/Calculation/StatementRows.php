<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Calculation;

use App\Modules\Ledger\Contracts\AccountType;
use App\Platform\Money\Money;

/**
 * A financial statement's rows (plan G1, M14): flat rows a report, the kit's table and the PDF style by `row_kind`. Per
 * account type, in the chart's order (assets, liabilities, equity, income, expense), a heading, its accounts under
 * their groups (a group's heading, its accounts and groups by code, "Total <group>"), then "Total <type>". Each column
 * is a map of account id to the account's figure on its normal side (NormalSide), so a contra account (4100 Fee
 * concessions, 1590 Accumulated depreciation) reads below nothing inside its type, a deduction, with nothing special
 * about it. An account at nothing in every column is left out, and so is a group with nothing left in it. An account
 * whose parent is not among the accounts given is listed at the top of its type. Pure.
 *
 * @phpstan-type StatementAccount array{id: string, code: string, name: string, parent_id: string|null, type: AccountType}
 * @phpstan-type StatementRow array{row_kind: 'heading'|'line'|'total', code: string|null, label: string, amounts: list<Money|null>}
 * @phpstan-type WorkedLine array{label: string, amounts: list<Money>}
 */
final class StatementRows
{
    /**
     * @param  list<StatementAccount>  $accounts
     * @param  array<string, Money>  ...$columns
     * @return list<StatementRow>
     */
    public static function grouped(array $accounts, array ...$columns): array
    {
        return self::withLines($accounts, [], ...$columns);
    }

    /**
     * As grouped(), with lines the report works out itself (the balance sheet's accumulated surplus and surplus for the
     * year): by account type, after that type's accounts and before its total, which counts them. They are always
     * shown, even at nothing, and bring their type's heading and total with them.
     *
     * @param  list<StatementAccount>  $accounts
     * @param  array<string, list<WorkedLine>>  $lines  by AccountType value
     * @param  array<string, Money>  ...$columns
     * @return list<StatementRow>
     */
    public static function withLines(array $accounts, array $lines, array ...$columns): array
    {
        // A spread of named columns arrives keyed by name; each row's amounts are a list, in the columns' order.
        // Equivalent mutants marked in this method: the filtered accounts are only looped over, and a translated key
        // is always text.
        $columns = array_values($columns);
        usort($accounts, fn (array $a, array $b): int => strcmp($a['code'], $b['code']));

        $rows = [];
        foreach (AccountType::cases() as $type) {
            $ofType = array_values(array_filter($accounts, fn (array $account): bool => $account['type'] === $type)); // @pest-mutate-ignore: UnwrapArrayValues
            $given = array_flip(array_column($ofType, 'id'));
            $children = [];
            $roots = [];
            foreach ($ofType as $account) {
                if ($account['parent_id'] !== null && isset($given[$account['parent_id']])) {
                    $children[$account['parent_id']][] = $account;
                } else {
                    $roots[] = $account;
                }
            }

            $body = [];
            $total = self::nothing(count($columns));
            foreach ($roots as $root) {
                [$nodeRows, $amounts] = self::node($root, $children, $columns);
                array_push($body, ...$nodeRows);
                $total = self::added($total, $amounts);
            }
            foreach ($lines[$type->value] ?? [] as $line) {
                $body[] = self::row('line', null, $line['label'], $line['amounts']);
                $total = self::added($total, $line['amounts']);
            }
            if ($body === []) {
                continue;
            }

            $rows[] = self::row('heading', null, (string) __('ledger.statement.heading.'.$type->value), array_fill(0, count($columns), null)); // @pest-mutate-ignore: RemoveStringCast
            array_push($rows, ...$body);
            $rows[] = self::row('total', null, (string) __('ledger.statement.total.'.$type->value), $total); // @pest-mutate-ignore: RemoveStringCast
        }

        return $rows;
    }

    /**
     * The total of $column's accounts of $type ($types: account id to type; an account of no known type counts nowhere).
     *
     * @param  array<string, Money>  $column
     * @param  array<string, AccountType>  $types
     */
    public static function ofType(array $column, array $types, AccountType $type): Money
    {
        return Money::sum(array_filter($column, fn (Money $figure, string $id): bool => ($types[$id] ?? null) === $type, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Actual less budget, per account in either: above nothing is more income, or more spending, than planned.
     *
     * @param  array<string, Money>  $actual
     * @param  array<string, Money>  $budget
     * @return array<string, Money>
     */
    public static function variance(array $actual, array $budget): array
    {
        $variance = [];
        foreach (array_keys($actual + $budget) as $accountId) {
            $variance[$accountId] = ($actual[$accountId] ?? Money::zero())->minusAllowingNegative($budget[$accountId] ?? Money::zero());
        }

        return $variance;
    }

    /**
     * The surplus (deficit) of each column, income less expenditure, as a list in the columns' order (for a variance
     * column, the surplus's own variance).
     *
     * @param  array<array-key, array<string, Money>>  $columns
     * @param  array<string, AccountType>  $types
     * @return list<Money>
     */
    public static function surplus(array $columns, array $types): array
    {
        return array_values(array_map(fn (array $column): Money => AccumulatedSurplus::forYear(self::ofType($column, $types, AccountType::Income), self::ofType($column, $types, AccountType::Expense)), $columns));
    }

    /**
     * $account's rows and its figures (with everything under it): a line for an account with no children; for a group,
     * its heading, its own figure as a line when it has one, its children, and its total.
     *
     * @param  StatementAccount  $account
     * @param  array<string, list<StatementAccount>>  $children
     * @param  list<array<string, Money>>  $columns
     * @return array{list<StatementRow>, list<Money>}
     */
    private static function node(array $account, array $children, array $columns): array
    {
        $own = array_map(fn (array $column): Money => $column[$account['id']] ?? Money::zero(), $columns);
        $body = self::isNothing($own) ? [] : [self::row('line', $account['code'], $account['name'], $own)];
        $kids = $children[$account['id']] ?? [];
        if ($kids === []) {
            return [$body, $own];
        }

        $amounts = $own;
        foreach ($kids as $kid) {
            [$kidRows, $kidAmounts] = self::node($kid, $children, $columns);
            array_push($body, ...$kidRows);
            $amounts = self::added($amounts, $kidAmounts);
        }
        if ($body === []) {
            return [[], $amounts];
        }

        return [[
            self::row('heading', $account['code'], $account['name'], array_fill(0, count($columns), null)),
            ...$body,
            self::row('total', null, (string) __('ledger.statement.group_total', ['name' => $account['name']]), $amounts), // @pest-mutate-ignore: RemoveStringCast
        ], $amounts];
    }

    /**
     * @param  'heading'|'line'|'total'  $kind
     * @param  list<Money|null>  $amounts
     * @return StatementRow
     */
    private static function row(string $kind, ?string $code, string $label, array $amounts): array
    {
        return ['row_kind' => $kind, 'code' => $code, 'label' => $label, 'amounts' => $amounts];
    }

    /** @return list<Money> */
    private static function nothing(int $width): array
    {
        // Equivalent mutants marked: added() maps by position, so the start key never shows.
        return array_fill(0, $width, Money::zero()); // @pest-mutate-ignore: IncrementInteger,DecrementInteger
    }

    /**
     * @param  list<Money>  $a
     * @param  list<Money>  $b
     * @return list<Money>
     */
    private static function added(array $a, array $b): array
    {
        // array_map fills a shorter $b with null.
        return array_map(fn (Money $x, ?Money $y): Money => $x->plus($y ?? Money::zero()), $a, $b);
    }

    /** @param  list<Money>  $amounts */
    private static function isNothing(array $amounts): bool
    {
        foreach ($amounts as $amount) {
            if (! $amount->isZero()) {
                return false;
            }
        }

        return true;
    }
}
