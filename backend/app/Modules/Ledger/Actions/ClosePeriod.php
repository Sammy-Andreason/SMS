<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Actions;

use App\Modules\Ledger\Contracts\BooksSetup;
use App\Modules\Ledger\Contracts\CloseCheckResult;
use App\Modules\Ledger\Models\FiscalPeriod;
use App\Modules\Ledger\PeriodAction;
use App\Modules\Ledger\Queries\PeriodQueries;
use App\Modules\Ledger\Support\CloseChecklist;
use App\Modules\Ledger\Support\LedgerCloseChecks;
use App\Modules\Ledger\Support\LedgerText;
use App\Modules\Ledger\Support\PeriodTransition;
use App\Platform\Audit\AuditReason;
use App\Platform\Authorization\AccessContext;
use App\Platform\Database\Transactions;
use App\Platform\Http\FieldError;
use App\Platform\Reporting\ReportDates;
use App\Platform\Tenancy\SchoolClock;
use Carbon\CarbonImmutable;

/**
 * Closes a month (design 3.12, 3.15; plan G4, M13; D43; Review Focus 4). Needs `ledger.period.close` (the
 * accountant's) on the request's own access. In one transaction: the month re-read and locked FOR UPDATE
 * (PeriodTransition::lock()), a month already closed refused (`period|ledger.period.already_closed`); a month before the
 * switch-over month refused (`form|ledger.close.before_books`: it holds nothing and is never asked), and so is a month
 * whose last day has not passed in the school's time zone (`form|ledger.close.not_ended`, with the first day it may be
 * closed; ruling: a month closes only after its last day); then the earlier months from the switch-over month read FOR
 * SHARE; then the whole checklist (CloseChecklist) run on what is committed
 * by then, so nothing posted or saved before the lock is missed and nothing can post into the month after it. A failed
 * blocking check refuses (`form|ledger.close.blocked`, :checks naming them); a reason given for one changes nothing. A
 * failed warning needs a reason in $overrides (check name => reason, at least ten characters once trimmed), else the
 * close is refused (`form|ledger.close.needs_reason`, :checks naming those without one). The reasons of the warnings
 * that failed, and only those, are kept on the close's ledger_period_events row and written as the reason of its
 * `ledger.period.closed` audit event (PeriodTransition::record()). Returns the period as closed.
 */
final readonly class ClosePeriod
{
    public const string PERMISSION = 'ledger.period.close';

    /** The shortest reason a warning is closed over with. */
    public const int REASON_MIN = 10;

    public function __construct(private CloseChecklist $checklist, private BooksSetup $books, private SchoolClock $clock) {}

    /** @param  array<string, string>  $overrides  check name => the reason a failed warning is closed over */
    public function handle(FiscalPeriod $period, array $overrides = []): FiscalPeriod
    {
        $userId = AccessContext::require(self::PERMISSION)->userId;

        return Transactions::run(function () use ($period, $overrides, $userId): FiscalPeriod {
            $locked = PeriodTransition::lock($period, PeriodAction::Closed);
            $from = LedgerCloseChecks::firstMonth($this->books->switchOverDate());
            $this->assertMayClose($locked, $from);
            PeriodQueries::lockEarlier($locked, $from);
            [$kept, $reason] = self::decide($this->checklist->run($locked), $overrides);

            return PeriodTransition::record($locked, PeriodAction::Closed, $userId, $reason, $kept);
        });
    }

    /**
     * Refuses $period when it is before the switch-over month ($from, its first day) or has not ended: its last day is
     * today or later in the school's calendar (days compared as dates, never as instants).
     */
    private function assertMayClose(FiscalPeriod $period, ?string $from): void
    {
        $month = LedgerText::month($period->starts_on);
        if ($from !== null && $period->starts_on->toDateString() < $from) {
            throw new FieldError('form', 'ledger.close.before_books', ['month' => $month, 'first' => LedgerText::month(CarbonImmutable::parse($from))]);
        }
        if ($period->ends_on->toDateString() >= $this->clock->today()->toDateString()) {
            throw new FieldError('form', 'ledger.close.not_ended', ['month' => $month, 'day' => ReportDates::dayText(self::firstDayToClose($period))]);
        }
    }

    /** The first day $period may be closed: the day after its last. */
    public static function firstDayToClose(FiscalPeriod $period): CarbonImmutable
    {
        return ReportDates::calendarDay($period->ends_on)->addDay();
    }

    /**
     * The overrides kept and the audit's reason, for $results closed over with $overrides; refuses as handle() says.
     *
     * @param  list<CloseCheckResult>  $results
     * @param  array<string, string>  $overrides
     * @return array{array<string, string>, ?string}
     */
    private static function decide(array $results, array $overrides): array
    {
        $blocked = array_values(array_filter($results, fn (CloseCheckResult $result): bool => ! $result->passed && $result->blocks));
        if ($blocked !== []) {
            throw new FieldError('form', 'ledger.close.blocked', ['checks' => self::labels($blocked)]);
        }

        $kept = [];
        $missing = [];
        foreach ($results as $result) {
            if ($result->passed) {
                continue;
            }
            $reason = AuditReason::normalise($overrides[$result->name] ?? null);
            if ($reason === null || mb_strlen($reason) < self::REASON_MIN) {
                $missing[] = $result;
            } else {
                $kept[$result->name] = $reason;
            }
        }
        if ($missing !== []) {
            throw new FieldError('form', 'ledger.close.needs_reason', ['checks' => self::labels($missing)]);
        }

        $audit = array_map(fn (string $name, string $reason): string => CloseChecklist::label($name).': '.$reason, array_keys($kept), array_values($kept));

        return [$kept, $audit === [] ? null : implode('; ', $audit)];
    }

    /** @param  list<CloseCheckResult>  $results */
    private static function labels(array $results): string
    {
        return implode(', ', array_map(fn (CloseCheckResult $result): string => CloseChecklist::label($result->name), $results));
    }
}
