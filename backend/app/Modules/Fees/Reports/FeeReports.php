<?php

declare(strict_types=1);

namespace App\Modules\Fees\Reports;

use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * The fee reports of design 8.1 (C14), by key, and what they share: their params read from the screen's (or a queued
 * run's) untrusted values. A day is `Y-m-d` and real, else the default; a range whose ends are back to front is read
 * the right way round. Each report is a Report for fees.report.view (D33: the accountant, the principal, the school
 * admin and support; never a facilitator), listed in the manifest's `reports` in this order.
 */
final class FeeReports
{
    public const string DAILY_COLLECTION = 'fees.daily_collection';

    public const string COLLECTIONS = 'fees.collections';

    public const string OUTSTANDING_BY_CLASS = 'fees.outstanding_by_class';

    public const string DEFAULTERS = 'fees.defaulters';

    public const string ADJUSTMENTS = 'fees.adjustments';

    public const string VOIDED_RECEIPTS = 'fees.voided_receipts';

    public const string RECEIPT_REGISTER = 'fees.receipt_register';

    public const string INCOME = 'fees.income';

    public const string OUTSTANDING_AS_OF = 'fees.outstanding_as_of';

    public const string DEPOSITS_HELD = 'fees.deposits_held';

    public const string PLAN_DISCOUNTS_GIVEN = 'fees.plan_discounts_given';

    /** @var list<string> */
    public const array KEYS = [
        self::DAILY_COLLECTION, self::COLLECTIONS, self::OUTSTANDING_BY_CLASS, self::DEFAULTERS,
        self::ADJUSTMENTS, self::VOIDED_RECEIPTS, self::RECEIPT_REGISTER, self::INCOME, self::OUTSTANDING_AS_OF, self::DEPOSITS_HELD,
        self::PLAN_DISCOUNTS_GIVEN,
    ];

    /** The params each report reads (the screen's filters; nothing else is passed to an export). */
    public const array PARAMS = [
        self::DAILY_COLLECTION => ['day'],
        self::COLLECTIONS => ['from', 'to', 'by'],
        self::OUTSTANDING_BY_CLASS => [],
        self::DEFAULTERS => [],
        self::ADJUSTMENTS => ['from', 'to'],
        self::VOIDED_RECEIPTS => ['from', 'to'],
        self::RECEIPT_REGISTER => ['year'],
        self::INCOME => ['from', 'to'],
        self::OUTSTANDING_AS_OF => ['day'],
        self::DEPOSITS_HELD => ['show'],
        self::PLAN_DISCOUNTS_GIVEN => ['from', 'to', 'flagged'],
    ];

    /**
     * $key's params with every default filled in (today, this month, by day, today's financial year): what the screen
     * shows and an export is given, so the audit names the period and a queued run reads the rows asked for, whenever
     * it runs (the Report contract: the same params give the same rows). Only the report's own params (PARAMS).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, string>
     */
    public static function resolve(string $key, array $params): array
    {
        $names = self::PARAMS[$key] ?? [];
        $resolved = [];
        if (in_array('day', $names, true)) {
            $resolved['day'] = self::day($params, 'day', app(SchoolClock::class)->today())->toDateString();
        }
        if (in_array('from', $names, true)) {
            [$from, $to] = self::range($params);
            $resolved['from'] = $from->toDateString();
            $resolved['to'] = $to->toDateString();
        }
        if (in_array('by', $names, true)) {
            $resolved['by'] = CollectionsByPeriod::by($params);
        }
        if (in_array('year', $names, true)) {
            $resolved['year'] = (string) ReceiptRegister::year($params);
        }
        if (in_array('show', $names, true)) {
            $resolved['show'] = SecurityDepositsHeld::show($params);
        }
        if (in_array('flagged', $names, true)) {
            $resolved['flagged'] = PlanDiscountsGiven::flagged($params);
        }

        return $resolved;
    }

    /**
     * $params[$key] as a calendar day when it is a real `Y-m-d` day, else $default (Platform\Reporting\ReportDates, the
     * one rule of every module's report dates).
     *
     * @param  array<string, mixed>  $params
     */
    public static function day(array $params, string $key, CarbonImmutable $default): CarbonImmutable
    {
        return ReportDates::day($params, $key, $default);
    }

    /**
     * The range $params name (`from`, `to`): by default this month to today; back to front, the right way round.
     *
     * @param  array<string, mixed>  $params
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public static function range(array $params): array
    {
        return ReportDates::range($params);
    }

    /** "1 Nov 2026 to 30 Nov 2026", or the one day. */
    public static function rangeText(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return ReportDates::rangeText($from, $to, 'fees.reports.range');
    }

    /** A day as the kit shows one: 1 Mar 2026. */
    public static function dayText(CarbonImmutable $day): string
    {
        return ReportDates::dayText($day);
    }

    /**
     * Whether $params (resolved) name a range longer than a year: drawn on screen no more, and exported as a queued run
     * (review M0, M8).
     *
     * @param  array<string, mixed>  $params
     */
    public static function longerThanAYear(array $params): bool
    {
        if (! isset($params['from'], $params['to'])) {
            return false;
        }
        [$from, $to] = self::range($params);

        return ! $to->lessThan($from->addYear());
    }
}
