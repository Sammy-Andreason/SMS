<?php

declare(strict_types=1);

namespace App\Modules\Fees\Support;

use App\Platform\Money\Money;

/**
 * The sum of many GenerateDues runs (the nightly job, "Generate now"): enrolments run, charges issued and their
 * total, students charged, how many found their day in no open month, the refusals by message key, and how many an
 * unexpected error stopped. The total is gross; `conceded` is what concessions took off it.
 */
final class GenerateTally
{
    public int $enrolments = 0;

    public int $charges = 0;

    public Money $total;

    /** What the concessions written with the charges took off the gross total (C6). */
    public Money $conceded;

    public int $students = 0;

    public int $noOpenMonth = 0;

    /** @var array<string, int> by message key (the audit event's) */
    public array $refused = [];

    /** @var array<string, int> the same refusals by their message as said, placeholders filled (the screen's) */
    public array $refusedSaid = [];

    /** Enrolments an unexpected error stopped (reported; the run went on). */
    public int $failed = 0;

    public function __construct()
    {
        $this->total = Money::zero();
        $this->conceded = Money::zero();
    }

    public function add(GenerateResult $result): void
    {
        $this->enrolments++;
        $this->charges += $result->charges;
        $this->total = $this->total->plus($result->total);
        $this->conceded = $this->conceded->plus($result->conceded);
        $this->students += $result->charges > 0 ? 1 : 0;
        $this->noOpenMonth += $result->noOpenMonth ? 1 : 0;
        if ($result->refused !== null) {
            $this->refused[$result->refused] = ($this->refused[$result->refused] ?? 0) + 1;
            $said = $result->refusedMessage ?? $result->refused;
            $this->refusedSaid[$said] = ($this->refusedSaid[$said] ?? 0) + 1;
        }
    }

    public function failed(): void
    {
        $this->enrolments++;
        $this->failed++;
    }

    /** @return array{run: int, charges: int, total: int, conceded: int, students: int, no_open_month: int, refused: array<string, int>, failed: int} the audit event's counts */
    public function toAudit(): array
    {
        return [
            'run' => $this->enrolments,
            'charges' => $this->charges,
            'total' => $this->total->chhetrum,
            'conceded' => $this->conceded->chhetrum,
            'students' => $this->students,
            'no_open_month' => $this->noOpenMonth,
            'refused' => $this->refused,
            'failed' => $this->failed,
        ];
    }
}
