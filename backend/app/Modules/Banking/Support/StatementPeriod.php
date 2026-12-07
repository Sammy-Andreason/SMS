<?php

declare(strict_types=1);

namespace App\Modules\Banking\Support;

use App\Modules\Banking\Parsers\ParsedStatement;
use App\Platform\Http\FieldError;
use App\Platform\Reporting\ReportDates;
use Carbon\CarbonImmutable;

/**
 * The period a statement runs for, as the accountant confirms it on the import form (Phase F review I-1, ruling): each
 * end typed, or null for the statement's own line date (the first line's for the start, the last line's for the end).
 * The end may be later than the last line, never earlier, and never after today; the start may be earlier than the
 * first line, never later. So a month whose last bank transaction fell before its last day still has a statement that
 * ends on that day, and can be reconciled as of it.
 */
final readonly class StatementPeriod
{
    public function __construct(public ?CarbonImmutable $from = null, public ?CarbonImmutable $to = null) {}

    /**
     * $statement (its period its first and last line dates) with the period $period confirms, checked against $today;
     * the statement as read when $period is null.
     *
     * @throws FieldError `period_from|banking.statement.period_from_after_first_line`,
     *                    `period_to|banking.statement.period_to_before_last_line`,
     *                    `period_to|banking.statement.period_to_future`
     */
    public static function apply(ParsedStatement $statement, ?self $period, CarbonImmutable $today): ParsedStatement
    {
        $from = $period?->from === null ? $statement->from : CarbonImmutable::parse($period->from->toDateString());
        $to = $period?->to === null ? $statement->to : CarbonImmutable::parse($period->to->toDateString());
        if ($from->toDateString() > $statement->from->toDateString()) {
            throw new FieldError('period_from', 'banking.statement.period_from_after_first_line', ['day' => ReportDates::dayText($statement->from)]);
        }
        if ($to->toDateString() < $statement->to->toDateString()) {
            throw new FieldError('period_to', 'banking.statement.period_to_before_last_line', ['day' => ReportDates::dayText($statement->to)]);
        }
        // Only an end the accountant moved later is held to today: the lines' own dates are the bank's.
        if ($to->toDateString() > $statement->to->toDateString() && $to->toDateString() > $today->toDateString()) {
            throw new FieldError('period_to', 'banking.statement.period_to_future');
        }

        return $statement->withPeriod($from, $to);
    }
}
