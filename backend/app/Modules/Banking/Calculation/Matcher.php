<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
use App\Modules\Ledger\Contracts\Side;
use App\Platform\Money\Money;

/**
 * Which statement lines meet which journal lines of the bank (design 3.10, D45; plan F3a). Pure: RunMatcher reads the
 * lines still to match and the candidates, and writes what this proposes.
 *
 * The lines are taken earliest first (then by id), each in turn:
 * 1. the line's reference key is the key of exactly one free candidate of the same amount: matched and confirmed
 *    (`auto_reference`);
 * 2. else several free candidates share the line's key and add up to it (one deposit of several receipts; today only
 *    cheques can, since Fees keeps other bank references once per deposit account): one match each, confirmed;
 * then, of the lines matched by neither,
 * 3. a line with exactly one free candidate of its amount whose date is within $windowDays of its own, where that
 *    candidate fits no other such line either: proposed (`auto_amount`), for the accountant to confirm;
 * 4. nothing else.
 *
 * A candidate goes the line's way (a debit on the bank is money in, a credit money out), and is used once a run. A
 * cancelled or opening journal line, or one with nothing left to clear, is never a candidate. A pair in $declined
 * ([statement line id, journal line id]: a match of the two the accountant voided) is never made again by any rule; it
 * can still be matched by hand.
 */
final class Matcher
{
    /**
     * @param  list<StatementLineView>  $lines
     * @param  list<Candidate>  $candidates
     * @param  list<array{string, string}>  $declined
     * @return list<MatchProposal>
     */
    public static function propose(array $lines, array $candidates, int $windowDays, array $declined = []): array
    {
        $turnedDown = array_map(fn (array $pair): string => $pair[0].' '.$pair[1], $declined);

        $free = [];
        foreach ($candidates as $candidate) {
            if (! $candidate->line->cancelled && ! $candidate->line->opening && $candidate->remaining->isPositive()) {
                $free[$candidate->line->id] = $candidate;
            }
        }
        usort($lines, fn (StatementLineView $a, StatementLineView $b): int => [$a->date->toDateString(), $a->id] <=> [$b->date->toDateString(), $b->id]);

        $proposals = [];
        $rest = [];
        foreach ($lines as $line) {
            $matched = self::byReference($line, $free, $turnedDown);
            if ($matched === []) {
                $rest[] = $line;
            }
            foreach ($matched as $candidate) {
                unset($free[$candidate->line->id]);
                $proposals[] = new MatchProposal($line->id, $candidate->line->id, $candidate->remaining, MatchMethod::AutoReference, MatchStatus::Confirmed);
            }
        }

        foreach ($rest as $line) {
            $only = array_values(array_filter($free, fn (Candidate $candidate): bool => self::near($line, $candidate, $turnedDown, $windowDays)));
            if (count($only) !== 1 || count(array_filter($rest, fn (StatementLineView $other): bool => self::near($other, $only[0], $turnedDown, $windowDays))) !== 1) {
                continue;
            }
            $proposals[] = new MatchProposal($line->id, $only[0]->line->id, $line->remaining, MatchMethod::AutoAmount, MatchStatus::Proposed);
        }

        return $proposals;
    }

    /**
     * Rules 1 and 2 for $line: the free candidates it is matched to by its reference key, or none.
     *
     * @param  array<string, Candidate>  $free
     * @param  list<string>  $turnedDown
     * @return array<string, Candidate>
     */
    private static function byReference(StatementLineView $line, array $free, array $turnedDown): array
    {
        if ($line->referenceKey === null) {
            return [];
        }
        $same = array_filter($free, fn (Candidate $candidate): bool => $candidate->referenceKey === $line->referenceKey && self::fits($line, $candidate, $turnedDown));
        $exact = array_filter($same, fn (Candidate $candidate): bool => $candidate->remaining->equals($line->remaining));
        if (count($exact) === 1) {
            return $exact;
        }

        // Several that add up to the line (one alone that equals it is rule 1, and two that each equal it never add up).
        return Money::sum(array_map(fn (Candidate $candidate): Money => $candidate->remaining, $same))->equals($line->remaining) ? $same : [];
    }

    /**
     * Whether $candidate goes $line's way and the pair was not turned down.
     *
     * @param  list<string>  $turnedDown  "line id journal line id"
     */
    private static function fits(StatementLineView $line, Candidate $candidate, array $turnedDown): bool
    {
        return $line->direction === self::direction($candidate->line->side) && ! in_array($line->id.' '.$candidate->line->id, $turnedDown, true);
    }

    /**
     * fits(), of $line's amount and within $windowDays of its date, either way (rule 3).
     *
     * @param  list<string>  $turnedDown
     */
    private static function near(StatementLineView $line, Candidate $candidate, array $turnedDown, int $windowDays): bool
    {
        return self::fits($line, $candidate, $turnedDown) && $candidate->remaining->equals($line->remaining)
            && $line->date->diffInDays($candidate->line->entryDate, true) <= $windowDays;
    }

    /** The way money goes on the bank for a line on $side: a debit is money in, a credit money out. */
    private static function direction(Side $side): string
    {
        return $side === Side::Debit ? 'in' : 'out';
    }
}
