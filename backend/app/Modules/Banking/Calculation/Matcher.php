<?php

declare(strict_types=1);

namespace App\Modules\Banking\Calculation;

use App\Modules\Banking\MatchMethod;
use App\Modules\Banking\MatchStatus;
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
 *    in both, a reference match pairs a line with an entry at most $referenceWindowDays apart, either way (a key
 *    match is confirmed with nobody checking it, so a number used again months later must not clear on its own);
 * then, of the lines matched by neither,
 * 3. a line with exactly one free candidate of its amount whose date is within $windowDays of its own, where that
 *    candidate fits no other such line either: proposed (`auto_amount`), for the accountant to confirm;
 * 4. nothing else.
 *
 * A candidate is on the line's side (a statement line's side is the bank's: a debit is money in, a credit money out),
 * and is used once a run. A cancelled or opening journal line, or one with nothing left to clear, is never a
 * candidate. A key that two of the run's lines going one way share (cheque numbers repeat across the drawers' banks)
 * matches neither by rules 1 and 2: the accountant decides. A pair in $excluded ([statement line id, journal line id]:
 * a match of the two the accountant voided, or one standing already, in part) is never made by any rule; a pair
 * turned down can still be matched by hand.
 */
final class Matcher
{
    /**
     * @param  list<StatementLineView>  $lines
     * @param  list<Candidate>  $candidates
     * @param  list<array{string, string}>  $excluded
     * @return list<MatchProposal>
     */
    public static function propose(array $lines, array $candidates, int $windowDays, int $referenceWindowDays, array $excluded = []): array
    {
        $excludedSet = array_flip(array_map(fn (array $pair): string => $pair[0].' '.$pair[1], $excluded));

        $free = [];
        foreach ($candidates as $candidate) {
            if (! $candidate->line->cancelled && ! $candidate->line->opening && $candidate->remaining->isPositive()) {
                $free[$candidate->line->id] = $candidate;
            }
        }
        usort($lines, fn (StatementLineView $a, StatementLineView $b): int => [$a->date->toDateString(), $a->id] <=> [$b->date->toDateString(), $b->id]);
        // How many of the run's lines going each way carry each key (a line with none is never matched by a key).
        $keysShared = array_count_values(array_map(fn (StatementLineView $line): string => $line->side->value.' '.$line->referenceKey, $lines));

        $proposals = [];
        $rest = [];
        foreach ($lines as $line) {
            $matched = $keysShared[$line->side->value.' '.$line->referenceKey] === 1 ? self::byReference($line, $free, $excludedSet, $referenceWindowDays) : [];
            if ($matched === []) {
                $rest[] = $line;
            }
            foreach ($matched as $candidate) {
                unset($free[$candidate->line->id]);
                $proposals[] = new MatchProposal($line->id, $candidate->line->id, $candidate->remaining, MatchMethod::AutoReference, MatchStatus::Confirmed);
            }
        }

        // Rule 3 looks only among the candidates and lines of one side and one amount.
        $freeByAmount = [];
        foreach ($free as $candidate) {
            $freeByAmount[$candidate->line->side->value][$candidate->remaining->chhetrum][] = $candidate;
        }
        $restByAmount = [];
        foreach ($rest as $line) {
            $restByAmount[$line->side->value][$line->remaining->chhetrum][] = $line;
        }
        foreach ($rest as $line) {
            $sameAmount = $freeByAmount[$line->side->value][$line->remaining->chhetrum] ?? [];
            $only = array_values(array_filter($sameAmount, fn (Candidate $candidate): bool => self::near($line, $candidate, $excludedSet, $windowDays)));
            if (count($only) !== 1 || count(array_filter($restByAmount[$line->side->value][$line->remaining->chhetrum] ?? [], fn (StatementLineView $other): bool => self::near($other, $only[0], $excludedSet, $windowDays))) !== 1) {
                continue;
            }
            $proposals[] = new MatchProposal($line->id, $only[0]->line->id, $line->remaining, MatchMethod::AutoAmount, MatchStatus::Proposed);
        }

        return $proposals;
    }

    /**
     * Rules 1 and 2 for $line: the free candidates it is matched to by its reference key, or none. A candidate dated
     * more than $windowDays from the line, either way, is not one of them.
     *
     * @param  array<string, Candidate>  $free
     * @param  array<string, int>  $excluded  "line id journal line id" => anything
     * @return array<string, Candidate>
     */
    private static function byReference(StatementLineView $line, array $free, array $excluded, int $windowDays): array
    {
        if ($line->referenceKey === null) {
            return [];
        }
        $same = array_filter($free, fn (Candidate $candidate): bool => $candidate->referenceKey === $line->referenceKey && self::fits($line, $candidate, $excluded) && $line->date->diffInDays($candidate->line->entryDate, true) <= $windowDays);
        $exact = array_filter($same, fn (Candidate $candidate): bool => $candidate->remaining->equals($line->remaining));
        if (count($exact) === 1) {
            return $exact;
        }

        // Several that add up to the line (one alone that equals it is rule 1, and two that each equal it never add up).
        return Money::sum(array_map(fn (Candidate $candidate): Money => $candidate->remaining, $same))->equals($line->remaining) ? $same : [];
    }

    /**
     * Whether $candidate is on $line's side and the pair is not excluded.
     *
     * @param  array<string, int>  $excluded
     */
    private static function fits(StatementLineView $line, Candidate $candidate, array $excluded): bool
    {
        return $line->side === $candidate->line->side && ! isset($excluded[$line->id.' '.$candidate->line->id]);
    }

    /**
     * For rule 3, among a line and a candidate of one side and one amount: the pair is not excluded, and the
     * candidate's date is within $windowDays of the line's, either way.
     *
     * @param  array<string, int>  $excluded
     */
    private static function near(StatementLineView $line, Candidate $candidate, array $excluded, int $windowDays): bool
    {
        return ! isset($excluded[$line->id.' '.$candidate->line->id]) && $line->date->diffInDays($candidate->line->entryDate, true) <= $windowDays;
    }
}
