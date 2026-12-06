<?php

declare(strict_types=1);

namespace App\Modules\Payables\Reports;

use App\Modules\Ledger\Contracts\PartyBalances;
use App\Modules\Ledger\Contracts\PartyKind;
use App\Modules\Payables\PayablesPermission;
use App\Modules\Payables\Posting\BillApproved;
use App\Modules\Payables\Support\PaymentAccounts;
use App\Platform\Http\FieldInput;
use App\Platform\Money\Money;
use App\Platform\Reporting\Contracts\Report;
use App\Platform\Tenancy\SchoolClock;
use App\Platform\Ui\Table\Column;
use Carbon\CarbonImmutable;

/**
 * What every payables report of design 8.1 shares (plan E5): its key, its title (`payables.reports.<name>.title`) and
 * its permission, payables.report.view (the accountant, the principal, the school admin and support; never a
 * facilitator, D33); the reports by key, and the params each reads from the screen's (or a queued run's) untrusted
 * values. Each reads only through Queries (no writes, no locks). No report names a supplier's bank details.
 */
abstract class PayablesReport implements Report
{
    public const string KEY = '';

    public const string OWED_BY_SUPPLIER = 'payables.owed_by_supplier';

    public const string AGEING = 'payables.ageing';

    public const string DUE_THIS_WEEK = 'payables.due_this_week';

    public const string EXPENSES_BY_ACCOUNT = 'payables.expenses_by_account';

    public const string EXPENSES_BY_SUPPLIER = 'payables.expenses_by_supplier';

    public const string PETTY_CASH_BOOK = 'payables.petty_cash_book';

    /** In the order the screen lists them (and the manifest registers them). */
    public const array KEYS = [
        self::OWED_BY_SUPPLIER, self::AGEING, self::DUE_THIS_WEEK, self::EXPENSES_BY_ACCOUNT, self::EXPENSES_BY_SUPPLIER, self::PETTY_CASH_BOOK,
    ];

    /** The params each report reads (the screen's filters; nothing else is passed to an export). */
    public const array PARAMS = [
        self::OWED_BY_SUPPLIER => [],
        self::AGEING => [],
        self::DUE_THIS_WEEK => [],
        self::EXPENSES_BY_ACCOUNT => ['from', 'to'],
        self::EXPENSES_BY_SUPPLIER => ['from', 'to'],
        self::PETTY_CASH_BOOK => ['account', 'from', 'to'],
    ];

    public function key(): string
    {
        return static::KEY;
    }

    public function title(): string
    {
        return 'payables.reports.'.substr(static::KEY, strlen('payables.')).'.title';
    }

    public function permission(): string
    {
        return PayablesPermission::REPORT_VIEW;
    }

    /**
     * $key's params with every default filled in (this month to today; the first float): what the screen shows and an
     * export is given, so the audit names the period. Only the report's own params (PARAMS).
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string>|null  $floats  the live floats, when the caller has read them already
     * @return array<string, string>
     */
    public static function resolve(string $key, array $params, ?array $floats = null): array
    {
        $names = self::PARAMS[$key] ?? [];
        $resolved = [];
        if (in_array('account', $names, true)) {
            $resolved['account'] = self::float($params, $floats) ?? '';
        }
        if (in_array('from', $names, true)) {
            [$from, $to] = self::range($params);
            $resolved['from'] = $from->toDateString();
            $resolved['to'] = $to->toDateString();
        }

        return $resolved;
    }

    /**
     * The range $params name (`from`, `to`): by default this month to today; back to front, the right way round.
     *
     * @param  array<string, mixed>  $params
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function range(array $params): array
    {
        $today = self::today();
        $from = self::date($params['from'] ?? null) ?? $today->startOfMonth();
        $to = self::date($params['to'] ?? null) ?? $today;

        return $from->greaterThan($to) ? [$to, $from] : [$from, $to];
    }

    /**
     * The petty cash float $params name (`account`) when it is one of the school's live floats ($floats, read here when
     * not given), else the first; null while there is none.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string>|null  $floats
     */
    public static function float(array $params, ?array $floats = null): ?string
    {
        $floats ??= app(PaymentAccounts::class)->pettyCash();
        $account = $params['account'] ?? null;

        return is_string($account) && array_key_exists($account, $floats) ? $account : (array_key_first($floats) ?? null);
    }

    /**
     * The total, then accounts payable in the ledger (PartyBalances, every supplier) and the difference, which must be
     * nothing, each a row with its figure in $column: how the reports of what is owed end.
     *
     * @return list<array<string, string|Money>>
     */
    protected static function tie(Money $total, string $column): array
    {
        $books = Money::sum(app(PartyBalances::class)->balances(BillApproved::PAYABLE, PartyKind::Supplier));

        return [
            ['name' => (string) __('payables.reports.total'), $column => $total],
            ['name' => (string) __('payables.reports.books_payable'), $column => $books],
            ['name' => (string) __('payables.reports.difference'), $column => $total->minusAllowingNegative($books)],
        ];
    }

    /**
     * An expense report's figures for one group: what was charged, what voids gave back, and the net.
     *
     * @param  array{charged: Money, voided: Money}  $group
     * @return array{charged: Money, voided: Money, net: Money}
     */
    protected static function expenseFigures(array $group): array
    {
        return ['charged' => $group['charged'], 'voided' => $group['voided'], 'net' => $group['charged']->minusAllowingNegative($group['voided'])];
    }

    /**
     * An expense report's Total row over $groups.
     *
     * @param  array<array{charged: Money, voided: Money}>  $groups
     * @return array{name: string, charged: Money, voided: Money, net: Money}
     */
    protected static function expenseTotal(array $groups): array
    {
        return ['name' => (string) __('payables.reports.total'), ...self::expenseFigures([
            'charged' => Money::sum(array_column($groups, 'charged')),
            'voided' => Money::sum(array_column($groups, 'voided')),
        ])];
    }

    /**
     * What a figure of these documents is beside the ledger's ($books), and the difference, which must be nothing.
     *
     * @return array{books: Money, difference: Money}
     */
    protected static function tiedTo(Money $figure, Money $books): array
    {
        return ['books' => $books, 'difference' => $figure->minusAllowingNegative($books)];
    }

    /** Today, in the school, as a calendar day. */
    public static function today(): CarbonImmutable
    {
        return app(SchoolClock::class)->today()->startOfDay();
    }

    /** "1 Nov 2026 to 30 Nov 2026", or the one day. */
    public static function rangeText(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $from->equalTo($to) ? self::dayText($from) : (string) __('payables.reports.range', ['from' => self::dayText($from), 'to' => self::dayText($to)]);
    }

    /** A day as the kit shows one: 1 Mar 2026. */
    public static function dayText(CarbonImmutable $day): string
    {
        return $day->format(Column::DATE_FORMAT);
    }

    /** "As of 15 Nov 2026" (the reports of what is owed now). */
    protected static function asOfToday(): string
    {
        return (string) __('payables.reports.as_of', ['day' => self::dayText(self::today())]);
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && FieldInput::isDate($value) ? CarbonImmutable::parse($value)->startOfDay() : null;
    }
}
